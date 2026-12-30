<?php

namespace App\Services\Payroll\Deletion;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Services\Payroll\PayrollRecordDeletionAnalyzer;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class DeletionPostReversalVerifier
{
    /**
     * Verify actual post-reversal treasury balances, absence of active effects on deleted records,
     * and clean synchronization on surviving counterparts before unlinking/deleting.
     *
     * @param  list<int>  $selectedIds
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  Collection<int, PayrollRecord>  $counterparts
     * @param  Collection<int, PayrollPayment>  $paymentsById
     * @param  Collection<int, FinancialReceipt>  $receiptsById
     * @param  Collection<int, CashHandover>  $handoversById
     * @param  array<int, array<string, mixed>>  $expectedImpactsByCompanyId
     * @return array<int, int> Actual post-reversal company balances in halalas
     */
    public static function verifyPostReversalState(
        array $selectedIds,
        Collection $selectedRecords,
        Collection $counterparts,
        Collection $paymentsById,
        Collection $receiptsById,
        Collection $handoversById,
        array $expectedImpactsByCompanyId,
    ): array {
        $selectedLookup = array_fill_keys($selectedIds, true);
        $actualBalancesHalalas = [];

        foreach ($expectedImpactsByCompanyId as $companyId => $impact) {
            $lastTx = TreasuryTransaction::query()
                ->where('company_id', (int) $companyId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            $actualHalalas = PayrollRecordDeletionAnalyzer::toHalalas($lastTx?->balance_after ?? 0);
            $actualBalancesHalalas[(int) $companyId] = $actualHalalas;

            if ($actualHalalas !== (int) $impact['balance_after_halalas']) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                ]);
            }
        }

        // No payment may remain unreversed.
        foreach ($paymentsById as $payment) {
            $fresh = $payment->fresh();
            if (! $fresh || empty($fresh->metadata['reversed_at']) || empty($fresh->metadata['reversal_treasury_transaction_id'])) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                ]);
            }
        }

        // No receipt may remain pending or confirmed.
        foreach ($receiptsById as $receipt) {
            $fresh = $receipt->fresh();
            if (! $fresh || in_array($fresh->status, [
                FinancialReceiptStatus::PENDING_CONFIRMATION,
                FinancialReceiptStatus::CONFIRMED,
            ], true)) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                ]);
            }
        }

        // No handover may remain submitted or confirmed.
        foreach ($handoversById as $handover) {
            $fresh = $handover->fresh();
            if (! $fresh || in_array($fresh->status, [
                FinancialHandoverStatus::SUBMITTED,
                FinancialHandoverStatus::CONFIRMED,
            ], true)) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                ]);
            }
        }

        // No active deduction or compensation allocation may remain on selected records.
        foreach ($selectedRecords as $rec) {
            $fresh = $rec->fresh();
            if (! $fresh) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                ]);
            }

            foreach ((array) ($fresh->metadata['salary_deduction_allocations'] ?? []) as $alloc) {
                if (is_array($alloc) && in_array((string) ($alloc['status'] ?? ''), ['reserved', 'confirmed'], true)) {
                    throw ValidationException::withMessages([
                        'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                    ]);
                }
            }

            foreach ((array) ($fresh->metadata['linked_collection_deductions'] ?? []) as $linked) {
                if (is_array($linked) && in_array((string) ($linked['status'] ?? ''), ['reserved', 'confirmed'], true)) {
                    throw ValidationException::withMessages([
                        'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                    ]);
                }
            }

            foreach ((array) ($fresh->metadata['compensation_allocations'] ?? []) as $comp) {
                if (is_array($comp) && in_array((string) ($comp['status'] ?? ''), ['reserved', 'confirmed'], true)) {
                    throw ValidationException::withMessages([
                        'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                    ]);
                }
            }
        }

        // No surviving counterpart may retain any active deduction pointing to a deleted record.
        foreach ($counterparts as $cp) {
            $fresh = $cp->fresh();
            if (! $fresh) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                ]);
            }

            foreach ((array) ($fresh->metadata['salary_deduction_allocations'] ?? []) as $alloc) {
                if (is_array($alloc)
                    && isset($selectedLookup[(int) ($alloc['payroll_record_id'] ?? 0)])
                    && in_array((string) ($alloc['status'] ?? ''), ['reserved', 'confirmed'], true)) {
                    throw ValidationException::withMessages([
                        'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                    ]);
                }
            }

            foreach ((array) ($fresh->metadata['linked_collection_deductions'] ?? []) as $linked) {
                if (is_array($linked)
                    && isset($selectedLookup[(int) ($linked['collection_record_id'] ?? 0)])
                    && in_array((string) ($linked['status'] ?? ''), ['reserved', 'confirmed'], true)) {
                    throw ValidationException::withMessages([
                        'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                    ]);
                }
            }
        }

        return $actualBalancesHalalas;
    }
}
