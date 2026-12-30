<?php

namespace App\Services\Payroll\Deletion;

use App\Enums\FinancialReceiptStatus;
use App\Enums\TreasuryTransactionType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Services\Payroll\PayrollRecordFinancialService;
use Illuminate\Support\Collection;

class ReceiptInspector
{
    /**
     * Inspect FinancialReceipts for a selected collection record (branch/company integrity,
     * refunded/allocated guards, and non-cash treasury ledger reconciliation).
     *
     * @param  Collection<int, FinancialReceipt>  $recReceipts
     * @param  Collection<int, TreasuryTransaction>  $treasuryMap
     * @param  array<int, list<TreasuryTransaction>>  $reversalsByOriginalTreasuryId
     * @param  array<int, int>  $validBranchesById
     * @param  array<int, string>  $claimedOriginalTreasuryIds
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  list<int>  $receiptsToCancel
     * @param  list<int>  $receiptsToReverse
     */
    public static function inspectRecordReceipts(
        PayrollRecord $record,
        Collection $recReceipts,
        Collection $treasuryMap,
        array $reversalsByOriginalTreasuryId,
        array $validBranchesById,
        array &$claimedOriginalTreasuryIds,
        array &$companyImpacts,
        callable $ensureCompanyImpact,
        array &$receiptsToCancel,
        array &$receiptsToReverse,
        callable $addBlocker,
    ): void {
        $companyId = (int) $record->company_id;

        foreach ($recReceipts as $receipt) {
            $rid = (int) $receipt->id;
            $meta = is_array($receipt->metadata) ? $receipt->metadata : [];

            if ((int) $receipt->company_id !== $companyId) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            if ($receipt->branch_id !== null) {
                if (! is_numeric($receipt->branch_id) || (int) $receipt->branch_id <= 0
                    || ($validBranchesById[(int) $receipt->branch_id] ?? null) !== $companyId) {
                    $addBlocker(
                        'invalid_branch_or_company_integrity',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }
            }

            if ($receipt->status === FinancialReceiptStatus::CONFIRMED && $receipt->isAllocatedTreasuryCash()) {
                $addBlocker(
                    'refunded_or_allocated_receipt',
                    __('finance.payroll_records.permanent_deletion.blockers.refunded_or_allocated_receipt', [
                        'number' => $record->record_number,
                        'receipt' => (string) ($receipt->receipt_number ?? '#'.$rid),
                    ]),
                    $record,
                );
            }

            if ($receipt->refundedAmount() > 0) {
                $addBlocker(
                    'refunded_or_allocated_receipt',
                    __('finance.payroll_records.permanent_deletion.blockers.refunded_or_allocated_receipt', [
                        'number' => $record->record_number,
                        'receipt' => (string) ($receipt->receipt_number ?? '#'.$rid),
                    ]),
                    $record,
                );
            }

            $receiptHalalas = DeletionAmounts::toHalalas($receipt->amount);
            $origTxId = (int) ($meta['treasury_transaction_id'] ?? 0);
            $revTxId = (int) ($meta['reversal_treasury_transaction_id'] ?? 0);

            if ($receipt->isCash()) {
                // Cash receipts must never carry direct non-cash receipt treasury IDs.
                if ($origTxId > 0 || $revTxId > 0) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => $record->record_number,
                            'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                        ]),
                        $record,
                    );
                }

                if ($receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION) {
                    $receiptsToCancel[] = $rid;
                } elseif ($receipt->status === FinancialReceiptStatus::CONFIRMED) {
                    $receiptsToReverse[] = $rid;
                }

                continue;
            }

            // Non-cash receipt (bank_transfer / pos / etc.):
            if ($receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION
                || $receipt->status === FinancialReceiptStatus::CANCELLED) {
                if ($origTxId > 0 || $revTxId > 0) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => $record->record_number,
                            'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                        ]),
                        $record,
                    );
                }

                if ($receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION) {
                    $receiptsToCancel[] = $rid;
                }

                continue;
            }

            // Confirmed or reversed non-cash receipt must reconcile with original INCOMING treasury tx.
            $origTx = $origTxId > 0 ? $treasuryMap->get($origTxId) : null;
            $origValid = $origTx instanceof TreasuryTransaction
                && (int) $origTx->company_id === $companyId
                && $origTx->transaction_type === TreasuryTransactionType::INCOMING
                && DeletionAmounts::toHalalas($origTx->amount) === $receiptHalalas
                && (string) ($origTx->metadata['source'] ?? '') === 'financial_receipt'
                && (int) ($origTx->metadata['financial_receipt_id'] ?? 0) === $rid
                && (! isset($origTx->metadata['source_type']) || (string) $origTx->metadata['source_type'] === FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
                && (! isset($origTx->metadata['source_id']) || (int) $origTx->metadata['source_id'] === (int) $record->id);

            if (! $origValid || isset($claimedOriginalTreasuryIds[$origTxId])) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => $record->record_number,
                        'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                    ]),
                    $record,
                );

                continue;
            }

            $claimedOriginalTreasuryIds[$origTxId] = 'financial_receipt:'.$rid;
            $ledgerReversals = $reversalsByOriginalTreasuryId[$origTxId] ?? [];

            if ($receipt->status === FinancialReceiptStatus::REVERSED) {
                $revTx = $revTxId > 0 ? $treasuryMap->get($revTxId) : null;
                $revValid = $revTx instanceof TreasuryTransaction
                    && count($ledgerReversals) === 1
                    && (int) $ledgerReversals[0]->id === $revTxId
                    && (int) $revTx->company_id === $companyId
                    && $revTx->transaction_type === TreasuryTransactionType::OUTGOING
                    && DeletionAmounts::toHalalas($revTx->amount) === $receiptHalalas
                    && (string) ($revTx->metadata['source'] ?? '') === 'financial_receipt_reversal'
                    && (int) ($revTx->metadata['financial_receipt_id'] ?? 0) === $rid
                    && (int) ($revTx->metadata['reversal_of_treasury_transaction_id'] ?? 0) === $origTxId;

                if (! $revValid) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => $record->record_number,
                            'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                        ]),
                        $record,
                    );
                }

                continue;
            }

            // Confirmed non-cash receipt must have NO prior reversal on the ledger.
            if ($revTxId > 0 || $ledgerReversals !== []) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => $record->record_number,
                        'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                    ]),
                    $record,
                );

                continue;
            }

            $receiptsToReverse[] = $rid;
            $ensureCompanyImpact($companyId);
            $companyImpacts[$companyId]['outgoing_halalas'] += $receiptHalalas;
        }
    }

    /**
     * Reconcile stored paid_amount with active non-reversed payments (for payroll)
     * or net confirmed receipts + confirmed deductions (for collection) in halalas.
     *
     * @param  Collection<int, PayrollPayment>  $recPayments
     * @param  Collection<int, FinancialReceipt>  $recReceipts
     */
    public static function inspectPaidAmountConsistency(
        PayrollRecord $record,
        Collection $recPayments,
        Collection $recReceipts,
        callable $addBlocker,
    ): void {
        $storedPaidHalalas = DeletionAmounts::toHalalas($record->paid_amount);

        if ($record->isPayroll()) {
            $activePaidHalalas = 0;
            foreach ($recPayments as $payment) {
                if (empty($payment->metadata['reversed_at'])) {
                    $activePaidHalalas += DeletionAmounts::toHalalas($payment->amount);
                }
            }

            if ($storedPaidHalalas !== $activePaidHalalas) {
                $addBlocker(
                    'paid_amount_mismatch',
                    __('finance.payroll_records.permanent_deletion.blockers.paid_amount_mismatch', [
                        'number' => $record->record_number,
                        'stored' => number_format(DeletionAmounts::fromHalalas($storedPaidHalalas), 2),
                        'expected' => number_format(DeletionAmounts::fromHalalas($activePaidHalalas), 2),
                    ]),
                    $record,
                );
            }

            return;
        }

        // Collection: match PayrollRecordFinancialService::collectionSummary() formula.
        $dueHalalas = max(0, DeletionAmounts::toHalalas($record->net_amount));
        $confirmedReceiptsHalalas = 0;
        $refundedHalalas = 0;

        foreach ($recReceipts as $receipt) {
            if ($receipt->status === FinancialReceiptStatus::CONFIRMED) {
                $confirmedReceiptsHalalas += DeletionAmounts::toHalalas($receipt->amount);
                $refundedHalalas += DeletionAmounts::toHalalas($receipt->refundedAmount());
            }
        }

        $netReceiptHalalas = max(0, $confirmedReceiptsHalalas - $refundedHalalas);
        $confirmedDeductionHalalas = 0;
        foreach ((array) ($record->metadata['salary_deduction_allocations'] ?? []) as $alloc) {
            if (is_array($alloc) && ($alloc['status'] ?? '') === 'confirmed') {
                $confirmedDeductionHalalas += DeletionAmounts::toHalalas($alloc['amount'] ?? 0);
            }
        }

        $expectedSettledHalalas = min($dueHalalas, $netReceiptHalalas + $confirmedDeductionHalalas);

        if ($storedPaidHalalas !== $expectedSettledHalalas) {
            $addBlocker(
                'paid_amount_mismatch',
                __('finance.payroll_records.permanent_deletion.blockers.paid_amount_mismatch', [
                    'number' => $record->record_number,
                    'stored' => number_format(DeletionAmounts::fromHalalas($storedPaidHalalas), 2),
                    'expected' => number_format(DeletionAmounts::fromHalalas($expectedSettledHalalas), 2),
                ]),
                $record,
            );
        }
    }
}
