<?php

namespace App\Services\Payroll;

use App\Models\Branch;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Operations\OperationsAuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Authoritative deletion service for managed payroll collection records that
 * have no active financial impact (clean drafts or rejected bank transfers only).
 *
 * Enforces canonical lock ordering, per-receipt branch authorization,
 * immutable receipt archiving (source_id = 0 + metadata.deleted_source),
 * audit logging, and reserved record-number tracking.
 */
final class PayrollCollectionDeletionService
{
    /** @var array<int, true> */
    private static array $authorizedDeletingRecordIds = [];

    /** @var array<int, true> */
    private static array $authorizedArchivingReceiptIds = [];

    public static function isAuthorizedDeletionInProgress(int $recordId): bool
    {
        return $recordId > 0 && isset(self::$authorizedDeletingRecordIds[$recordId]);
    }

    public static function isAuthorizedReceiptArchivingInProgress(int $receiptId): bool
    {
        return $receiptId > 0 && isset(self::$authorizedArchivingReceiptIds[$receiptId]);
    }

    /**
     * Read-only UI check matching server-side deletion rules without causing N+1
     * when PayrollRecordsTable eager-loads financialReceipts and withExists flags.
     */
    public static function canDeleteFromUi(PayrollRecord $record, ?User $user = null): bool
    {
        $hasActiveApproval = array_key_exists('has_active_approval_request', $record->getAttributes())
            ? (bool) $record->getAttribute('has_active_approval_request')
            : $record->hasActiveApprovalRequest();

        if ($hasActiveApproval) {
            return false;
        }

        if (! $record->isManaged()) {
            if ($record->isCollection()) {
                return ! self::recordHasAnyReceipts($record);
            }

            return true;
        }

        $hasPayments = array_key_exists('has_payroll_payments', $record->getAttributes())
            ? (bool) $record->getAttribute('has_payroll_payments')
            : $record->payments()->exists();

        if (! $record->isCollection()) {
            return ! $hasPayments
                && empty($record->metadata['linked_collection_deductions'])
                && empty($record->metadata['disbursement_requests'])
                && empty($record->metadata['pending_bank_transfers']);
        }

        if ($hasPayments
            || (float) $record->paid_amount > 0.0
            || ! empty($record->metadata['linked_payroll_deductions'])
            || ! empty($record->metadata['salary_deduction_allocations'])) {
            return false;
        }

        $receipts = self::loadReceiptsForUi($record);
        if ($receipts->isEmpty()) {
            return true;
        }

        $actor = $user ?? auth()->user();
        if (! $actor) {
            return false;
        }

        $auth = app(CompanyAuthorizationService::class);
        $companyId = (int) $record->company_id;

        foreach ($receipts as $receipt) {
            if (! self::isEligibleRejectedReceipt($receipt, $companyId)) {
                return false;
            }

            $branchId = self::validatedReceiptBranchId($receipt, $companyId, allowPreloadedBranch: true);
            if ($branchId === false) {
                return false;
            }

            if (! $auth->can($actor, 'delete_payroll_record', $companyId, branchId: $branchId, delegatedByPolicy: true, requireBranch: true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether the confirmation modal should display the rejected-transfer archival notice.
     */
    public static function hasRejectedTransfersToArchive(PayrollRecord $record): bool
    {
        if (! $record->isCollection() || ! $record->isManaged()) {
            return false;
        }

        $receipts = self::loadReceiptsForUi($record);
        if ($receipts->isEmpty()) {
            return false;
        }

        $companyId = (int) $record->company_id;

        foreach ($receipts as $receipt) {
            if (! self::isEligibleRejectedReceipt($receipt, $companyId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Delete a PayrollRecord safely. Managed collection records run through the
     * full locked verification, archiving, and audit pipeline.
     */
    public static function delete(PayrollRecord $record, ?User $actor = null): bool
    {
        $actor = $actor ?? auth()->user();
        if (! $actor) {
            throw new AuthorizationException(__('financial.errors.unauthenticated'));
        }

        if (! $record->isCollection()) {
            Gate::forUser($actor)->authorize('delete', $record);
            app(CompanyAuthorizationService::class)->authorize($actor, 'delete_payroll_record', $record, delegatedByPolicy: true);

            return (bool) $record->delete();
        }

        $companyId = (int) (PayrollRecord::query()->whereKey($record->getKey())->value('company_id') ?? $record->company_id);
        if ($companyId <= 0) {
            return false;
        }

        return DB::transaction(function () use ($record, $companyId, $actor): bool {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->firstOrFail();

            $locked = PayrollRecord::query()->whereKey($record->getKey())->lockForUpdate()->first();
            if (! $locked) {
                return false;
            }

            if ((int) $locked->company_id !== $companyId) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('financial.errors.cannot_delete_with_financial_records'),
                ]);
            }

            return self::deleteLockedCollection($locked, $actor);
        });
    }

    /**
     * Execute locked deletion for a PayrollRecord when the caller already holds
     * a DB::transaction and the canonical locks (companies -> payroll_records).
     */
    public static function deleteLockedCollection(PayrollRecord $locked, ?User $actor = null): bool
    {
        $actor = $actor ?? auth()->user();
        if (! $actor) {
            throw new AuthorizationException(__('financial.errors.unauthenticated'));
        }

        Gate::forUser($actor)->authorize('delete', $locked);
        app(CompanyAuthorizationService::class)->authorize($actor, 'delete_payroll_record', $locked, delegatedByPolicy: true);

        if (! $locked->isCollection() || ! $locked->isManaged()) {
            return (bool) $locked->delete();
        }

        $companyId = (int) $locked->company_id;
        $recordId = (int) $locked->id;

        $receipts = FinancialReceipt::query()
            ->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
            ->where('source_id', $recordId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        self::assertLockedCollectionDeletable($locked, $receipts, $actor);

        $recordNumber = (string) ($locked->record_number ?? '');
        $employeeName = $locked->employee?->user?->name;
        $payrollMonth = $locked->payroll_month?->toDateString();
        $netAmount = round((float) $locked->net_amount, 2);
        $oldStatus = $locked->payment_status?->value;
        $deletedAt = now()->toDateTimeString();

        // Step 1: Delete PayrollRecord while receipts still carry source_id = $recordId,
        // ensuring PayrollRecordObserver::deleting() genuinely verifies the authorized context.
        $deleted = self::runAuthorizedDeletion($recordId, static fn (): bool => (bool) $locked->delete());
        if (! $deleted) {
            return false;
        }

        // Step 2: Archive rejected receipts in place (source_id = 0 + metadata.deleted_source)
        // inside the same atomic DB::transaction.
        $archivedReceipts = [];
        foreach ($receipts as $receipt) {
            $meta = is_array($receipt->metadata) ? $receipt->metadata : [];
            $meta['deleted_source'] = [
                'source_type' => FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
                'record_id' => $recordId,
                'record_number' => $recordNumber,
                'company_id' => $companyId,
                'employee_id' => (int) $locked->employee_id,
                'employee_name' => $employeeName,
                'payroll_month' => $payrollMonth,
                'net_amount' => $netAmount,
                'deleted_at' => $deletedAt,
                'deleted_by' => (int) $actor->id,
            ];

            self::runAuthorizedReceiptArchiving((int) $receipt->id, static function () use ($receipt, $meta): void {
                $receipt->source_id = 0;
                $receipt->metadata = $meta;
                $receipt->saveOrFail();
            });

            $archivedReceipts[] = [
                'receipt_id' => (int) $receipt->id,
                'receipt_number' => (string) $receipt->receipt_number,
                'amount' => round((float) $receipt->amount, 2),
                'branch_id' => $receipt->branch_id !== null ? (int) $receipt->branch_id : null,
                'cancellation_reason' => $meta['cancellation_reason'] ?? null,
                'cancelled_by' => isset($meta['cancelled_by']) ? (int) $meta['cancelled_by'] : null,
                'cancelled_at' => $meta['cancelled_at'] ?? null,
            ];
        }

        // Step 3: Record immutable audit log inside the same transaction.
        OperationsAuditService::recordFor(
            model: $locked,
            actionType: 'payroll_collection_record_deleted',
            oldStatus: $oldStatus,
            newStatus: 'deleted',
            payload: [
                'company_id' => $companyId,
                'record_id' => $recordId,
                'record_number' => $recordNumber,
                'employee_id' => (int) $locked->employee_id,
                'employee_name' => $employeeName,
                'operation_type' => (string) $locked->operation_type,
                'payroll_month' => $payrollMonth,
                'net_amount' => $netAmount,
                'archived_rejected_receipts' => $archivedReceipts,
            ],
            userId: (int) $actor->id,
            companyId: $companyId,
        );

        // Step 4: Bypass stale static cache during uncommitted/nested transactions,
        // and promote the retired record number into the static cache only after commit.
        if ($recordNumber !== '') {
            PayrollRecord::markUncommittedDeletedRecordNumber($companyId);

            DB::afterCommit(static function () use ($companyId, $recordNumber): void {
                PayrollRecord::rememberDeletedRecordNumber($companyId, $recordNumber);
            });
        }

        return true;
    }

    /**
     * @param  Collection<int, FinancialReceipt>  $receipts
     */
    private static function assertLockedCollectionDeletable(PayrollRecord $locked, Collection $receipts, User $actor): void
    {
        if ($locked->hasActiveApprovalRequest()
            || $locked->payments()->exists()
            || (float) $locked->paid_amount > 0.0
            || ! empty($locked->metadata['linked_payroll_deductions'])
            || ! empty($locked->metadata['salary_deduction_allocations'])) {
            throw ValidationException::withMessages([
                'payroll_record' => __('financial.errors.cannot_delete_with_financial_records'),
            ]);
        }

        $companyId = (int) $locked->company_id;
        $auth = app(CompanyAuthorizationService::class);

        foreach ($receipts as $receipt) {
            if (! self::isEligibleRejectedReceipt($receipt, $companyId)) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('financial.errors.cannot_delete_with_financial_records'),
                ]);
            }

            $branchId = self::validatedReceiptBranchId($receipt, $companyId, allowPreloadedBranch: false);
            if ($branchId === false) {
                throw ValidationException::withMessages([
                    'branch_id' => __('financial.errors.payroll_invalid_branch_snapshot'),
                ]);
            }

            $auth->authorize($actor, 'delete_payroll_record', $companyId, branchId: $branchId, delegatedByPolicy: true, requireBranch: true);
        }
    }

    private static function isEligibleRejectedReceipt(FinancialReceipt $receipt, int $companyId): bool
    {
        if ((int) $receipt->company_id !== $companyId) {
            return false;
        }

        if (! $receipt->isRejectedPayrollBankTransfer()) {
            return false;
        }

        $meta = is_array($receipt->metadata) ? $receipt->metadata : [];
        if (! empty($meta['treasury_transaction_id']) || ! empty($meta['reversal_treasury_transaction_id'])) {
            return false;
        }

        return ! self::receiptHasHandoverItems($receipt);
    }

    private static function receiptHasHandoverItems(FinancialReceipt $receipt): bool
    {
        if (array_key_exists('has_handover_items', $receipt->getAttributes())) {
            return (bool) $receipt->getAttribute('has_handover_items');
        }

        return $receipt->handoverItems()->exists();
    }

    /**
     * Validate the stored branch on a receipt against the company.
     * Returns null for valid branchless receipts, int branch ID for valid branched receipts,
     * or false if the branch ID is corrupt or belongs to another company.
     */
    private static function validatedReceiptBranchId(FinancialReceipt $receipt, int $companyId, bool $allowPreloadedBranch): int|false|null
    {
        $rawBranch = $receipt->getAttribute('branch_id');
        if ($rawBranch === null) {
            return null;
        }

        if (! is_numeric($rawBranch) || (int) $rawBranch <= 0) {
            return false;
        }

        $branchId = (int) $rawBranch;

        if ($allowPreloadedBranch && $receipt->relationLoaded('branch')) {
            $branch = $receipt->getRelation('branch');

            return ($branch instanceof Branch && (int) $branch->company_id === $companyId) ? $branchId : false;
        }

        return Branch::query()->whereKey($branchId)->where('company_id', $companyId)->exists()
            ? $branchId
            : false;
    }

    private static function recordHasAnyReceipts(PayrollRecord $record): bool
    {
        if ($record->relationLoaded('financialReceipts')) {
            return $record->financialReceipts->isNotEmpty();
        }

        return $record->financialReceipts()->exists();
    }

    /**
     * @return Collection<int, FinancialReceipt>
     */
    private static function loadReceiptsForUi(PayrollRecord $record): Collection
    {
        if ($record->relationLoaded('financialReceipts')) {
            return $record->financialReceipts;
        }

        return $record->financialReceipts()
            ->select(['id', 'company_id', 'branch_id', 'source_type', 'source_id', 'payment_method', 'status', 'metadata'])
            ->with('branch:id,company_id')
            ->withExists('handoverItems as has_handover_items')
            ->get();
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private static function runAuthorizedDeletion(int $recordId, callable $callback): mixed
    {
        self::$authorizedDeletingRecordIds[$recordId] = true;

        try {
            return $callback();
        } finally {
            unset(self::$authorizedDeletingRecordIds[$recordId]);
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
}
