<?php

namespace App\Services\Payroll;

use App\Models\Company;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Payroll\Deletion\DeletionAuditWriter;
use App\Services\Payroll\Deletion\DeletionGuards;
use App\Services\Payroll\Deletion\DeletionLockPlanner;
use App\Services\Payroll\Deletion\DeletionPostReversalVerifier;
use App\Services\Payroll\Deletion\DeletionRecordHelper;
use App\Services\Payroll\Deletion\DeletionReversalExecutor;
use App\Services\Payroll\Deletion\DeletionSnapshotBuilder;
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

        DeletionGuards::assertAllRecordsFound($ids, $records);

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
        $preDiscovery = DeletionLockPlanner::preDiscoverLockTargets($ids);

        return DB::transaction(function () use ($ids, $reason, $actor, $expectedFingerprint, $preDiscovery): array {
            // Re-verify live active Super Admin inside the transaction before any write.
            $actor = self::assertActiveSuperAdmin($actor);

            $locked = DeletionLockPlanner::lock($ids, $preDiscovery);
            $lockedAllRecords = $locked['all_records'];
            $lockedSelected = $locked['selected'];
            $lockedCounterparts = $locked['counterparts'];
            $lockedPayments = $locked['payments'];
            $lockedApprovalItems = $locked['approval_items'];
            $lockedSelectedReceipts = $locked['receipts'];
            $lockedHandovers = $locked['handovers'];
            $lockedDeps = $locked['deps'];
            $companyBalancesBeforeHalalas = $locked['balances_before'];
            $selectedLookup = array_fill_keys($ids, true);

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
                DeletionGuards::throwPreviewChanged();
            }

            // 9. Capture immutable pre-reversal snapshots in memory for audit & archival.
            $batchId = 'prdel:'.Str::uuid()->toString();
            $deletedAt = now()->toDateTimeString();
            $preSnapshots = DeletionSnapshotBuilder::capturePreReversalSnapshots(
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

            $reversal = DeletionReversalExecutor::reverse(
                ids: $ids,
                plan: $analysis['plan'],
                lockedAllRecords: $lockedAllRecords,
                lockedSelected: $lockedSelected,
                lockedCounterparts: $lockedCounterparts,
                lockedPayments: $lockedPayments,
                lockedHandovers: $lockedHandovers,
                lockedSelectedReceipts: $lockedSelectedReceipts,
                preSnapshots: $preSnapshots,
                reason: $reason,
                actor: $actor,
            );
            $auditTrailByRecord = $reversal['audit_trail'];
            $paymentsById = $reversal['payments_by_id'];
            $handoversById = $reversal['handovers_by_id'];
            $receiptsById = $reversal['receipts_by_id'];
            $plan = $analysis['plan'];

            // 11. Post-reversal verification BEFORE unlinking or deleting!
            DeletionRecordHelper::refreshRecordsMap($lockedSelected);
            DeletionRecordHelper::refreshRecordsMap($lockedCounterparts);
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

            $companyBalancesAfterHalalas = DeletionPostReversalVerifier::verifyPostReversalState(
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
                    DeletionGuards::requireWrite($freshPayment->saveOrFail());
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
                    DeletionGuards::requireWrite($freshItem->saveOrFail());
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
                    DeletionGuards::requireWrite($freshReceipt->saveOrFail());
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

            $auditResult = DeletionAuditWriter::write(
                ids: $ids,
                preSnapshots: $preSnapshots,
                deletedModels: $deletedModels,
                auditTrailByRecord: $auditTrailByRecord,
                companyBalancesBeforeHalalas: $companyBalancesBeforeHalalas,
                companyBalancesAfterHalalas: $companyBalancesAfterHalalas,
                batchId: $batchId,
                reason: $reason,
                actor: $actor,
            );
            $retiredNumbers = $auditResult['retired_numbers'];
            $balancesSummary = $auditResult['balances_summary'];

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
                DeletionGuards::throwPreviewChanged();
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
