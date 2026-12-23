<?php

namespace App\Services\Tasks\Renewals\Approval;

use App\Enums\FinancialCashDirection;
use App\Enums\PaymentItemCategory;
use App\Enums\TreasuryTransactionType;
use App\Models\Invoice;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyFormService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Tasks\Renewals\Access\RenewalDepartmentScopeService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class RenewalPaymentService
{
    /**
     * List outgoing treasury transactions eligible for linking as a previous payment
     * on a renewal request (same company, matching amount if provided, unlinked & unreserved).
     *
     * @return array<int, string>
     */
    public static function linkableTreasuryTransactionOptions(
        User $user,
        UnifiedDeficiencyTask $request,
        ?float $amount = null,
    ): array {
        if (! $request->isDocumentRenewal() || ! $request->isRenewalV2() || ! RenewalDepartmentScopeService::isUserActive($user)) {
            return [];
        }

        $companyId = (int) $request->company_id;
        if (! in_array($companyId, CompanyFormService::getAuthorizedCompanyIds($user), true)
            && ! RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($user, $companyId, fresh: true)) {
            return [];
        }

        $query = TreasuryTransaction::query()
            ->where('company_id', $companyId)
            ->where('transaction_type', TreasuryTransactionType::OUTGOING->value)
            ->orderByDesc('id')
            ->limit(100);

        if ($amount !== null && $amount > 0) {
            $rounded = round($amount, 2);
            $query->whereBetween('amount', [$rounded - 0.009, $rounded + 0.009]);
        }

        $transactions = $query->get();
        if ($transactions->isEmpty()) {
            return [];
        }

        $linkedIds = FinancialTreasuryService::linkedTransactionIds(
            transactions: $transactions,
            companyId: $companyId,
            excludeRenewalRequestId: (int) $request->id,
        );

        $options = [];
        foreach ($transactions as $tx) {
            if (isset($linkedIds[(int) $tx->id])) {
                continue;
            }

            $date = $tx->transaction_date?->format('Y-m-d') ?? '—';
            $label = sprintf(
                '#%d — %s — %s (%s)',
                $tx->id,
                number_format((float) $tx->amount, 2),
                $date,
                mb_strimwidth((string) ($tx->description ?: $tx->recipient_or_payer ?: ''), 0, 45, '…'),
            );
            $options[(int) $tx->id] = $label;
        }

        return $options;
    }

    /**
     * V2 only: release any previously reserved treasury transaction and reserve the selected one
     * under row lock inside the caller's transaction so no concurrent workflow can double-link it.
     * V1 requests keep legacy behavior (checked at approval time only).
     */
    public static function syncReservationForSubmission(
        UnifiedDeficiencyTask $locked,
        ?int $alreadyPaidTxId,
        float $amount,
        int $nextVersion,
        Carbon $now,
    ): void {
        if (! $locked->isRenewalV2()) {
            return;
        }

        $previousReservedTxId = filled($locked->metadata['reserved_treasury_transaction_id'] ?? null)
            ? (int) $locked->metadata['reserved_treasury_transaction_id']
            : null;
        if ($previousReservedTxId !== null && $previousReservedTxId !== $alreadyPaidTxId) {
            self::releaseTreasuryReservationById($previousReservedTxId, (int) $locked->id);
        }

        if ($alreadyPaidTxId !== null) {
            $reservedTx = TreasuryTransaction::query()->lockForUpdate()->findOrFail($alreadyPaidTxId);
            FinancialTreasuryService::assertLinkable(
                transaction: $reservedTx,
                companyId: (int) $locked->company_id,
                direction: FinancialCashDirection::OUTGOING,
                amount: $amount,
                excludeRenewalRequestId: (int) $locked->id,
            );
            $txMeta = is_array($reservedTx->metadata) ? $reservedTx->metadata : [];
            $txMeta['reserved_by_renewal_request_id'] = (int) $locked->id;
            $txMeta['reserved_by_renewal_version'] = $nextVersion;
            $txMeta['reserved_at'] = $now->toIso8601String();
            $reservedTx->update(['metadata' => $txMeta]);
        }
    }

    /**
     * V2 treasury review check (Stage 2): validates fee mode and verifies the reserved
     * previous payment transaction under lock WITHOUT deducting or linking it yet.
     */
    public static function validateFeeAndReservationForTreasuryReview(
        UnifiedDeficiencyTask $locked,
        Invoice $invoice,
        string $feeMode,
        float $invoiceAmount,
        ?int $alreadyPaidTxId,
        int $currentVersion,
    ): void {
        if ($feeMode === Invoice::RENEWAL_FEE_NO_FEE) {
            $itemsSum = round((float) $invoice->items()->sum('total_amount'), 2);
            if ($invoiceAmount !== 0.0 || $itemsSum !== 0.0 || $alreadyPaidTxId !== null || $invoice->hasFinancialImpact()) {
                throw ValidationException::withMessages([
                    'fee_mode' => __('document_renewals.errors.no_fee_must_be_zero'),
                ]);
            }

            return;
        }

        if ($feeMode !== Invoice::RENEWAL_FEE_WITH_FEE) {
            throw ValidationException::withMessages([
                'fee_mode' => __('document_renewals.errors.invalid_fee_mode'),
            ]);
        }

        if ($invoiceAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('document_renewals.errors.positive_fee_required'),
            ]);
        }

        if ($alreadyPaidTxId === null) {
            return;
        }

        $reservedTx = TreasuryTransaction::query()->lockForUpdate()->findOrFail($alreadyPaidTxId);
        FinancialTreasuryService::assertLinkable(
            transaction: $reservedTx,
            companyId: (int) $locked->company_id,
            direction: FinancialCashDirection::OUTGOING,
            amount: $invoiceAmount,
            excludeRenewalRequestId: (int) $locked->id,
        );

        $txMeta = is_array($reservedTx->metadata) ? $reservedTx->metadata : [];
        if (
            (int) ($txMeta['reserved_by_renewal_request_id'] ?? 0) !== (int) $locked->id
            || (int) ($txMeta['reserved_by_renewal_version'] ?? 0) !== $currentVersion
        ) {
            throw ValidationException::withMessages([
                'treasury_transaction_id' => __('document_renewals.errors.reservation_version_mismatch'),
            ]);
        }
    }

    /**
     * Execute the financial settlement step inside the caller's active approval transaction.
     * Preserves exact V1 vs V2 differences (excludeRenewalRequestId and V2 reservation conversion).
     *
     * @param  array{
     *     meta: array<string, mixed>,
     *     latest_submission: array<string, mixed>,
     *     document_type: string,
     *     fee_mode: string,
     *     invoice_amount: float,
     *     already_paid_tx_id: ?int,
     *     current_version: int
     * }  $context
     */
    public static function settleApprovedPayment(
        User $approver,
        UnifiedDeficiencyTask $locked,
        Invoice $invoice,
        array $context,
        Carbon $now,
    ): ?TreasuryTransaction {
        $feeMode = $context['fee_mode'];
        $invoiceAmount = $context['invoice_amount'];
        $alreadyPaidTxId = $context['already_paid_tx_id'];

        if ($feeMode === Invoice::RENEWAL_FEE_NO_FEE) {
            self::settleNoFeeInvoice($approver, $invoice, $invoiceAmount, $alreadyPaidTxId, $now);

            return null;
        }

        if ($feeMode !== Invoice::RENEWAL_FEE_WITH_FEE) {
            throw ValidationException::withMessages([
                'fee_mode' => __('document_renewals.errors.invalid_fee_mode'),
            ]);
        }

        if ($invoiceAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('document_renewals.errors.positive_fee_required'),
            ]);
        }

        $treasuryTransaction = $alreadyPaidTxId !== null
            ? self::linkPreviousTreasuryTransaction(
                locked: $locked,
                invoice: $invoice,
                alreadyPaidTxId: $alreadyPaidTxId,
                invoiceAmount: $invoiceAmount,
                currentVersion: $context['current_version'],
                now: $now,
            )
            : self::postNewTreasuryDisbursement(
                approver: $approver,
                locked: $locked,
                invoice: $invoice,
                meta: $context['meta'],
                latestSubmission: $context['latest_submission'],
                documentType: $context['document_type'],
                invoiceAmount: $invoiceAmount,
                now: $now,
            );

        self::markInvoiceApprovedPaid($approver, $invoice, $treasuryTransaction, $invoiceAmount, $now);

        return $treasuryTransaction;
    }

    private static function settleNoFeeInvoice(
        User $approver,
        Invoice $invoice,
        float $invoiceAmount,
        ?int $alreadyPaidTxId,
        Carbon $now,
    ): void {
        $itemsSum = round((float) $invoice->items()->sum('total_amount'), 2);
        if ($invoiceAmount !== 0.0 || $itemsSum !== 0.0 || $alreadyPaidTxId !== null || $invoice->hasFinancialImpact()) {
            throw ValidationException::withMessages([
                'fee_mode' => __('document_renewals.errors.no_fee_must_be_zero'),
            ]);
        }

        $invoiceMeta = is_array($invoice->metadata) ? $invoice->metadata : [];
        $invoiceMeta['renewal_workflow_status'] = 'approved_no_fee';
        $invoiceMeta['approved_by_user_id'] = $approver->id;
        $invoiceMeta['approved_at'] = $now->toIso8601String();
        $invoice->update(['metadata' => $invoiceMeta]);
    }

    private static function linkPreviousTreasuryTransaction(
        UnifiedDeficiencyTask $locked,
        Invoice $invoice,
        int $alreadyPaidTxId,
        float $invoiceAmount,
        int $currentVersion,
        Carbon $now,
    ): TreasuryTransaction {
        $treasuryTransaction = TreasuryTransaction::query()->lockForUpdate()->findOrFail($alreadyPaidTxId);
        FinancialTreasuryService::assertLinkable(
            transaction: $treasuryTransaction,
            companyId: (int) $locked->company_id,
            direction: FinancialCashDirection::OUTGOING,
            amount: $invoiceAmount,
            excludeRenewalRequestId: $locked->isRenewalV2() ? (int) $locked->id : null,
        );

        if ($locked->isRenewalV2()) {
            $txMeta = is_array($treasuryTransaction->metadata) ? $treasuryTransaction->metadata : [];
            if (
                (int) ($txMeta['reserved_by_renewal_request_id'] ?? 0) !== (int) $locked->id
                || (int) ($txMeta['reserved_by_renewal_version'] ?? 0) !== $currentVersion
            ) {
                throw ValidationException::withMessages([
                    'treasury_transaction_id' => __('document_renewals.errors.reservation_version_mismatch'),
                ]);
            }

            // Convert temporary reservation to permanent link
            unset(
                $txMeta['reserved_by_renewal_request_id'],
                $txMeta['reserved_by_renewal_version'],
                $txMeta['reserved_at'],
            );
            $txMeta['linked_renewal_request_id'] = (int) $locked->id;
            $txMeta['linked_invoice_id'] = (int) $invoice->id;
            $txMeta['linked_at'] = $now->toIso8601String();
            $treasuryTransaction->update(['metadata' => $txMeta]);
        }

        return $treasuryTransaction;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $latestSubmission
     */
    private static function postNewTreasuryDisbursement(
        User $approver,
        UnifiedDeficiencyTask $locked,
        Invoice $invoice,
        array $meta,
        array $latestSubmission,
        string $documentType,
        float $invoiceAmount,
        Carbon $now,
    ): TreasuryTransaction {
        return FinancialTreasuryService::post(
            companyId: (int) $locked->company_id,
            direction: FinancialCashDirection::OUTGOING,
            amount: $invoiceAmount,
            description: __('document_renewals.treasury.disbursement_description', [
                'type' => RenewalDocumentRegistry::label($documentType),
                'target' => (string) ($meta['source_label'] ?? ''),
                'invoice' => (string) $invoice->invoice_number,
            ]),
            metadata: [
                'source' => 'document_renewal',
                'renewal_request_id' => $locked->id,
                'invoice_id' => $invoice->id,
                'document_type' => $documentType,
                'payment_method' => $latestSubmission['payment_method'] ?? 'cash',
                'reference_number' => $latestSubmission['reference_number'] ?? null,
                'proof_path' => $latestSubmission['proof_path'] ?? null,
            ],
            executedByEmployeeId: $approver->employee?->id,
            counterparty: (string) ($meta['source_label'] ?? ''),
            category: PaymentItemCategory::SERVICES,
            transactionDate: $now->copy()->timezone(config('app.timezone'))->toDateString(),
        );
    }

    private static function markInvoiceApprovedPaid(
        User $approver,
        Invoice $invoice,
        TreasuryTransaction $treasuryTransaction,
        float $invoiceAmount,
        Carbon $now,
    ): void {
        $invoiceMeta = is_array($invoice->metadata) ? $invoice->metadata : [];
        $invoiceMeta['renewal_workflow_status'] = 'approved_paid';
        $invoiceMeta['treasury_transaction_id'] = $treasuryTransaction->id;
        $invoiceMeta['approved_by_user_id'] = $approver->id;
        $invoiceMeta['approved_at'] = $now->toIso8601String();

        $invoice->update([
            'paid_amount' => $invoiceAmount,
            'remaining_amount' => 0.00,
            'metadata' => $invoiceMeta,
        ]);
    }

    /**
     * Release any temporary treasury transaction reservation held by a renewal request.
     * Must run inside the caller's active transaction when called from reassign/return flows.
     */
    public static function releaseTreasuryReservation(UnifiedDeficiencyTask $request): void
    {
        $reservedTxId = filled($request->metadata['reserved_treasury_transaction_id'] ?? null)
            ? (int) $request->metadata['reserved_treasury_transaction_id']
            : null;

        if ($reservedTxId !== null) {
            self::releaseTreasuryReservationById($reservedTxId, (int) $request->id);
        }
    }

    private static function releaseTreasuryReservationById(int $treasuryTransactionId, int $requestId): void
    {
        $tx = TreasuryTransaction::query()->lockForUpdate()->find($treasuryTransactionId);
        if (! $tx instanceof TreasuryTransaction) {
            return;
        }

        $txMeta = is_array($tx->metadata) ? $tx->metadata : [];
        if ((int) ($txMeta['reserved_by_renewal_request_id'] ?? 0) !== $requestId) {
            return;
        }

        unset(
            $txMeta['reserved_by_renewal_request_id'],
            $txMeta['reserved_by_renewal_version'],
            $txMeta['reserved_at'],
        );
        $tx->update(['metadata' => $txMeta]);
    }
}
