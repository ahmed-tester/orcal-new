<?php

namespace App\Services\Payroll\Deletion;

use App\Models\Branch;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\Company;
use App\Models\FinancialReceipt;
use App\Models\InstallmentPayment;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedSuspenseAmount;
use App\Services\Financial\FinancialTreasuryService;
use Illuminate\Support\Collection;

class DeletionDependencyLoader
{
    /**
     * Batch-load all dependent models (read-only) without N+1 queries.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  list<int>  $selectedIds
     * @return array<string, mixed>
     */
    public static function loadDependents(Collection $selectedRecords, array $selectedIds): array
    {
        $counterpartIds = self::extractCounterpartIds($selectedRecords, $selectedIds);
        $counterparts = $counterpartIds === []
            ? collect()
            : PayrollRecord::query()
                ->with(['company:id,trade_name', 'employee.user:id,name'])
                ->whereIn('id', $counterpartIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

        $allRecordIds = array_values(array_unique(array_merge($selectedIds, $counterparts->keys()->map(fn ($id): int => (int) $id)->all())));
        sort($allRecordIds);

        $payments = $selectedIds === []
            ? collect()
            : PayrollPayment::query()
                ->whereIn('payroll_record_id', $selectedIds)
                ->orderBy('id')
                ->get();

        $approvalItems = $allRecordIds === []
            ? collect()
            : FinancialApprovalRequestItem::query()
                ->whereIn('payroll_record_id', $allRecordIds)
                ->orderBy('id')
                ->get();

        $paymentIds = $payments->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $externalApprovalItems = $paymentIds === []
            ? collect()
            : FinancialApprovalRequestItem::query()
                ->whereIn('payroll_payment_id', $paymentIds)
                ->orderBy('id')
                ->get();

        $externalApprovalItemsByPaymentId = [];
        foreach ($externalApprovalItems as $extItem) {
            $pid = (int) $extItem->payroll_payment_id;
            $externalApprovalItemsByPaymentId[$pid][] = $extItem;
        }

        $approvalRequestIds = $approvalItems->pluck('request_id')
            ->merge($externalApprovalItems->pluck('request_id'))
            ->merge($payments->map(fn (PayrollPayment $p): int => (int) ($p->metadata['approval_request_id'] ?? 0)))
            ->filter(fn ($id): bool => (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $approvalRequests = $approvalRequestIds === []
            ? collect()
            : FinancialApprovalRequest::query()
                ->whereIn('id', $approvalRequestIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

        $receipts = $selectedIds === []
            ? collect()
            : FinancialReceipt::query()
                ->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
                ->whereIn('source_id', $selectedIds)
                ->orderBy('id')
                ->get();

        $handoverIds = $receipts->isEmpty()
            ? []
            : CashHandoverItem::query()
                ->whereIn('financial_receipt_id', $receipts->pluck('id')->all())
                ->pluck('cash_handover_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

        $handovers = $handoverIds === []
            ? collect()
            : CashHandover::query()
                ->with(['items.receipt'])
                ->whereIn('id', $handoverIds)
                ->orderBy('id')
                ->get();

        $suspenseIds = $handovers
            ->map(fn (CashHandover $h): int => (int) ($h->metadata['suspense_amount_id'] ?? 0))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $suspenseAmounts = $suspenseIds === []
            ? collect()
            : UnifiedSuspenseAmount::query()
                ->whereIn('id', $suspenseIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

        $installmentPayments = $selectedIds === []
            ? collect()
            : InstallmentPayment::query()
                ->whereIn('payroll_record_id', $selectedIds)
                ->orderBy('id')
                ->get();

        [$referencedTreasuryIds, $originalTreasuryIds] = self::collectReferencedTreasuryIds($payments, $receipts, $handovers);

        $treasuryTransactions = $referencedTreasuryIds === []
            ? collect()
            : TreasuryTransaction::query()
                ->whereIn('id', $referencedTreasuryIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

        $reversalsByOriginal = self::loadReversalMovements($originalTreasuryIds, $treasuryTransactions);

        $companyIds = $selectedRecords->pluck('company_id')
            ->merge($counterparts->pluck('company_id'))
            ->merge($payments->pluck('company_id'))
            ->merge($receipts->pluck('company_id'))
            ->merge($handovers->pluck('company_id'))
            ->filter(fn ($id): bool => (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $companies = $companyIds === []
            ? collect()
            : Company::query()->whereIn('id', $companyIds)->orderBy('id')->get()->keyBy('id');

        $companyBalancesHalalas = [];
        foreach ($companyIds as $cid) {
            $companyBalancesHalalas[$cid] = DeletionAmounts::toHalalas(FinancialTreasuryService::balance($cid));
        }

        $branchCompanyMap = self::loadBranchCompanyMap($receipts, $approvalItems, $handovers);

        return [
            'counterparts' => $counterparts,
            'payments' => $payments,
            'approval_items' => $approvalItems,
            'approval_requests' => $approvalRequests,
            'external_approval_items_by_payment_id' => $externalApprovalItemsByPaymentId,
            'receipts' => $receipts,
            'handovers' => $handovers,
            'suspense_amounts' => $suspenseAmounts,
            'installment_payments' => $installmentPayments,
            'treasury_transactions' => $treasuryTransactions,
            'reversals_by_original_treasury_id' => $reversalsByOriginal,
            'companies' => $companies,
            'company_balances_halalas' => $companyBalancesHalalas,
            'branch_company_map' => $branchCompanyMap,
        ];
    }

    /**
     * Extract IDs of counterpart PayrollRecords referenced by deduction metadata on selected records.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  list<int>  $selectedIds
     * @return list<int>
     */
    public static function extractCounterpartIds(Collection $selectedRecords, array $selectedIds): array
    {
        $selectedLookup = array_fill_keys($selectedIds, true);
        $counterpartIds = [];

        $links = ['salary_deduction_allocations' => 'payroll_record_id', 'linked_collection_deductions' => 'collection_record_id'];
        foreach ($selectedRecords as $record) {
            foreach ($links as $map => $field) {
                foreach ((array) ($record->metadata[$map] ?? []) as $entry) {
                    $id = (int) ($entry[$field] ?? 0);
                    if ($id <= 0 || isset($selectedLookup[$id])) {
                        continue;
                    }
                    // A completed deletion retains the historical ID, not a live lock target.
                    if (in_array($entry['status'] ?? null, ['cancelled', 'reversed'], true)
                        && (int) ($entry['deleted_counterpart']['record_id'] ?? 0) === $id) {
                        continue;
                    }
                    $counterpartIds[$id] = true;
                }
            }
        }

        // A damaged record may have lost its own half of a reservation. Search the
        // opposite direction too, without loading unrelated payroll models.
        $candidates = PayrollRecord::query()
            ->whereNotIn('id', $selectedIds)
            ->where(fn ($query) => $query->whereNotNull('metadata->salary_deduction_allocations')
                ->orWhereNotNull('metadata->linked_collection_deductions'))
            ->select(['id', 'metadata'])
            ->toBase()
            ->cursor();

        foreach ($candidates as $candidate) {
            if (isset($counterpartIds[(int) $candidate->id])) {
                continue;
            }
            $meta = json_decode($candidate->metadata, true, flags: JSON_THROW_ON_ERROR);
            foreach ($links as $map => $field) {
                foreach ((array) ($meta[$map] ?? []) as $entry) {
                    if (isset($selectedLookup[(int) ($entry[$field] ?? 0)])
                        && in_array($entry['status'] ?? null, ['reserved', 'confirmed'], true)) {
                        $counterpartIds[(int) $candidate->id] = true;

                        break 2;
                    }
                }
            }
        }

        $ids = array_map('intval', array_keys($counterpartIds));
        sort($ids);

        return $ids;
    }

    /**
     * Collect all referenced treasury transaction IDs (originals + reversals).
     *
     * @param  Collection<int, PayrollPayment>  $payments
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @param  Collection<int, CashHandover>  $handovers
     * @return array{0: list<int>, 1: list<int>}
     */
    public static function collectReferencedTreasuryIds(Collection $payments, Collection $receipts, Collection $handovers): array
    {
        $all = [];
        $originals = [];

        foreach ($payments as $p) {
            $orig = (int) ($p->treasury_transaction_id ?? 0);
            $rev = (int) ($p->metadata['reversal_treasury_transaction_id'] ?? 0);
            if ($orig > 0) {
                $all[$orig] = true;
                $originals[$orig] = true;
            }
            if ($rev > 0) {
                $all[$rev] = true;
            }
        }

        foreach ($receipts as $r) {
            $orig = (int) ($r->metadata['treasury_transaction_id'] ?? 0);
            $rev = (int) ($r->metadata['reversal_treasury_transaction_id'] ?? 0);
            if ($orig > 0) {
                $all[$orig] = true;
                $originals[$orig] = true;
            }
            if ($rev > 0) {
                $all[$rev] = true;
            }
        }

        foreach ($handovers as $h) {
            $orig = (int) ($h->treasury_transaction_id ?? 0);
            $rev = (int) ($h->metadata['reversal_treasury_transaction_id'] ?? 0);
            if ($orig > 0) {
                $all[$orig] = true;
                $originals[$orig] = true;
            }
            if ($rev > 0) {
                $all[$rev] = true;
            }
        }

        $allIds = array_map('intval', array_keys($all));
        $origIds = array_map('intval', array_keys($originals));
        sort($allIds);
        sort($origIds);

        return [$allIds, $origIds];
    }

    /**
     * Load any reversal TreasuryTransactions referencing our original treasury IDs,
     * catching unrecorded or duplicate reversals on the ledger.
     *
     * @param  list<int>  $originalTreasuryIds
     * @param  Collection<int, TreasuryTransaction>  $treasuryMap
     * @return array<int, list<TreasuryTransaction>>
     */
    public static function loadReversalMovements(array $originalTreasuryIds, Collection &$treasuryMap, bool $lock = false): array
    {
        if ($originalTreasuryIds === []) {
            return [];
        }

        $idVariants = [];
        foreach ($originalTreasuryIds as $id) {
            $idVariants[] = $id;
            $idVariants[] = (string) $id;
        }

        $query = TreasuryTransaction::query()
            ->whereIn('metadata->reversal_of_treasury_transaction_id', $idVariants)
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $found = $query->get();
        $grouped = [];

        foreach ($found as $tx) {
            $treasuryMap->put((int) $tx->id, $tx);
            $origId = (int) ($tx->metadata['reversal_of_treasury_transaction_id'] ?? 0);
            if ($origId > 0) {
                $grouped[$origId][] = $tx;
            }
        }

        return $grouped;
    }

    /**
     * Batch-load branch_id => company_id map for branch integrity checks without N+1.
     *
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @param  Collection<int, FinancialApprovalRequestItem>  $approvalItems
     * @param  Collection<int, CashHandover>  $handovers
     * @return array<int, int>
     */
    public static function loadBranchCompanyMap(Collection $receipts, Collection $approvalItems, Collection $handovers): array
    {
        $branchIds = [];
        foreach ($receipts as $r) {
            if (is_numeric($r->branch_id) && (int) $r->branch_id > 0) {
                $branchIds[(int) $r->branch_id] = true;
            }
        }
        foreach ($approvalItems as $item) {
            if (is_numeric($item->branch_id) && (int) $item->branch_id > 0) {
                $branchIds[(int) $item->branch_id] = true;
            }
        }
        foreach ($handovers as $h) {
            if (is_numeric($h->branch_id) && (int) $h->branch_id > 0) {
                $branchIds[(int) $h->branch_id] = true;
            }
            foreach ($h->items as $hi) {
                if ($hi->receipt && is_numeric($hi->receipt->branch_id) && (int) $hi->receipt->branch_id > 0) {
                    $branchIds[(int) $hi->receipt->branch_id] = true;
                }
            }
        }

        if ($branchIds === []) {
            return [];
        }

        return Branch::query()
            ->whereIn('id', array_keys($branchIds))
            ->pluck('company_id', 'id')
            ->mapWithKeys(fn ($companyId, $branchId): array => [(int) $branchId => (int) $companyId])
            ->all();
    }
}
