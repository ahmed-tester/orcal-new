<?php

namespace App\Services\Payroll\Deletion;

use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Enums\TreasuryTransactionType;
use App\Models\Company;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use Illuminate\Support\Collection;

class PaymentLedgerInspector
{
    /**
     * Inspect PayrollPayments, their TreasuryTransaction ledger links, and two-way FinancialApprovalRequestItem links.
     *
     * @param  Collection<int, PayrollPayment>  $recPayments
     * @param  Collection<int, FinancialApprovalRequestItem>  $recItems
     * @param  Collection<int, FinancialApprovalRequest>  $approvalRequests
     * @param  array<int, list<FinancialApprovalRequestItem>>  $externalApprovalItemsByPaymentId
     * @param  Collection<int, TreasuryTransaction>  $treasuryMap
     * @param  array<int, list<TreasuryTransaction>>  $reversalsByOriginalTreasuryId
     * @param  array<int, int>  $validBranchesById
     * @param  array<int, string>  $claimedOriginalTreasuryIds
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  list<int>  $paymentsToReverse
     */
    public static function inspectRecordPaymentsAndApprovals(
        PayrollRecord $record,
        Collection $recPayments,
        Collection $recItems,
        Collection $approvalRequests,
        array $externalApprovalItemsByPaymentId,
        Collection $treasuryMap,
        array $reversalsByOriginalTreasuryId,
        array $validBranchesById,
        array &$claimedOriginalTreasuryIds,
        array &$companyImpacts,
        callable $ensureCompanyImpact,
        array &$paymentsToReverse,
        callable $addBlocker,
    ): void {
        $companyId = (int) $record->company_id;
        $paymentsById = $recPayments->keyBy('id');

        // 1. Validate every approval item on this record.
        $executedItemsByPaymentId = [];
        foreach ($recItems as $item) {
            if ((int) $item->company_id !== $companyId
                || (int) $item->employee_id !== (int) $record->employee_id) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            if ($item->branch_id !== null) {
                if (! is_numeric($item->branch_id) || (int) $item->branch_id <= 0
                    || ($validBranchesById[(int) $item->branch_id] ?? null) !== $companyId) {
                    $addBlocker(
                        'invalid_branch_or_company_integrity',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }
            }

            if ($item->status !== FinancialApprovalItemStatus::EXECUTED) {
                if ($item->payroll_payment_id !== null) {
                    $addBlocker(
                        'invalid_approval_payment_link',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_approval_payment_link', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }

                continue;
            }

            // Executed item must match a payment + request header + version + amounts + keys.
            $pid = (int) ($item->payroll_payment_id ?? 0);
            /** @var PayrollPayment|null $payment */
            $payment = $pid > 0 ? $paymentsById->get($pid) : null;
            /** @var FinancialApprovalRequest|null $req */
            $req = $approvalRequests->get((int) $item->request_id);

            $allItemsForPayment = $externalApprovalItemsByPaymentId[$pid] ?? [];
            $executedCountForPayment = 0;
            foreach ($allItemsForPayment as $candidateItem) {
                if ($candidateItem->status === FinancialApprovalItemStatus::EXECUTED) {
                    $executedCountForPayment++;
                }
            }

            if (! $payment
                || ! $req
                || $req->status !== FinancialApprovalStatus::EXECUTED
                || (int) $req->version !== (int) $item->version
                || $executedCountForPayment !== 1
                || (int) $payment->payroll_record_id !== (int) $record->id
                || (int) $payment->company_id !== (int) $item->company_id
                || (int) $payment->employee_id !== (int) $item->employee_id
                || DeletionAmounts::toHalalas($payment->amount) !== DeletionAmounts::toHalalas($item->requested_amount)
                || (string) $payment->payment_method !== (string) $item->payment_method
                || (string) ($payment->metadata['request_key'] ?? '') !== (string) $item->idempotency_key) {
                $addBlocker(
                    'invalid_approval_payment_link',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_approval_payment_link', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );

                continue;
            }

            $executedItemsByPaymentId[$pid] = $item;
        }

        // 2. Validate every PayrollPayment on this record.
        foreach ($recPayments as $payment) {
            $pid = (int) $payment->id;
            $meta = is_array($payment->metadata) ? $payment->metadata : [];

            if ((int) $payment->company_id !== $companyId
                || (int) $payment->employee_id !== (int) $record->employee_id) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            // If payment indicates it came from an approval request, require exact two-way match.
            $requestKey = (string) ($meta['request_key'] ?? '');
            $claimsApproval = ! empty($meta['approval_request_id'])
                || ! empty($meta['approval_item_id'])
                || str_starts_with($requestKey, 'far:');

            if ($claimsApproval) {
                $matchedItem = $executedItemsByPaymentId[$pid] ?? null;
                if (! $matchedItem
                    || (! empty($meta['approval_item_id']) && (int) $meta['approval_item_id'] !== (int) $matchedItem->id)
                    || (! empty($meta['approval_request_id']) && (int) $meta['approval_request_id'] !== (int) $matchedItem->request_id)
                    || (! empty($meta['approval_version']) && (int) $meta['approval_version'] !== (int) $matchedItem->version)) {
                    $addBlocker(
                        'invalid_approval_payment_link',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_approval_payment_link', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }
            } else {
                // Direct disbursement must not be linked to any external approval item either.
                if (! empty($externalApprovalItemsByPaymentId[$pid])) {
                    $addBlocker(
                        'invalid_approval_payment_link',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_approval_payment_link', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }
            }

            // 3. Reconcile original & reversal TreasuryTransaction ledger rows.
            $paymentHalalas = DeletionAmounts::toHalalas($payment->amount);
            $origTxId = (int) ($payment->treasury_transaction_id ?? 0);
            $origTx = $origTxId > 0 ? $treasuryMap->get($origTxId) : null;

            $origValid = $origTx instanceof TreasuryTransaction
                && (int) $origTx->company_id === $companyId
                && $origTx->transaction_type === TreasuryTransactionType::OUTGOING
                && DeletionAmounts::toHalalas($origTx->amount) === $paymentHalalas
                && (string) ($origTx->metadata['source'] ?? '') === 'payroll_payment'
                && (int) ($origTx->metadata['payroll_record_id'] ?? 0) === (int) $record->id
                && trim($requestKey) !== ''
                && (string) ($origTx->metadata['request_key'] ?? '') === $requestKey;

            if (! $origValid) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => $record->record_number,
                        'doc' => (string) ($payment->payment_number ?? '#'.$pid),
                    ]),
                    $record,
                );

                continue;
            }

            if (isset($claimedOriginalTreasuryIds[$origTxId])) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => $record->record_number,
                        'doc' => (string) ($payment->payment_number ?? '#'.$pid),
                    ]),
                    $record,
                );

                continue;
            }
            $claimedOriginalTreasuryIds[$origTxId] = 'payroll_payment:'.$pid;

            $hasReversedAt = ! empty($meta['reversed_at']);
            $revTxId = (int) ($meta['reversal_treasury_transaction_id'] ?? 0);
            $ledgerReversals = $reversalsByOriginalTreasuryId[$origTxId] ?? [];

            if ($hasReversedAt || $revTxId > 0 || $ledgerReversals !== []) {
                // Must be fully and uniquely reversed with exact ledger match.
                $revTx = $revTxId > 0 ? $treasuryMap->get($revTxId) : null;
                $revValid = $hasReversedAt
                    && $revTx instanceof TreasuryTransaction
                    && count($ledgerReversals) === 1
                    && (int) $ledgerReversals[0]->id === $revTxId
                    && (int) $revTx->company_id === $companyId
                    && $revTx->transaction_type === TreasuryTransactionType::INCOMING
                    && DeletionAmounts::toHalalas($revTx->amount) === $paymentHalalas
                    && (string) ($revTx->metadata['source'] ?? '') === 'payroll_payment_reversal'
                    && (int) ($revTx->metadata['payroll_payment_id'] ?? 0) === $pid
                    && (int) ($revTx->metadata['payroll_record_id'] ?? 0) === (int) $record->id
                    && (int) ($revTx->metadata['reversal_of_treasury_transaction_id'] ?? 0) === $origTxId;

                if (! $revValid) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => $record->record_number,
                            'doc' => (string) ($payment->payment_number ?? '#'.$pid),
                        ]),
                        $record,
                    );
                }

                continue;
            }

            // Active unreversed payment -> reversing produces INCOMING movement to company treasury.
            $paymentsToReverse[] = $pid;
            $ensureCompanyImpact($companyId);
            $companyImpacts[$companyId]['incoming_halalas'] += $paymentHalalas;
        }
    }
}
