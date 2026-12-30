<?php

namespace App\Services\Payroll\Deletion;

use App\Enums\Payroll\FinancialApprovalStatus;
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
use App\Services\Payroll\PayrollRecordDeletionAnalyzer;
use Illuminate\Validation\ValidationException;

final class DeletionLockPlanner
{
    /**
     * Lock every dependent row in canonical order and return the locked state.
     *
     * @param  list<int>  $ids
     * @param  array{approval_request_ids: list<int>, company_ids: list<int>, counterpart_ids: list<int>}  $preDiscovery
     * @return array<string, mixed>
     */
    public static function lock(array $ids, array $preDiscovery): array
    {
        // 1. Lock known FinancialApprovalRequest headers first (matches FinancialApprovalService order).
        $lockedApprovalRequests = $preDiscovery['approval_request_ids'] === []
            ? collect()
            : FinancialApprovalRequest::query()
                ->whereIn('id', $preDiscovery['approval_request_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        foreach ($lockedApprovalRequests as $req) {
            if ($req->status instanceof FinancialApprovalStatus && $req->status->isPending()) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('finance.payroll_records.permanent_deletion.blockers.active_approval_request', [
                        'number' => (string) ($req->request_number ?? '#'.$req->id),
                    ]),
                ]);
            }
        }

        // 2. Lock known companies in ascending ID order.
        $lockedCompanyIds = $preDiscovery['company_ids'];
        $lockedCompanies = $lockedCompanyIds === []
            ? collect()
            : Company::query()
                ->whereIn('id', $lockedCompanyIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        // 3. Lock selected + known counterpart PayrollRecords in ascending ID order.
        $initialRecordIds = array_values(array_unique(array_merge($ids, $preDiscovery['counterpart_ids'])));
        sort($initialRecordIds);

        $lockedAllRecords = PayrollRecord::query()
            ->with(['company:id,trade_name', 'employee.user:id,name'])
            ->whereIn('id', $initialRecordIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $selectedLookup = array_fill_keys($ids, true);
        $lockedSelected = $lockedAllRecords->filter(fn (PayrollRecord $r): bool => isset($selectedLookup[(int) $r->id]));
        DeletionGuards::assertAllRecordsFound($ids, $lockedSelected);

        // Re-discover counterparts & companies from locked records — abort if new ones appeared.
        $liveCounterpartIds = PayrollRecordDeletionAnalyzer::extractCounterpartIds($lockedSelected, $ids);
        foreach ($liveCounterpartIds as $cpId) {
            if (! $lockedAllRecords->has($cpId)) {
                DeletionGuards::throwPreviewChanged();
            }
        }
        $lockedCounterparts = $lockedAllRecords->filter(fn (PayrollRecord $r): bool => in_array((int) $r->id, $liveCounterpartIds, true));

        foreach ($lockedSelected->union($lockedCounterparts) as $rec) {
            if ((int) $rec->company_id > 0 && ! $lockedCompanies->has((int) $rec->company_id)) {
                DeletionGuards::throwPreviewChanged();
            }
        }

        $allActiveRecordIds = array_values(array_unique(array_merge($ids, $liveCounterpartIds)));
        sort($allActiveRecordIds);

        // 4. Lock PayrollPayments for selected records (ascending ID).
        $lockedPayments = PayrollPayment::query()
            ->whereIn('payroll_record_id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $paymentIds = $lockedPayments->pluck('id')->map(fn ($id): int => (int) $id)->all();

        // 5. Lock FinancialApprovalRequestItems for selected + counterpart records and external payment links.
        $lockedApprovalItems = FinancialApprovalRequestItem::query()
            ->whereIn('payroll_record_id', $allActiveRecordIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $externalApprovalItems = $paymentIds === []
            ? collect()
            : FinancialApprovalRequestItem::query()
                ->whereIn('payroll_payment_id', $paymentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

        $externalApprovalItemsByPaymentId = [];
        foreach ($externalApprovalItems as $extItem) {
            $externalApprovalItemsByPaymentId[(int) $extItem->payroll_payment_id][] = $extItem;
        }

        // Verify NO new FinancialApprovalRequest header appeared after Step 1.
        $discoveredHeaderIds = $lockedApprovalItems->pluck('request_id')
            ->merge($externalApprovalItems->pluck('request_id'))
            ->merge($lockedPayments->map(fn (PayrollPayment $p): int => (int) ($p->metadata['approval_request_id'] ?? 0)))
            ->filter(fn ($id): bool => (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all();

        foreach ($discoveredHeaderIds as $headerId) {
            if (! $lockedApprovalRequests->has($headerId)) {
                DeletionGuards::throwPreviewChanged();
            }
        }

        // 6. Lock Handovers, HandoverItems, and FinancialReceipts in canonical ascending ID order.
        $selectedReceiptIds = FinancialReceipt::query()
            ->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
            ->whereIn('source_id', $ids)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $handoverIds = $selectedReceiptIds === []
            ? []
            : CashHandoverItem::query()
                ->whereIn('financial_receipt_id', $selectedReceiptIds)
                ->pluck('cash_handover_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

        $lockedHandovers = $handoverIds === []
            ? collect()
            : CashHandover::query()
                ->whereIn('id', $handoverIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

        foreach ($lockedHandovers as $handover) {
            if ((int) $handover->company_id > 0 && ! $lockedCompanies->has((int) $handover->company_id)) {
                DeletionGuards::throwPreviewChanged();
            }
        }

        $lockedHandoverItems = $handoverIds === []
            ? collect()
            : CashHandoverItem::query()
                ->whereIn('cash_handover_id', $handoverIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

        $allReceiptIdsToLock = array_values(array_unique(array_merge(
            $selectedReceiptIds,
            $lockedHandoverItems->pluck('financial_receipt_id')->map(fn ($id): int => (int) $id)->all(),
        )));
        sort($allReceiptIdsToLock);

        $allLockedReceiptsMap = $allReceiptIdsToLock === []
            ? collect()
            : FinancialReceipt::query()
                ->whereIn('id', $allReceiptIdsToLock)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        // Attach locked items & locked receipts onto locked handovers without extra queries.
        $itemsByHandoverId = $lockedHandoverItems->groupBy('cash_handover_id');
        foreach ($lockedHandovers as $handover) {
            $hItems = $itemsByHandoverId->get((int) $handover->id, collect());
            foreach ($hItems as $hi) {
                $hi->setRelation('receipt', $allLockedReceiptsMap->get((int) $hi->financial_receipt_id));
            }
            $handover->setRelation('items', $hItems);
        }

        // Re-read selected receipts under lock (catches any receipt created concurrently for selected records).
        $lockedSelectedReceipts = FinancialReceipt::query()
            ->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
            ->whereIn('source_id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($lockedSelectedReceipts as $r) {
            if (! $allLockedReceiptsMap->has((int) $r->id)) {
                DeletionGuards::throwPreviewChanged();
            }
            if ((int) $r->company_id > 0 && ! $lockedCompanies->has((int) $r->company_id)) {
                DeletionGuards::throwPreviewChanged();
            }
        }

        // A handover can be submitted between discovery and the receipt locks.
        // Re-read its links under lock without acquiring new headers out of order.
        if ($lockedSelectedReceipts->isNotEmpty()) {
            $liveHandoverIds = CashHandoverItem::query()
                ->whereIn('financial_receipt_id', $lockedSelectedReceipts->pluck('id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('cash_handover_id');

            if ($liveHandoverIds->diff($lockedHandovers->pluck('id'))->isNotEmpty()) {
                DeletionGuards::throwPreviewChanged();
            }
        }

        // 7. Lock UnifiedSuspenseAmounts, TreasuryTransactions, and check InstallmentPayments under lock.
        $suspenseIds = $lockedHandovers
            ->map(fn (CashHandover $h): int => (int) ($h->metadata['suspense_amount_id'] ?? 0))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $lockedSuspense = $suspenseIds === []
            ? collect()
            : UnifiedSuspenseAmount::query()
                ->whereIn('id', $suspenseIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        $lockedInstallments = InstallmentPayment::query()
            ->whereIn('payroll_record_id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        [$referencedTreasuryIds, $originalTreasuryIds] = PayrollRecordDeletionAnalyzer::collectReferencedTreasuryIds(
            $lockedPayments,
            $lockedSelectedReceipts,
            $lockedHandovers,
        );

        $lockedTreasuryMap = $referencedTreasuryIds === []
            ? collect()
            : TreasuryTransaction::query()
                ->whereIn('id', $referencedTreasuryIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        $reversalsByOriginal = PayrollRecordDeletionAnalyzer::loadReversalMovements(
            $originalTreasuryIds,
            $lockedTreasuryMap,
            lock: true,
        );

        // Lock latest TreasuryTransaction per company to capture exact current balance under lock.
        $companyBalancesBeforeHalalas = [];
        foreach ($lockedCompanies->keys()->sort()->values() as $cid) {
            $companyId = (int) $cid;
            $lastTx = TreasuryTransaction::query()
                ->where('company_id', $companyId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            $companyBalancesBeforeHalalas[$companyId] = PayrollRecordDeletionAnalyzer::toHalalas($lastTx?->balance_after ?? 0);
        }

        $branchCompanyMap = PayrollRecordDeletionAnalyzer::loadBranchCompanyMap(
            $lockedSelectedReceipts,
            $lockedApprovalItems,
            $lockedHandovers,
        );

        $lockedDeps = [
            'counterparts' => $lockedCounterparts,
            'payments' => $lockedPayments,
            'approval_items' => $lockedApprovalItems,
            'approval_requests' => $lockedApprovalRequests,
            'external_approval_items_by_payment_id' => $externalApprovalItemsByPaymentId,
            'receipts' => $lockedSelectedReceipts,
            'handovers' => $lockedHandovers,
            'suspense_amounts' => $lockedSuspense,
            'installment_payments' => $lockedInstallments,
            'treasury_transactions' => $lockedTreasuryMap,
            'reversals_by_original_treasury_id' => $reversalsByOriginal,
            'companies' => $lockedCompanies,
            'company_balances_halalas' => $companyBalancesBeforeHalalas,
            'branch_company_map' => $branchCompanyMap,
        ];

        return [
            'deps' => $lockedDeps,
            'all_records' => $lockedAllRecords,
            'selected' => $lockedSelected,
            'counterparts' => $lockedCounterparts,
            'payments' => $lockedPayments,
            'approval_items' => $lockedApprovalItems,
            'receipts' => $lockedSelectedReceipts,
            'handovers' => $lockedHandovers,
            'balances_before' => $companyBalancesBeforeHalalas,
        ];
    }

    /**
     * Pre-discover approval headers, companies, and counterpart record IDs before acquiring locks.
     *
     * @param  list<int>  $ids
     * @return array{approval_request_ids: list<int>, company_ids: list<int>, counterpart_ids: list<int>}
     */
    public static function preDiscoverLockTargets(array $ids): array
    {
        $selected = PayrollRecord::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $counterpartIds = PayrollRecordDeletionAnalyzer::extractCounterpartIds($selected, $ids);
        $allRecordIds = array_values(array_unique(array_merge($ids, $counterpartIds)));
        sort($allRecordIds);

        $counterpartCompanies = $counterpartIds === []
            ? collect()
            : PayrollRecord::query()->whereIn('id', $counterpartIds)->pluck('company_id');

        $payments = PayrollPayment::query()
            ->whereIn('payroll_record_id', $ids)
            ->get(['id', 'company_id', 'metadata']);

        $paymentIds = $payments->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $itemRequestIds = FinancialApprovalRequestItem::query()
            ->whereIn('payroll_record_id', $allRecordIds)
            ->pluck('request_id');

        $externalRequestIds = $paymentIds === []
            ? collect()
            : FinancialApprovalRequestItem::query()
                ->whereIn('payroll_payment_id', $paymentIds)
                ->pluck('request_id');

        $paymentMetaRequestIds = $payments
            ->map(fn (PayrollPayment $p): int => (int) ($p->metadata['approval_request_id'] ?? 0))
            ->filter(fn (int $id): bool => $id > 0);

        $approvalRequestIds = $itemRequestIds
            ->merge($externalRequestIds)
            ->merge($paymentMetaRequestIds)
            ->filter(fn ($id): bool => (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $receipts = FinancialReceipt::query()
            ->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
            ->whereIn('source_id', $ids)
            ->get(['id', 'company_id']);

        $handoverCompanies = $receipts->isEmpty()
            ? collect()
            : CashHandover::query()
                ->whereIn('id', CashHandoverItem::query()->whereIn('financial_receipt_id', $receipts->pluck('id'))->select('cash_handover_id'))
                ->pluck('company_id');

        $companyIds = $selected->pluck('company_id')
            ->merge($counterpartCompanies)
            ->merge($payments->pluck('company_id'))
            ->merge($receipts->pluck('company_id'))
            ->merge($handoverCompanies)
            ->filter(fn ($id): bool => (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [
            'approval_request_ids' => $approvalRequestIds,
            'company_ids' => $companyIds,
            'counterpart_ids' => $counterpartIds,
        ];
    }
}
