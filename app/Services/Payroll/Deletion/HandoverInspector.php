<?php

namespace App\Services\Payroll\Deletion;

use App\Enums\FinancialHandoverStatus;
use App\Enums\TreasuryTransactionType;
use App\Models\CashHandover;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedSuspenseAmount;
use Illuminate\Support\Collection;

class HandoverInspector
{
    /**
     * Inspect CashHandovers and linked UnifiedSuspenseAmounts (each handover counted once).
     *
     * @param  Collection<int, CashHandover>  $handovers
     * @param  Collection<int, UnifiedSuspenseAmount>  $suspenseAmounts
     * @param  array<int, true>  $selectedIdLookup
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  Collection<int, TreasuryTransaction>  $treasuryMap
     * @param  array<int, list<TreasuryTransaction>>  $reversalsByOriginalTreasuryId
     * @param  array<int, int>  $validBranchesById
     * @param  array<int, string>  $claimedOriginalTreasuryIds
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @return array{to_cancel: list<int>, to_reverse: list<int>}
     */
    public static function inspectHandovers(
        Collection $handovers,
        Collection $suspenseAmounts,
        array $selectedIdLookup,
        Collection $selectedRecords,
        Collection $treasuryMap,
        array $reversalsByOriginalTreasuryId,
        array $validBranchesById,
        array &$claimedOriginalTreasuryIds,
        array &$companyImpacts,
        callable $ensureCompanyImpact,
        callable $addBlocker,
    ): array {
        $toCancel = [];
        $toReverse = [];

        foreach ($handovers->sortBy('id') as $handover) {
            $hid = (int) $handover->id;
            $companyId = (int) $handover->company_id;
            $meta = is_array($handover->metadata) ? $handover->metadata : [];

            $isActiveStatus = in_array($handover->status, [
                FinancialHandoverStatus::SUBMITTED,
                FinancialHandoverStatus::CONFIRMED,
            ], true);

            // Check if handover is shared with any receipt outside the selected batch.
            $isShared = false;
            $itemsConfirmedSumHalalas = 0;

            foreach ($handover->items as $item) {
                $receipt = $item->receipt;
                if ((int) $item->company_id !== $companyId || ($receipt && (int) $receipt->company_id !== $companyId)) {
                    $addBlocker(
                        'invalid_branch_or_company_integrity',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                            'number' => $handover->handover_number,
                        ]),
                    );
                }
                if (! $receipt
                    || (string) $receipt->source_type !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION
                    || ! isset($selectedIdLookup[(int) $receipt->source_id])) {
                    $isShared = true;
                } else {
                    $srcRecord = $selectedRecords->get((int) $receipt->source_id);
                    if ($srcRecord && (int) $srcRecord->company_id !== $companyId) {
                        $addBlocker(
                            'invalid_branch_or_company_integrity',
                            __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                                'number' => $srcRecord->record_number,
                            ]),
                            $srcRecord,
                        );
                    }
                }

                if ($isActiveStatus && $receipt && $receipt->refundedAmount() > 0 && (float) $item->confirmed_amount > 0) {
                    $addBlocker(
                        'refunded_or_allocated_receipt',
                        __('finance.payroll_records.permanent_deletion.blockers.refunded_or_allocated_receipt', [
                            'number' => $handover->handover_number,
                            'receipt' => (string) ($receipt->receipt_number ?? '#'.$receipt->id),
                        ]),
                    );
                }

                $itemsConfirmedSumHalalas += DeletionAmounts::toHalalas($item->confirmed_amount);
            }

            if ($handover->branch_id !== null) {
                if (! is_numeric($handover->branch_id) || (int) $handover->branch_id <= 0
                    || ($validBranchesById[(int) $handover->branch_id] ?? null) !== $companyId) {
                    $addBlocker(
                        'invalid_branch_or_company_integrity',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                            'number' => (string) ($handover->handover_number ?? '#'.$hid),
                        ]),
                    );
                }
            }

            if ($isActiveStatus && $isShared) {
                $addBlocker(
                    'shared_handover',
                    __('finance.payroll_records.permanent_deletion.blockers.shared_handover', [
                        'handover' => (string) ($handover->handover_number ?? '#'.$hid),
                    ]),
                );

                continue;
            }

            if ($handover->status === FinancialHandoverStatus::SUBMITTED) {
                $toCancel[] = $hid;

                continue;
            }

            if ($handover->status === FinancialHandoverStatus::CANCELLED
                || $handover->status === FinancialHandoverStatus::REJECTED) {
                continue;
            }

            // Confirmed or Reversed handover: reconcile items sum, suspense amount, and treasury ledger.
            $confirmedTotalHalalas = DeletionAmounts::toHalalas($handover->total_confirmed_amount);
            $extraHalalas = DeletionAmounts::toHalalas($meta['extra_amount'] ?? 0);
            $expectedTreasuryHalalas = $confirmedTotalHalalas + $extraHalalas;

            if ($confirmedTotalHalalas !== $itemsConfirmedSumHalalas || $expectedTreasuryHalalas <= 0) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => (string) ($handover->handover_number ?? '#'.$hid),
                        'doc' => (string) ($handover->handover_number ?? '#'.$hid),
                    ]),
                );

                continue;
            }

            // Suspense consistency & allocation check.
            $suspenseId = (int) ($meta['suspense_amount_id'] ?? 0);
            if ($extraHalalas > 0 || $suspenseId > 0) {
                /** @var UnifiedSuspenseAmount|null $suspense */
                $suspense = $suspenseId > 0 ? $suspenseAmounts->get($suspenseId) : null;
                if (! $suspense
                    || (int) $suspense->company_id !== $companyId
                    || DeletionAmounts::toHalalas($suspense->amount) !== $extraHalalas
                    || ($handover->status === FinancialHandoverStatus::REVERSED && $suspense->status !== 'cancelled')) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => (string) ($handover->handover_number ?? '#'.$hid),
                            'doc' => (string) ($handover->handover_number ?? '#'.$hid),
                        ]),
                    );

                    continue;
                }

                if ($handover->status === FinancialHandoverStatus::CONFIRMED && $suspense->status === 'allocated') {
                    $addBlocker(
                        'allocated_suspense_amount',
                        __('finance.payroll_records.permanent_deletion.blockers.allocated_suspense_amount', [
                            'handover' => (string) ($handover->handover_number ?? '#'.$hid),
                            'suspense' => (string) ($suspense->suspense_number ?? '#'.$suspenseId),
                        ]),
                    );

                    continue;
                }
            }

            // Original INCOMING treasury movement validation.
            $origTxId = (int) ($handover->treasury_transaction_id ?? 0);
            $origTx = $origTxId > 0 ? $treasuryMap->get($origTxId) : null;
            $origValid = $origTx instanceof TreasuryTransaction
                && (int) $origTx->company_id === $companyId
                && $origTx->transaction_type === TreasuryTransactionType::INCOMING
                && DeletionAmounts::toHalalas($origTx->amount) === $expectedTreasuryHalalas
                && (string) ($origTx->metadata['source'] ?? '') === 'cash_handover'
                && (int) ($origTx->metadata['cash_handover_id'] ?? 0) === $hid;

            if (! $origValid || isset($claimedOriginalTreasuryIds[$origTxId])) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => (string) ($handover->handover_number ?? '#'.$hid),
                        'doc' => (string) ($handover->handover_number ?? '#'.$hid),
                    ]),
                );

                continue;
            }

            $claimedOriginalTreasuryIds[$origTxId] = 'cash_handover:'.$hid;
            $revTxId = (int) ($meta['reversal_treasury_transaction_id'] ?? 0);
            $ledgerReversals = $reversalsByOriginalTreasuryId[$origTxId] ?? [];

            if ($handover->status === FinancialHandoverStatus::REVERSED || ! empty($meta['reversed_at']) || $revTxId > 0 || $ledgerReversals !== []) {
                $revTx = $revTxId > 0 ? $treasuryMap->get($revTxId) : null;
                $revValid = $handover->status === FinancialHandoverStatus::REVERSED
                    && ! empty($meta['reversed_at'])
                    && $revTx instanceof TreasuryTransaction
                    && count($ledgerReversals) === 1
                    && (int) $ledgerReversals[0]->id === $revTxId
                    && (int) $revTx->company_id === $companyId
                    && $revTx->transaction_type === TreasuryTransactionType::OUTGOING
                    && DeletionAmounts::toHalalas($revTx->amount) === $expectedTreasuryHalalas
                    && (string) ($revTx->metadata['source'] ?? '') === 'cash_handover_reversal'
                    && (int) ($revTx->metadata['cash_handover_id'] ?? 0) === $hid
                    && (int) ($revTx->metadata['reversal_of_treasury_transaction_id'] ?? 0) === $origTxId;

                if (! $revValid) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => (string) ($handover->handover_number ?? '#'.$hid),
                            'doc' => (string) ($handover->handover_number ?? '#'.$hid),
                        ]),
                    );
                }

                continue;
            }

            // Active confirmed handover -> reversing creates OUTGOING movement of total_confirmed_amount + extra_amount once.
            $toReverse[] = $hid;
            $ensureCompanyImpact($companyId);
            $companyImpacts[$companyId]['outgoing_halalas'] += $expectedTreasuryHalalas;
        }

        return [
            'to_cancel' => $toCancel,
            'to_reverse' => $toReverse,
        ];
    }
}
