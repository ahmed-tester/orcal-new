<?php

namespace App\Services\Tasks\Renewals\Approval;

use App\Enums\FinancialCashDirection;
use App\Enums\TreasuryTransactionType;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyFormService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Tasks\Renewals\Access\RenewalDepartmentScopeService;
use Carbon\Carbon;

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
