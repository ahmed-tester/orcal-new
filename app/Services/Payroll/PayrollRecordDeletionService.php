<?php

namespace App\Services\Payroll;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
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
use App\Models\User;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Operations\OperationsAuditService;
use App\Services\Performance\PerformanceDashboardCacheService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Authoritative permanent deletion & financial reversal service for PayrollRecord
 * (both payroll disbursement and payroll collection records).
 *
 * Restricted exclusively to active Super Admins via PayrollRecordPolicy::deletePermanently.
 * Enforces batch limits, deterministic preview fingerprints, canonical lock ordering,
 * INCOMING-before-OUTGOING reversal sequencing, strict post-reversal verification,
 * immutable document archiving, proof preservation, and permanent audit logging.
 */
final class PayrollRecordDeletionService
{
    public const MAX_BATCH_SIZE = 50;

    private const MAX_LOCK_RETRIES = 3;

    /** @var array<int, true> */
    private static array $authorizedDeletingRecordIds = [];

    /** @var array<int, true> */
    private static array $authorizedArchivingReceiptIds = [];

    /** @var array<int, true> */
    private static array $authorizedArchivingPaymentIds = [];

    /** @var array<int, true> */
    private static array $authorizedArchivingApprovalItemIds = [];

    public static function maxBatchSize(): int
    {
        return max(1, (int) config('payroll.permanent_deletion.max_batch_size', self::MAX_BATCH_SIZE));
    }

    public static function isAuthorizedDeletionInProgress(int $recordId): bool
    {
        return $recordId > 0
            && DB::transactionLevel() > 0
            && isset(self::$authorizedDeletingRecordIds[$recordId]);
    }

    public static function isAuthorizedReceiptArchivingInProgress(int $receiptId): bool
    {
        return $receiptId > 0
            && DB::transactionLevel() > 0
            && isset(self::$authorizedArchivingReceiptIds[$receiptId]);
    }

    public static function isAuthorizedPaymentArchivingInProgress(int $paymentId): bool
    {
        return $paymentId > 0
            && DB::transactionLevel() > 0
            && isset(self::$authorizedArchivingPaymentIds[$paymentId]);
    }

    public static function isAuthorizedApprovalItemArchivingInProgress(int $itemId): bool
    {
        return $itemId > 0
            && DB::transactionLevel() > 0
            && isset(self::$authorizedArchivingApprovalItemIds[$itemId]);
    }

    /**
     * Read-only preview of linked documents, hard blockers, treasury impacts per company,
     * surviving counterpart impacts, and deterministic state fingerprint.
     *
     * @param  array<int, int|string>  $recordIds
     * @return array<string, mixed>
     */
    public static function preview(array $recordIds, ?User $user = null): array
    {
        $actor = self::assertActiveSuperAdmin($user);
        $ids = self::normalizeAndValidateIds($recordIds);

        $records = PayrollRecord::query()
            ->with(['company:id,trade_name', 'employee.user:id,name'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        self::assertAllRecordsFound($ids, $records);

        $analysis = PayrollRecordDeletionAnalyzer::analyze($records);

        return [
            'fingerprint' => $analysis['fingerprint'],
            'can_proceed' => ! $analysis['has_blockers'],
            'has_blockers' => $analysis['has_blockers'],
            'blockers' => $analysis['blockers'],
            'record_count' => $records->count(),
            'max_batch_size' => self::maxBatchSize(),
            'records' => $analysis['records'],
            'surviving_counterparts' => $analysis['surviving_counterparts'],
            'counts' => $analysis['counts'],
            'company_impacts' => $analysis['company_impacts'],
            'actor_id' => (int) $actor->id,
        ];
    }

    /**
     * Atomically reverse all financial effects (INCOMING first, OUTGOING second),
     * verify ledger & counterpart integrity, archive linked documents without deleting them,
     * hard-delete selected PayrollRecords, and record immutable audit logs.
     *
     * @param  array<int, int|string>  $recordIds
     * @return array<string, mixed>
     */
    public static function execute(
        array $recordIds,
        string $reason,
        ?User $user,
        ?string $expectedFingerprint = null,
    ): array {
        $actor = self::assertActiveSuperAdmin($user);

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('finance.payroll_records.permanent_deletion.errors.reason_required'),
            ]);
        }

        $expectedFingerprint = trim((string) $expectedFingerprint);
        if ($expectedFingerprint === '') {
            throw ValidationException::withMessages([
                'preview_fingerprint' => __('finance.payroll_records.permanent_deletion.errors.fingerprint_required'),
            ]);
        }

        $ids = self::normalizeAndValidateIds($recordIds);

        $attempt = 0;
        while (true) {
            $attempt++;

            try {
                return self::executeAttempt($ids, $reason, $actor, $expectedFingerprint);
            } catch (QueryException $exception) {
                if ($attempt < self::MAX_LOCK_RETRIES && self::isTransientLockConflict($exception)) {
                    usleep(50_000 * $attempt);

                    continue;
                }

                throw $exception;
            }
        }
    }

    /**
     * Single transactional execution attempt with canonical lock ordering and full re-verification.
     *
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private static function executeAttempt(
        array $ids,
        string $reason,
        User $actor,
        string $expectedFingerprint,
    ): array {
        // Pre-discover candidate lock sets outside the transaction so we can lock
        // in strict canonical order: approval headers -> companies -> payroll_records -> dependents.
        $preDiscovery = self::preDiscoverLockTargets($ids);

        return DB::transaction(function () use ($ids, $reason, $actor, $expectedFingerprint, $preDiscovery): array {
            // Re-verify live active Super Admin inside the transaction before any write.
            $actor = self::assertActiveSuperAdmin($actor);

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
            self::assertAllRecordsFound($ids, $lockedSelected);

            // Re-discover counterparts & companies from locked records — abort if new ones appeared.
            $liveCounterpartIds = PayrollRecordDeletionAnalyzer::extractCounterpartIds($lockedSelected, $ids);
            foreach ($liveCounterpartIds as $cpId) {
                if (! $lockedAllRecords->has($cpId)) {
                    self::throwPreviewChanged();
                }
            }
            $lockedCounterparts = $lockedAllRecords->filter(fn (PayrollRecord $r): bool => in_array((int) $r->id, $liveCounterpartIds, true));

            foreach ($lockedSelected->union($lockedCounterparts) as $rec) {
                if ((int) $rec->company_id > 0 && ! $lockedCompanies->has((int) $rec->company_id)) {
                    self::throwPreviewChanged();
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
                    self::throwPreviewChanged();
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
                    self::throwPreviewChanged();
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
                    self::throwPreviewChanged();
                }
                if ((int) $r->company_id > 0 && ! $lockedCompanies->has((int) $r->company_id)) {
                    self::throwPreviewChanged();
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
                    self::throwPreviewChanged();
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

            // 8. Re-analyze locked state, enforce zero blockers, and verify exact fingerprint match.
            $analysis = PayrollRecordDeletionAnalyzer::analyzeWithDependents($lockedSelected, $lockedDeps);

            if ($analysis['has_blockers']) {
                $firstMessage = $analysis['blockers'][0]['message']
                    ?? __('finance.payroll_records.permanent_deletion.errors.has_blockers');

                throw ValidationException::withMessages([
                    'payroll_record' => $firstMessage,
                ]);
            }

            if (! hash_equals($expectedFingerprint, $analysis['fingerprint'])) {
                self::throwPreviewChanged();
            }

            // 9. Capture immutable pre-reversal snapshots in memory for audit & archival.
            $batchId = 'prdel:'.Str::uuid()->toString();
            $deletedAt = now()->toDateTimeString();
            $preSnapshots = self::capturePreReversalSnapshots(
                selectedRecords: $lockedSelected,
                payments: $lockedPayments,
                approvalItems: $lockedApprovalItems,
                receipts: $lockedSelectedReceipts,
                handovers: $lockedHandovers,
                companyBalancesBeforeHalalas: $companyBalancesBeforeHalalas,
                reason: $reason,
                actor: $actor,
                deletedAt: $deletedAt,
                batchId: $batchId,
            );

            // 10. Execute reversals in strict accounting order:
            //     1) INCOMING: PayrollPayments
            //     2) Deductions: cancel reserved, reverse confirmed
            //     3) Saudi compensation grant allocations
            //     4) OUTGOING: CashHandovers (cancel submitted, reverse confirmed)
            //     5) OUTGOING (non-cash): FinancialReceipts (cancel pending, reverse confirmed)
            $auditTrailByRecord = [];
            foreach ($ids as $recId) {
                $auditTrailByRecord[$recId] = [
                    'payments' => [],
                    'approval_items' => [],
                    'deductions_cancelled' => [],
                    'deductions_reversed' => [],
                    'handovers_cancelled' => [],
                    'handovers_reversed' => [],
                    'receipts' => [],
                ];
            }

            $plan = $analysis['plan'];

            // 10.1 Reverse active PayrollPayments (INCOMING first).
            $paymentsById = $lockedPayments->keyBy('id');
            foreach ($plan['payments_to_reverse'] as $paymentId) {
                /** @var PayrollPayment $payment */
                $payment = $paymentsById->get($paymentId)->fresh(['payrollRecord']);
                $reversedPayment = PayrollDisbursementService::reverse(
                    payment: $payment,
                    reason: $reason,
                    actor: $actor,
                    suppressSideEffects: true,
                );
                $paymentsById->put($paymentId, $reversedPayment);
            }

            // Refresh all locked records after payment reversals.
            self::refreshRecordsMap($lockedAllRecords);
            self::refreshRecordsMap($lockedSelected);
            self::refreshRecordsMap($lockedCounterparts);

            // 10.2 Cancel reserved & reverse confirmed deductions (once per pair).
            foreach ($plan['deductions_to_cancel'] as $ded) {
                $colId = (int) $ded['collection_record_id'];
                $payId = (int) $ded['payroll_record_id'];
                $reqKey = (string) $ded['request_key'];

                $colRecord = $lockedAllRecords->get($colId)->fresh();
                $payRecord = $lockedAllRecords->get($payId)->fresh();
                $deletedContext = self::resolveDeletedCounterpartContext($colId, $payId, $selectedLookup, $preSnapshots);

                $cancelled = PayrollDeductionSettlementService::cancelReserved(
                    collection: $colRecord,
                    payroll: $payRecord,
                    requestKey: $reqKey,
                    reason: $reason,
                    actor: $actor,
                    deletedRecordContext: $deletedContext,
                );

                if (isset($auditTrailByRecord[$colId])) {
                    $auditTrailByRecord[$colId]['deductions_cancelled'][] = $cancelled;
                }
                if (isset($auditTrailByRecord[$payId])) {
                    $auditTrailByRecord[$payId]['deductions_cancelled'][] = $cancelled;
                }

                $lockedAllRecords->put($colId, $colRecord->fresh());
                $lockedAllRecords->put($payId, $payRecord->fresh());
            }

            foreach ($plan['deductions_to_reverse'] as $ded) {
                $colId = (int) $ded['collection_record_id'];
                $payId = (int) $ded['payroll_record_id'];
                $reqKey = (string) $ded['request_key'];

                $colRecord = $lockedAllRecords->get($colId)->fresh();
                $payRecord = $lockedAllRecords->get($payId)->fresh();
                $deletedContext = self::resolveDeletedCounterpartContext($colId, $payId, $selectedLookup, $preSnapshots);

                $reversed = PayrollDeductionSettlementService::reverse(
                    collection: $colRecord,
                    payroll: $payRecord,
                    requestKey: $reqKey,
                    reason: $reason,
                    actor: $actor,
                    deletedRecordContext: $deletedContext,
                );

                if (isset($auditTrailByRecord[$colId])) {
                    $auditTrailByRecord[$colId]['deductions_reversed'][] = $reversed;
                }
                if (isset($auditTrailByRecord[$payId])) {
                    $auditTrailByRecord[$payId]['deductions_reversed'][] = $reversed;
                }

                $lockedAllRecords->put($colId, $colRecord->fresh());
                $lockedAllRecords->put($payId, $payRecord->fresh());
            }

            self::refreshRecordsMap($lockedSelected);
            self::refreshRecordsMap($lockedCounterparts);

            // 10.3 Reverse Saudi compensation grant allocations on selected payroll records.
            foreach ($lockedSelected->sortBy('id') as $selectedRec) {
                if ($selectedRec->isPayroll()) {
                    $freshRec = $selectedRec->fresh();
                    SaudiCompensationGrantService::reverseAllocationsForRecord($freshRec, $reason);
                    $lockedSelected->put((int) $freshRec->id, $freshRec->fresh());
                }
            }

            // 10.4 Cancel SUBMITTED and reverse CONFIRMED exclusive CashHandovers (OUTGOING).
            $handoversById = $lockedHandovers->keyBy('id');
            foreach ($plan['handovers_to_cancel'] as $handoverId) {
                /** @var CashHandover $handover */
                $handover = $handoversById->get($handoverId)->fresh(['items.receipt']);
                $affectedRecIds = self::handoverAffectedRecordIds($handover, $selectedLookup);
                $cancelledHandover = CashHandoverService::cancel($handover, $actor, $reason);
                $handoversById->put($handoverId, $cancelledHandover);

                foreach ($affectedRecIds as $recId) {
                    $auditTrailByRecord[$recId]['handovers_cancelled'][] = [
                        'handover_id' => (int) $cancelledHandover->id,
                        'handover_number' => (string) $cancelledHandover->handover_number,
                        'requested_amount' => round((float) $cancelledHandover->total_requested_amount, 2),
                    ];
                }
            }

            foreach ($plan['handovers_to_reverse'] as $handoverId) {
                /** @var CashHandover $handover */
                $handover = $handoversById->get($handoverId)->fresh(['items.receipt']);
                $affectedRecIds = self::handoverAffectedRecordIds($handover, $selectedLookup);
                $reversedHandover = CashHandoverService::reverse(
                    handover: $handover,
                    reason: $reason,
                    user: $actor,
                    suppressSideEffects: true,
                );
                $handoversById->put($handoverId, $reversedHandover);

                foreach ($affectedRecIds as $recId) {
                    $auditTrailByRecord[$recId]['handovers_reversed'][] = [
                        'handover_id' => (int) $reversedHandover->id,
                        'handover_number' => (string) $reversedHandover->handover_number,
                        'confirmed_amount' => round((float) $reversedHandover->total_confirmed_amount, 2),
                        'extra_amount' => round((float) ($reversedHandover->metadata['extra_amount'] ?? 0), 2),
                        'original_treasury_id' => $reversedHandover->treasury_transaction_id ? (int) $reversedHandover->treasury_transaction_id : null,
                        'reversal_treasury_id' => isset($reversedHandover->metadata['reversal_treasury_transaction_id'])
                            ? (int) $reversedHandover->metadata['reversal_treasury_transaction_id']
                            : null,
                    ];
                }
            }

            // 10.5 Cancel PENDING and reverse CONFIRMED FinancialReceipts (OUTGOING for non-cash).
            $receiptsById = $lockedSelectedReceipts->keyBy('id');
            foreach ($plan['receipts_to_cancel'] as $receiptId) {
                /** @var FinancialReceipt $receipt */
                $receipt = $receiptsById->get($receiptId)->fresh();
                $cancelledReceipt = FinancialReceiptService::cancelPending($receipt, $reason, $actor);
                $receiptsById->put($receiptId, $cancelledReceipt);
            }

            foreach ($plan['receipts_to_reverse'] as $receiptId) {
                /** @var FinancialReceipt $receipt */
                $receipt = $receiptsById->get($receiptId)->fresh();
                $reversedReceipt = FinancialReceiptService::reverse(
                    receipt: $receipt,
                    reason: $reason,
                    user: $actor,
                    suppressSideEffects: true,
                );
                $receiptsById->put($receiptId, $reversedReceipt);
            }

            // 11. Post-reversal verification BEFORE unlinking or deleting!
            self::refreshRecordsMap($lockedSelected);
            self::refreshRecordsMap($lockedCounterparts);
            // suppressSideEffects also skips the receipt connector's normal totals sync.
            foreach ($receiptsById->only($plan['receipts_to_reverse'])->pluck('source_id')->unique() as $id) {
                PayrollRecordFinancialService::syncCollection($lockedSelected->get((int) $id));
            }
            $settled = PayrollRecordDeletionAnalyzer::analyze($lockedSelected);
            if ($settled['has_blockers'] || array_filter($settled['plan']) !== []) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                ]);
            }
            foreach ($analysis['surviving_counterparts'] as $expected) {
                $survivor = $lockedCounterparts->get($expected['id']);
                if (! $survivor || PayrollRecordDeletionAnalyzer::toHalalas($survivor->remaining_amount)
                    !== PayrollRecordDeletionAnalyzer::toHalalas($expected['remaining_after'])) {
                    throw ValidationException::withMessages([
                        'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.post_reversal_mismatch'),
                    ]);
                }
            }

            $companyBalancesAfterHalalas = self::verifyPostReversalState(
                selectedIds: $ids,
                selectedRecords: $lockedSelected,
                counterparts: $lockedCounterparts,
                paymentsById: $paymentsById,
                receiptsById: $receiptsById,
                handoversById: $handoversById,
                expectedImpactsByCompanyId: $analysis['company_impacts_by_id'],
            );

            // 12. Archive FK-constrained rows (PayrollPayments & FinancialApprovalRequestItems)
            //     BEFORE deleting PayrollRecords, using saveOrFail() inside authorized archiving contexts.
            foreach ($paymentsById->sortBy('id') as $payment) {
                $freshPayment = $payment->fresh();
                $recId = (int) $freshPayment->payroll_record_id;
                $deletedSnapshot = $preSnapshots['records'][$recId]['deleted_source'];

                $meta = is_array($freshPayment->metadata) ? $freshPayment->metadata : [];
                $meta['deleted_source'] = $deletedSnapshot;

                self::runAuthorizedPaymentArchiving((int) $freshPayment->id, static function () use ($freshPayment, $meta): void {
                    $freshPayment->payroll_record_id = null;
                    $freshPayment->metadata = $meta;
                    self::requireWrite($freshPayment->saveOrFail());
                });

                $auditTrailByRecord[$recId]['payments'][] = [
                    'payment_id' => (int) $freshPayment->id,
                    'payment_number' => (string) $freshPayment->payment_number,
                    'amount' => round((float) $freshPayment->amount, 2),
                    'payment_method' => (string) $freshPayment->payment_method,
                    'original_treasury_id' => $freshPayment->treasury_transaction_id ? (int) $freshPayment->treasury_transaction_id : null,
                    'reversal_treasury_id' => isset($meta['reversal_treasury_transaction_id'])
                        ? (int) $meta['reversal_treasury_transaction_id']
                        : null,
                ];
            }

            $selectedApprovalItems = $lockedApprovalItems
                ->filter(fn (FinancialApprovalRequestItem $item): bool => isset($selectedLookup[(int) $item->payroll_record_id]))
                ->sortBy('id');

            foreach ($selectedApprovalItems as $item) {
                $freshItem = $item->fresh();
                $recId = (int) $freshItem->payroll_record_id;
                $deletedSnapshot = $preSnapshots['records'][$recId]['deleted_source'];

                $snapshot = is_array($freshItem->snapshot) ? $freshItem->snapshot : [];
                $snapshot['deleted_payroll_record'] = $deletedSnapshot;

                self::runAuthorizedApprovalItemArchiving((int) $freshItem->id, static function () use ($freshItem, $snapshot): void {
                    $freshItem->payroll_record_id = null;
                    $freshItem->snapshot = $snapshot;
                    self::requireWrite($freshItem->saveOrFail());
                });

                $auditTrailByRecord[$recId]['approval_items'][] = [
                    'item_id' => (int) $freshItem->id,
                    'request_id' => (int) $freshItem->request_id,
                    'version' => (int) $freshItem->version,
                    'status' => $freshItem->status?->value,
                    'requested_amount' => round((float) $freshItem->requested_amount, 2),
                    'payroll_payment_id' => $freshItem->payroll_payment_id ? (int) $freshItem->payroll_payment_id : null,
                ];
            }

            // 13. Hard-delete selected PayrollRecords inside authorized deletion context
            //     while FinancialReceipts still carry source_id = $record->id so PayrollRecordObserver runs genuinely!
            $deletedModels = [];
            self::runAuthorizedDeletion($ids, function () use ($lockedSelected, &$deletedModels): void {
                foreach ($lockedSelected->sortBy('id') as $selectedRec) {
                    $freshRec = $selectedRec->fresh();
                    if (! $freshRec || $freshRec->delete() !== true) {
                        throw ValidationException::withMessages([
                            'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.delete_failed'),
                        ]);
                    }
                    $deletedModels[(int) $freshRec->id] = $freshRec;
                }
            });

            // 14. Archive FinancialReceipts immediately after deleting PayrollRecords (source_id = 0 + deleted_source).
            foreach ($receiptsById->sortBy('id') as $receipt) {
                $freshReceipt = $receipt->fresh();
                $recId = (int) $freshReceipt->source_id;
                $deletedSnapshot = $preSnapshots['records'][$recId]['deleted_source'];

                $meta = is_array($freshReceipt->metadata) ? $freshReceipt->metadata : [];
                $meta['deleted_source'] = $deletedSnapshot;

                self::runAuthorizedReceiptArchiving((int) $freshReceipt->id, static function () use ($freshReceipt, $meta): void {
                    $freshReceipt->source_id = 0;
                    $freshReceipt->metadata = $meta;
                    self::requireWrite($freshReceipt->saveOrFail());
                });

                $auditTrailByRecord[$recId]['receipts'][] = [
                    'receipt_id' => (int) $freshReceipt->id,
                    'receipt_number' => (string) $freshReceipt->receipt_number,
                    'status' => $freshReceipt->status?->value,
                    'payment_method' => $freshReceipt->payment_method?->value,
                    'amount' => round((float) $freshReceipt->amount, 2),
                    'original_treasury_id' => isset($meta['treasury_transaction_id']) ? (int) $meta['treasury_transaction_id'] : null,
                    'reversal_treasury_id' => isset($meta['reversal_treasury_transaction_id']) ? (int) $meta['reversal_treasury_transaction_id'] : null,
                ];
            }

            // 15. Write immutable UnifiedAuditLog entries & mark uncommitted retired numbers.
            $retiredNumbers = [];
            $balancesSummary = [];
            foreach ($companyBalancesBeforeHalalas as $cid => $beforeHalalas) {
                $afterHalalas = $companyBalancesAfterHalalas[$cid] ?? $beforeHalalas;
                $balancesSummary[$cid] = [
                    'before' => PayrollRecordDeletionAnalyzer::fromHalalas($beforeHalalas),
                    'after' => PayrollRecordDeletionAnalyzer::fromHalalas($afterHalalas),
                ];
            }

            foreach ($ids as $recId) {
                $snap = $preSnapshots['records'][$recId];
                $companyId = (int) $snap['company_id'];
                $recordNumber = (string) $snap['record_number'];

                $audit = OperationsAuditService::recordFor(
                    model: $deletedModels[$recId],
                    actionType: 'payroll_record_deleted_permanently',
                    oldStatus: $snap['old_status'],
                    newStatus: 'deleted_permanently',
                    payload: [
                        'batch_id' => $batchId,
                        'reason' => $reason,
                        'company_id' => $companyId,
                        'record_id' => $recId,
                        'record_number' => $recordNumber,
                        'employee_id' => (int) $snap['employee_id'],
                        'employee_name' => $snap['employee_name'],
                        'operation_type' => $snap['operation_type'],
                        'payroll_month' => $snap['payroll_month'],
                        'net_amount' => $snap['net_amount'],
                        'paid_amount_before' => $snap['paid_amount_before'],
                        'remaining_amount_before' => $snap['remaining_amount_before'],
                        'compensation_allocations_before' => $snap['compensation_allocations_before'],
                        'deductions_before' => $snap['deductions_before'],
                        'documents_before' => $snap['documents_before'],
                        'compensation_allocations_after' => $deletedModels[$recId]->metadata['compensation_allocations'] ?? [],
                        'remaining_amount_after' => (float) $deletedModels[$recId]->remaining_amount,
                        'paid_amount_after' => (float) $deletedModels[$recId]->paid_amount,
                        'preserved_financial_proofs' => $snap['preserved_financial_proofs'],
                        'archived_receipts' => $auditTrailByRecord[$recId]['receipts'],
                        'cancelled_handovers' => $auditTrailByRecord[$recId]['handovers_cancelled'],
                        'reversed_handovers' => $auditTrailByRecord[$recId]['handovers_reversed'],
                        'archived_payments' => $auditTrailByRecord[$recId]['payments'],
                        'cancelled_deductions' => $auditTrailByRecord[$recId]['deductions_cancelled'],
                        'reversed_deductions' => $auditTrailByRecord[$recId]['deductions_reversed'],
                        'archived_approval_items' => $auditTrailByRecord[$recId]['approval_items'],
                        'company_balances' => $balancesSummary[$companyId] ?? null,
                    ],
                    userId: (int) $actor->id,
                    companyId: $companyId,
                );

                self::requireWrite($audit->exists && $audit->wasRecentlyCreated && $audit->getKey() !== null);

                if ($recordNumber !== '') {
                    PayrollRecord::markUncommittedDeletedRecordNumber($companyId);
                    $retiredNumbers[] = [$companyId, $recordNumber];
                }
            }

            // 16. Post-commit cache updates only (never polluted on rollback).
            DB::afterCommit(static function () use ($retiredNumbers): void {
                foreach ($retiredNumbers as [$companyId, $recordNumber]) {
                    PayrollRecord::rememberDeletedRecordNumber($companyId, $recordNumber);
                }

                try {
                    if (app()->bound(PerformanceDashboardCacheService::class) || class_exists(PerformanceDashboardCacheService::class)) {
                        if (auth()->check() && session()->isStarted()) {
                            app(PerformanceDashboardCacheService::class)->refresh();
                        }
                    }
                } catch (Throwable) {
                    // Best-effort dashboard revision bump; never fail committed deletion.
                }
            });

            return [
                'batch_id' => $batchId,
                'deleted_count' => count($ids),
                'deleted_record_ids' => $ids,
                'deleted_record_numbers' => array_values(array_map(
                    static fn (int $recId): string => (string) $preSnapshots['records'][$recId]['record_number'],
                    $ids,
                )),
                'company_balances' => $balancesSummary,
            ];
        });
    }

    /**
     * Pre-discover approval headers, companies, and counterpart record IDs before acquiring locks.
     *
     * @param  list<int>  $ids
     * @return array{approval_request_ids: list<int>, company_ids: list<int>, counterpart_ids: list<int>}
     */
    private static function preDiscoverLockTargets(array $ids): array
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

    /**
     * Capture independent in-memory snapshots before executing any reversals.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  Collection<int, PayrollPayment>  $payments
     * @param  Collection<int, FinancialApprovalRequestItem>  $approvalItems
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @param  Collection<int, CashHandover>  $handovers
     * @param  array<int, int>  $companyBalancesBeforeHalalas
     * @return array<string, mixed>
     */
    private static function capturePreReversalSnapshots(
        Collection $selectedRecords,
        Collection $payments,
        Collection $approvalItems,
        Collection $receipts,
        Collection $handovers,
        array $companyBalancesBeforeHalalas,
        string $reason,
        User $actor,
        string $deletedAt,
        string $batchId,
    ): array {
        $paymentsByRec = $payments->groupBy('payroll_record_id');
        $itemsByRec = $approvalItems->groupBy('payroll_record_id');
        $receiptsByRec = $receipts->groupBy('source_id');
        $handoversByRecord = [];
        $selectedLookup = array_fill_keys($selectedRecords->keys()->all(), true);
        foreach ($handovers as $handover) {
            foreach (self::handoverAffectedRecordIds($handover, $selectedLookup) as $id) {
                $handoversByRecord[$id][] = $handover->only([
                    'id', 'handover_number', 'status', 'total_confirmed_amount', 'treasury_transaction_id', 'metadata',
                ]);
            }
        }

        $recordSnapshots = [];
        foreach ($selectedRecords as $record) {
            $recId = (int) $record->id;
            $companyId = (int) $record->company_id;
            $recordNumber = (string) ($record->record_number ?? '');
            $employeeName = $record->employee?->user?->name;
            $payrollMonth = $record->payroll_month?->toDateString();
            $netAmount = round((float) $record->net_amount, 2);
            $paidBefore = round((float) $record->paid_amount, 2);
            $remainingBefore = round((float) $record->remaining_amount, 2);

            $proofs = [];
            foreach ($receiptsByRec->get($recId, collect()) as $r) {
                if (! empty($r->proof_path)) {
                    $proofs[] = [
                        'source' => 'financial_receipt',
                        'id' => (int) $r->id,
                        'number' => (string) $r->receipt_number,
                        'path' => (string) $r->proof_path,
                    ];
                }
            }
            foreach ($itemsByRec->get($recId, collect()) as $item) {
                if (! empty($item->proof_path)) {
                    $proofs[] = [
                        'source' => 'financial_approval_request_item',
                        'id' => (int) $item->id,
                        'request_id' => (int) $item->request_id,
                        'path' => (string) $item->proof_path,
                    ];
                }
            }
            foreach ($paymentsByRec->get($recId, collect()) as $p) {
                $pProof = is_array($p->metadata) ? ($p->metadata['proof_path'] ?? null) : null;
                if (! empty($pProof)) {
                    $proofs[] = [
                        'source' => 'payroll_payment',
                        'id' => (int) $p->id,
                        'number' => (string) $p->payment_number,
                        'path' => (string) $pProof,
                    ];
                }
            }

            $deletedSource = [
                'source_type' => $record->isCollection() ? FinancialReceipt::SOURCE_PAYROLL_COLLECTION : 'payroll',
                'record_id' => $recId,
                'record_number' => $recordNumber,
                'operation_type' => (string) $record->operation_type,
                'company_id' => $companyId,
                'employee_id' => (int) $record->employee_id,
                'employee_name' => $employeeName,
                'payroll_month' => $payrollMonth,
                'net_amount' => $netAmount,
                'paid_amount_before' => $paidBefore,
                'reason' => $reason,
                'deleted_by' => (int) $actor->id,
                'deleted_at' => $deletedAt,
                'batch_id' => $batchId,
            ];

            $recordSnapshots[$recId] = [
                'record_id' => $recId,
                'record_number' => $recordNumber,
                'company_id' => $companyId,
                'employee_id' => (int) $record->employee_id,
                'employee_name' => $employeeName,
                'operation_type' => (string) $record->operation_type,
                'payroll_month' => $payrollMonth,
                'net_amount' => $netAmount,
                'paid_amount_before' => $paidBefore,
                'remaining_amount_before' => $remainingBefore,
                'old_status' => $record->payment_status?->value,
                'deductions_before' => [
                    'salary_deduction_allocations' => $record->metadata['salary_deduction_allocations'] ?? [],
                    'linked_collection_deductions' => $record->metadata['linked_collection_deductions'] ?? [],
                ],
                'documents_before' => [
                    'receipts' => $receiptsByRec->get($recId, collect())->map(fn ($r) => $r->only(['id', 'receipt_number', 'status', 'amount', 'proof_path', 'metadata']))->values()->all(),
                    'payments' => $paymentsByRec->get($recId, collect())->map(fn ($p) => $p->only(['id', 'payment_number', 'amount', 'treasury_transaction_id', 'metadata']))->values()->all(),
                    'handovers' => $handoversByRecord[$recId] ?? [],
                ],
                'compensation_allocations_before' => is_array($record->metadata['compensation_allocations'] ?? null)
                    ? $record->metadata['compensation_allocations']
                    : [],
                'preserved_financial_proofs' => $proofs,
                'deleted_source' => $deletedSource,
            ];
        }

        return [
            'records' => $recordSnapshots,
            'company_balances_before_halalas' => $companyBalancesBeforeHalalas,
            'handover_count' => $handovers->count(),
        ];
    }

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
     * @return array<int, int>  Actual post-reversal company balances in halalas
     */
    private static function verifyPostReversalState(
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

    /**
     * Build deleted-side context to preserve on a surviving counterpart deduction entry.
     *
     * @param  array<int, true>  $selectedLookup
     * @param  array<string, mixed>  $preSnapshots
     * @return array<string, mixed>|null
     */
    private static function resolveDeletedCounterpartContext(
        int $colId,
        int $payId,
        array $selectedLookup,
        array $preSnapshots,
    ): ?array {
        $colDeleted = isset($selectedLookup[$colId]);
        $payDeleted = isset($selectedLookup[$payId]);

        if ($colDeleted && ! $payDeleted) {
            return $preSnapshots['records'][$colId]['deleted_source'] ?? null;
        }

        if ($payDeleted && ! $colDeleted) {
            return $preSnapshots['records'][$payId]['deleted_source'] ?? null;
        }

        return null;
    }

    /**
     * @param  array<int, true>  $selectedLookup
     * @return list<int>
     */
    private static function handoverAffectedRecordIds(CashHandover $handover, array $selectedLookup): array
    {
        $ids = [];
        foreach ($handover->items as $item) {
            if ($item->receipt?->source_type !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION) {
                continue;
            }
            $srcId = (int) $item->receipt->source_id;
            if ($srcId > 0 && isset($selectedLookup[$srcId])) {
                $ids[$srcId] = true;
            }
        }

        $result = array_map('intval', array_keys($ids));
        sort($result);

        return $result;
    }

    /**
     * @param  Collection<int, PayrollRecord>  $records
     */
    private static function refreshRecordsMap(Collection $records): void
    {
        if ($records->isEmpty()) {
            return;
        }
        $fresh = PayrollRecord::query()
            ->with(['company:id,trade_name', 'employee.user:id,name'])
            ->whereKey($records->keys()->all())->orderBy('id')->lockForUpdate()->get();
        if ($fresh->count() !== $records->count()) {
            self::throwPreviewChanged();
        }
        foreach ($fresh as $record) {
            $records->put((int) $record->id, $record);
        }
    }

    private static function assertActiveSuperAdmin(?User $user): User
    {
        $actor = $user ?? auth()->user();
        if (! $actor) {
            throw new AuthorizationException(__('financial.errors.unauthenticated'));
        }

        Gate::forUser($actor)->authorize('deletePermanently', PayrollRecord::class);

        return $actor;
    }

    /**
     * Deduplicate, sort, and enforce non-empty + batch-size cap before loading dependents.
     *
     * @param  array<int, int|string>  $recordIds
     * @return list<int>
     */
    private static function normalizeAndValidateIds(array $recordIds): array
    {
        foreach ($recordIds as $id) {
            if ((! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id)
                || (int) $id <= 0 || ltrim((string) $id, '0') !== (string) (int) $id) {
                self::throwPreviewChanged();
            }
        }
        $ids = array_values(array_unique(array_map('intval', $recordIds)));
        sort($ids);

        if ($ids === []) {
            throw ValidationException::withMessages([
                'record_ids' => __('finance.payroll_records.permanent_deletion.errors.no_records_selected'),
            ]);
        }

        $limit = self::maxBatchSize();
        if (count($ids) > $limit) {
            throw ValidationException::withMessages([
                'record_ids' => __('finance.payroll_records.permanent_deletion.errors.batch_limit_exceeded', [
                    'limit' => $limit,
                    'count' => count($ids),
                ]),
            ]);
        }

        return $ids;
    }

    /**
     * @param  list<int>  $expectedIds
     * @param  Collection<int, PayrollRecord>  $found
     */
    private static function assertAllRecordsFound(array $expectedIds, Collection $found): void
    {
        $missing = array_values(array_diff($expectedIds, $found->keys()->map(fn ($id): int => (int) $id)->all()));
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'record_ids' => __('finance.payroll_records.permanent_deletion.errors.records_not_found'),
            ]);
        }
    }

    // Eloquent may veto saving/creating by returning false without throwing.
    private static function requireWrite(bool $saved): void
    {
        if (! $saved) {
            throw ValidationException::withMessages([
                'payroll_record' => __('finance.payroll_records.permanent_deletion.errors.write_failed'),
            ]);
        }
    }

    private static function throwPreviewChanged(): never
    {
        throw ValidationException::withMessages([
            'preview_fingerprint' => __('finance.payroll_records.permanent_deletion.errors.preview_changed'),
        ]);
    }

    private static function isTransientLockConflict(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        if ($sqlState === '40001' || in_array($driverCode, [1205, 1213], true)) {
            return true;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'deadlock') || str_contains($message, 'lock wait timeout');
    }

    /**
     * @template TReturn
     *
     * @param  list<int>  $recordIds
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private static function runAuthorizedDeletion(array $recordIds, callable $callback): mixed
    {
        foreach ($recordIds as $id) {
            self::$authorizedDeletingRecordIds[$id] = true;
        }

        try {
            return $callback();
        } finally {
            foreach ($recordIds as $id) {
                unset(self::$authorizedDeletingRecordIds[$id]);
            }
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private static function runAuthorizedReceiptArchiving(int $receiptId, callable $callback): mixed
    {
        self::$authorizedArchivingReceiptIds[$receiptId] = true;

        try {
            return $callback();
        } finally {
            unset(self::$authorizedArchivingReceiptIds[$receiptId]);
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private static function runAuthorizedPaymentArchiving(int $paymentId, callable $callback): mixed
    {
        self::$authorizedArchivingPaymentIds[$paymentId] = true;

        try {
            return $callback();
        } finally {
            unset(self::$authorizedArchivingPaymentIds[$paymentId]);
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private static function runAuthorizedApprovalItemArchiving(int $itemId, callable $callback): mixed
    {
        self::$authorizedArchivingApprovalItemIds[$itemId] = true;

        try {
            return $callback();
        } finally {
            unset(self::$authorizedArchivingApprovalItemIds[$itemId]);
        }
    }
}
