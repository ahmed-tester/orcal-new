<?php

namespace App\Services\Payroll;

use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Operations\OperationsAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PayrollDeductionSettlementService
{
    /**
     * Reserve a salary deduction allocation between a collection record and a payroll record.
     *
     * @return array<string, mixed>
     */
    public static function reserve(
        PayrollRecord $collection,
        PayrollRecord $payroll,
        float $amount,
        string $requestKey,
        ?User $actor = null,
    ): array {
        $actor = PayrollDisbursementService::authorize($payroll, 'disburse_payroll_salary', $actor);

        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.invalid_amount'),
            ]);
        }

        if (! $collection->isCollection() || ! $payroll->isPayroll()) {
            throw ValidationException::withMessages([
                'operation_type' => __('financial.errors.invalid_settlement_types'),
            ]);
        }

        if ((int) $collection->company_id !== (int) $payroll->company_id
            || (int) $collection->employee_id !== (int) $payroll->employee_id) {
            throw ValidationException::withMessages([
                'employee_id' => __('financial.errors.settlement_scope_mismatch'),
            ]);
        }

        $fingerprint = hash('sha256', json_encode([
            'collection_id' => $collection->id,
            'payroll_id' => $payroll->id,
            'amount' => $amount,
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($collection, $payroll, $amount, $requestKey, $fingerprint, $actor): array {
            DB::table('companies')->where('id', $collection->company_id)->lockForUpdate()->first();

            $ids = [$collection->id, $payroll->id];
            sort($ids);
            $lockedMap = PayrollRecord::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            /** @var PayrollRecord $lockedCollection */
            $lockedCollection = $lockedMap->get($collection->id);
            /** @var PayrollRecord $lockedPayroll */
            $lockedPayroll = $lockedMap->get($payroll->id);

            $lockedCollection = PayrollRecordFinancialService::ensureManaged($lockedCollection, $actor);
            $lockedPayroll = PayrollRecordFinancialService::ensureManaged($lockedPayroll, $actor);

            $colMeta = $lockedCollection->metadata ?? [];
            $allocations = $colMeta['salary_deduction_allocations'] ?? [];

            if (isset($allocations[$requestKey])) {
                if (($allocations[$requestKey]['fingerprint'] ?? null) !== $fingerprint) {
                    throw ValidationException::withMessages([
                        'request_key' => __('financial.errors.request_key_reused'),
                    ]);
                }

                return $allocations[$requestKey];
            }

            $colSummary = PayrollRecordFinancialService::collectionSummary($lockedCollection);
            if ($amount > $colSummary['available_to_settle'] + 0.009) {
                throw ValidationException::withMessages([
                    'amount' => __('financial.errors.exceeds_available_collection'),
                ]);
            }

            $paySummary = PayrollRecordFinancialService::payrollSummary($lockedPayroll);
            if ($amount > $paySummary['available_for_disbursement'] + 0.009) {
                throw ValidationException::withMessages([
                    'amount' => __('financial.errors.exceeds_available_payroll'),
                ]);
            }

            $allocation = [
                'id' => 'ded:'.Str::uuid()->toString(),
                'request_key' => $requestKey,
                'fingerprint' => $fingerprint,
                'collection_record_id' => $lockedCollection->id,
                'payroll_record_id' => $lockedPayroll->id,
                'amount' => $amount,
                'status' => 'reserved',
                'created_by' => $actor?->id ?? auth()->id(),
                'created_at' => now()->toDateTimeString(),
            ];

            $allocations[$requestKey] = $allocation;
            $colMeta['salary_deduction_allocations'] = $allocations;
            $lockedCollection->metadata = $colMeta;
            $lockedCollection->saveQuietly();

            $payMeta = $lockedPayroll->metadata ?? [];
            $linked = $payMeta['linked_collection_deductions'] ?? [];
            $linked[$requestKey] = [
                'id' => $allocation['id'],
                'request_key' => $requestKey,
                'collection_record_id' => $lockedCollection->id,
                'amount' => $amount,
                'status' => 'reserved',
            ];
            $payMeta['linked_collection_deductions'] = $linked;
            $lockedPayroll->metadata = $payMeta;
            $lockedPayroll->saveQuietly();

            OperationsAuditService::recordFor(
                model: $lockedCollection,
                actionType: 'collection_deduction_reserved',
                payload: $allocation,
                userId: $actor?->id ?? auth()->id(),
                companyId: (int) $lockedCollection->company_id,
            );

            return $allocation;
        });
    }

    /**
     * Confirm one or more reserved salary deduction allocations atomically.
     * When $allowZeroCashOnly is true, the combined allocations must settle
     * the remaining payroll balance completely (or accompany existing payments).
     *
     * @param  array<int, string>  $requestKeys
     * @return array<int, array<string, mixed>>
     */
    public static function confirmBatch(
        PayrollRecord $payroll,
        array $requestKeys,
        ?User $actor = null,
        bool $allowZeroCashOnly = false,
    ): array {
        $requestKeys = array_values(array_unique(array_filter(array_map('strval', $requestKeys))));
        if ($requestKeys === []) {
            return [];
        }

        $actor = PayrollDisbursementService::authorize($payroll, 'disburse_payroll_salary', $actor);

        return DB::transaction(function () use ($payroll, $requestKeys, $actor, $allowZeroCashOnly): array {
            DB::table('companies')->where('id', $payroll->company_id)->lockForUpdate()->first();

            $preliminaryPayroll = PayrollRecord::whereKey($payroll->id)->lockForUpdate()->firstOrFail();
            if ($allowZeroCashOnly && $preliminaryPayroll->hasActiveApprovalRequest()) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('financial.errors.cannot_modify_with_financial_records'),
                ]);
            }
            $linkedPreliminary = $preliminaryPayroll->metadata['linked_collection_deductions'] ?? [];

            $collectionIds = [];
            foreach ($requestKeys as $key) {
                if (! isset($linkedPreliminary[$key]['collection_record_id'])) {
                    throw ValidationException::withMessages([
                        'request_key' => __('financial.errors.deduction_allocation_not_found'),
                    ]);
                }
                $collectionIds[] = (int) $linkedPreliminary[$key]['collection_record_id'];
            }

            $allIds = array_values(array_unique(array_merge([$payroll->id], $collectionIds)));
            sort($allIds);
            $lockedMap = PayrollRecord::whereIn('id', $allIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            /** @var PayrollRecord $lockedPayroll */
            $lockedPayroll = $lockedMap->get($payroll->id);
            $payMeta = $lockedPayroll->metadata ?? [];
            $linked = $payMeta['linked_collection_deductions'] ?? [];

            $pendingToConfirm = [];
            $alreadyConfirmed = [];
            $batchTotal = 0.0;

            foreach ($requestKeys as $key) {
                $colId = (int) ($linked[$key]['collection_record_id'] ?? 0);
                /** @var PayrollRecord|null $lockedCollection */
                $lockedCollection = $lockedMap->get($colId);

                if (! $lockedCollection) {
                    throw ValidationException::withMessages([
                        'request_key' => __('financial.errors.deduction_allocation_not_found'),
                    ]);
                }

                $allocations = $lockedCollection->metadata['salary_deduction_allocations'] ?? [];
                if (! isset($allocations[$key])) {
                    throw ValidationException::withMessages([
                        'request_key' => __('financial.errors.deduction_allocation_not_found'),
                    ]);
                }

                if ($allocations[$key]['status'] === 'confirmed') {
                    PayrollDisbursementService::authorize($lockedCollection, 'disburse_payroll_salary', $actor);
                    self::assertTwoWayLinkMatches(
                        lockedCollection: $lockedCollection,
                        lockedPayroll: $lockedPayroll,
                        requestKey: $key,
                        allocation: $allocations[$key],
                        linkedEntry: $linked[$key] ?? null,
                        expectedStatus: 'confirmed',
                    );
                    $alreadyConfirmed[] = $allocations[$key];

                    continue;
                }

                PayrollDisbursementService::authorize($lockedCollection, 'disburse_payroll_salary', $actor);
                self::assertTwoWayLinkMatches(
                    lockedCollection: $lockedCollection,
                    lockedPayroll: $lockedPayroll,
                    requestKey: $key,
                    allocation: $allocations[$key],
                    linkedEntry: $linked[$key] ?? null,
                    expectedStatus: 'reserved',
                );

                $batchTotal += (float) $allocations[$key]['amount'];
                $pendingToConfirm[] = [$key, $lockedCollection];
            }

            if ($pendingToConfirm === []) {
                return $alreadyConfirmed;
            }

            $paySummary = PayrollRecordFinancialService::payrollSummary($lockedPayroll);
            $remainingAfterBatch = round(max(0.0, $paySummary['remaining'] - $batchTotal), 2);
            $hasExistingPayment = $lockedPayroll->payments()->get()
                ->contains(fn (PayrollPayment $p) => empty($p->metadata['reversed_at']));

            if ($allowZeroCashOnly && $remainingAfterBatch > 0 && ! $hasExistingPayment) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.deduction_requires_payroll_settlement'),
                ]);
            }

            $confirmedResults = $alreadyConfirmed;
            $now = now()->toDateTimeString();
            $actorId = $actor?->id ?? auth()->id();

            foreach ($pendingToConfirm as [$key, $lockedCollection]) {
                $colMeta = $lockedCollection->metadata ?? [];
                $allocations = $colMeta['salary_deduction_allocations'] ?? [];
                $allocations[$key]['status'] = 'confirmed';
                $allocations[$key]['confirmed_by'] = $actorId;
                $allocations[$key]['confirmed_at'] = $now;
                $colMeta['salary_deduction_allocations'] = $allocations;
                $lockedCollection->metadata = $colMeta;
                $lockedCollection->saveQuietly();

                if (isset($linked[$key])) {
                    $linked[$key]['status'] = 'confirmed';
                    $linked[$key]['confirmed_at'] = $now;
                }

                PayrollRecordFinancialService::syncCollection($lockedCollection);

                OperationsAuditService::recordFor(
                    model: $lockedCollection,
                    actionType: 'collection_deduction_confirmed',
                    payload: $allocations[$key],
                    userId: $actorId,
                    companyId: (int) $lockedCollection->company_id,
                );

                OperationsAuditService::recordFor(
                    model: $lockedPayroll,
                    actionType: 'payroll_collection_deduction_applied',
                    payload: $allocations[$key],
                    userId: $actorId,
                    companyId: (int) $lockedPayroll->company_id,
                );

                $confirmedResults[] = $allocations[$key];
            }

            $payMeta['linked_collection_deductions'] = $linked;
            $lockedPayroll->metadata = $payMeta;
            $lockedPayroll->saveQuietly();

            PayrollRecordFinancialService::syncPayroll($lockedPayroll);

            return $confirmedResults;
        });
    }

    /**
     * Confirm a single reserved salary deduction allocation.
     *
     * @return array<string, mixed>
     */
    public static function confirm(
        PayrollRecord $collection,
        PayrollRecord $payroll,
        string $requestKey,
        ?User $actor = null,
        bool $allowZeroCashOnly = false,
    ): array {
        $results = static::confirmBatch($payroll, [$requestKey], $actor, $allowZeroCashOnly);

        return $results[0] ?? [];
    }

    /**
     * Cancel a reserved (not yet confirmed) salary deduction allocation in a coordinated transaction.
     *
     * @param  array<string, mixed>|null  $deletedRecordContext  Optional snapshot of deleted side preserved on surviving record.
     * @return array<string, mixed>
     */
    public static function cancelReserved(
        PayrollRecord $collection,
        PayrollRecord $payroll,
        string $requestKey,
        string $reason,
        ?User $actor = null,
        ?array $deletedRecordContext = null,
    ): array {
        $actor = PayrollDisbursementService::authorize($payroll, 'reverse_financial_transaction', $actor);

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('financial.errors.reversal_reason_required'),
            ]);
        }

        return DB::transaction(function () use ($collection, $payroll, $requestKey, $reason, $actor, $deletedRecordContext): array {
            DB::table('companies')->where('id', $collection->company_id)->lockForUpdate()->first();

            $ids = [(int) $collection->id, (int) $payroll->id];
            sort($ids);
            $lockedMap = PayrollRecord::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            /** @var PayrollRecord|null $lockedCollection */
            $lockedCollection = $lockedMap->get((int) $collection->id);
            /** @var PayrollRecord|null $lockedPayroll */
            $lockedPayroll = $lockedMap->get((int) $payroll->id);

            if (! $lockedCollection || ! $lockedPayroll) {
                throw ValidationException::withMessages([
                    'request_key' => __('financial.errors.deduction_allocation_not_found'),
                ]);
            }

            $colMeta = $lockedCollection->metadata ?? [];
            $allocations = is_array($colMeta['salary_deduction_allocations'] ?? null)
                ? $colMeta['salary_deduction_allocations']
                : [];

            $payMeta = $lockedPayroll->metadata ?? [];
            $linked = is_array($payMeta['linked_collection_deductions'] ?? null)
                ? $payMeta['linked_collection_deductions']
                : [];

            $allocation = $allocations[$requestKey] ?? null;
            $linkedEntry = $linked[$requestKey] ?? null;

            self::assertTwoWayLinkMatches(
                lockedCollection: $lockedCollection,
                lockedPayroll: $lockedPayroll,
                requestKey: $requestKey,
                allocation: $allocation,
                linkedEntry: $linkedEntry,
                expectedStatus: 'reserved',
            );

            $now = now()->toDateTimeString();
            $actorId = $actor?->id ?? auth()->id();

            $allocations[$requestKey]['status'] = 'cancelled';
            $allocations[$requestKey]['cancelled_by'] = $actorId;
            $allocations[$requestKey]['cancelled_at'] = $now;
            $allocations[$requestKey]['cancellation_reason'] = $reason;
            if ($deletedRecordContext !== null && ($deletedRecordContext['operation_type'] ?? null) === 'payroll') {
                $allocations[$requestKey]['deleted_counterpart'] = $deletedRecordContext;
            }
            $colMeta['salary_deduction_allocations'] = $allocations;
            $lockedCollection->metadata = $colMeta;
            $lockedCollection->saveQuietly();

            $linked[$requestKey]['status'] = 'cancelled';
            $linked[$requestKey]['cancelled_by'] = $actorId;
            $linked[$requestKey]['cancelled_at'] = $now;
            $linked[$requestKey]['cancellation_reason'] = $reason;
            if ($deletedRecordContext !== null && ($deletedRecordContext['operation_type'] ?? null) === 'collection') {
                $linked[$requestKey]['deleted_counterpart'] = $deletedRecordContext;
            }
            $payMeta['linked_collection_deductions'] = $linked;
            $lockedPayroll->metadata = $payMeta;
            $lockedPayroll->saveQuietly();

            PayrollRecordFinancialService::syncCollection($lockedCollection);
            PayrollRecordFinancialService::syncPayroll($lockedPayroll);

            OperationsAuditService::recordFor(
                model: $lockedCollection,
                actionType: 'collection_deduction_cancelled',
                payload: $allocations[$requestKey],
                userId: $actorId,
                companyId: (int) $lockedCollection->company_id,
            );

            OperationsAuditService::recordFor(
                model: $lockedPayroll,
                actionType: 'payroll_collection_deduction_cancelled',
                payload: $allocations[$requestKey],
                userId: $actorId,
                companyId: (int) $lockedPayroll->company_id,
            );

            return $allocations[$requestKey];
        });
    }

    /**
     * Reverse a confirmed salary deduction allocation in a coordinated transaction.
     *
     * @param  array<string, mixed>|null  $deletedRecordContext  Optional snapshot of deleted side preserved on surviving record.
     * @return array<string, mixed>
     */
    public static function reverse(
        PayrollRecord $collection,
        PayrollRecord $payroll,
        string $requestKey,
        string $reason,
        ?User $actor = null,
        ?array $deletedRecordContext = null,
    ): array {
        $actor = PayrollDisbursementService::authorize($payroll, 'reverse_financial_transaction', $actor);

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('financial.errors.reversal_reason_required'),
            ]);
        }

        return DB::transaction(function () use ($collection, $payroll, $requestKey, $reason, $actor, $deletedRecordContext): array {
            DB::table('companies')->where('id', $collection->company_id)->lockForUpdate()->first();

            $ids = [(int) $collection->id, (int) $payroll->id];
            sort($ids);
            $lockedMap = PayrollRecord::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            /** @var PayrollRecord|null $lockedCollection */
            $lockedCollection = $lockedMap->get((int) $collection->id);
            /** @var PayrollRecord|null $lockedPayroll */
            $lockedPayroll = $lockedMap->get((int) $payroll->id);

            if (! $lockedCollection || ! $lockedPayroll) {
                throw ValidationException::withMessages([
                    'request_key' => __('financial.errors.deduction_allocation_not_found'),
                ]);
            }

            $colMeta = $lockedCollection->metadata ?? [];
            $allocations = is_array($colMeta['salary_deduction_allocations'] ?? null)
                ? $colMeta['salary_deduction_allocations']
                : [];

            $payMeta = $lockedPayroll->metadata ?? [];
            $linked = is_array($payMeta['linked_collection_deductions'] ?? null)
                ? $payMeta['linked_collection_deductions']
                : [];

            $allocation = $allocations[$requestKey] ?? null;
            $linkedEntry = $linked[$requestKey] ?? null;

            self::assertTwoWayLinkMatches(
                lockedCollection: $lockedCollection,
                lockedPayroll: $lockedPayroll,
                requestKey: $requestKey,
                allocation: $allocation,
                linkedEntry: $linkedEntry,
                expectedStatus: 'confirmed',
            );

            $now = now()->toDateTimeString();
            $actorId = $actor?->id ?? auth()->id();

            $allocations[$requestKey]['status'] = 'reversed';
            $allocations[$requestKey]['reversed_by'] = $actorId;
            $allocations[$requestKey]['reversed_at'] = $now;
            $allocations[$requestKey]['reversal_reason'] = $reason;
            if ($deletedRecordContext !== null && ($deletedRecordContext['operation_type'] ?? null) === 'payroll') {
                $allocations[$requestKey]['deleted_counterpart'] = $deletedRecordContext;
            }
            $colMeta['salary_deduction_allocations'] = $allocations;
            $lockedCollection->metadata = $colMeta;
            $lockedCollection->saveQuietly();

            $linked[$requestKey]['status'] = 'reversed';
            $linked[$requestKey]['reversed_by'] = $actorId;
            $linked[$requestKey]['reversed_at'] = $now;
            $linked[$requestKey]['reversal_reason'] = $reason;
            if ($deletedRecordContext !== null && ($deletedRecordContext['operation_type'] ?? null) === 'collection') {
                $linked[$requestKey]['deleted_counterpart'] = $deletedRecordContext;
            }
            $payMeta['linked_collection_deductions'] = $linked;
            $lockedPayroll->metadata = $payMeta;
            $lockedPayroll->saveQuietly();

            PayrollRecordFinancialService::syncCollection($lockedCollection);
            PayrollRecordFinancialService::syncPayroll($lockedPayroll);

            OperationsAuditService::recordFor(
                model: $lockedCollection,
                actionType: 'collection_deduction_reversed',
                payload: $allocations[$requestKey],
                userId: $actorId,
                companyId: (int) $lockedCollection->company_id,
            );

            OperationsAuditService::recordFor(
                model: $lockedPayroll,
                actionType: 'payroll_collection_deduction_reversed',
                payload: $allocations[$requestKey],
                userId: $actorId,
                companyId: (int) $lockedPayroll->company_id,
            );

            return $allocations[$requestKey];
        });
    }

    /**
     * Strictly validate two-way deduction metadata consistency between collection and payroll.
     */
    private static function assertTwoWayLinkMatches(
        PayrollRecord $lockedCollection,
        PayrollRecord $lockedPayroll,
        string $requestKey,
        mixed $allocation,
        mixed $linkedEntry,
        string $expectedStatus,
    ): void {
        if (! $lockedCollection->isCollection() || ! $lockedPayroll->isPayroll()) {
            throw ValidationException::withMessages([
                'operation_type' => __('financial.errors.invalid_settlement_types'),
            ]);
        }

        if ((int) $lockedCollection->company_id !== (int) $lockedPayroll->company_id
            || (int) $lockedCollection->employee_id !== (int) $lockedPayroll->employee_id) {
            throw ValidationException::withMessages([
                'employee_id' => __('financial.errors.settlement_scope_mismatch'),
            ]);
        }

        if (! is_array($allocation) || ! is_array($linkedEntry)) {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.deduction_allocation_not_found'),
            ]);
        }

        $allocStatus = (string) ($allocation['status'] ?? '');
        $linkedStatus = (string) ($linkedEntry['status'] ?? '');

        if ($allocStatus !== $expectedStatus || $linkedStatus !== $expectedStatus) {
            $errorKey = $expectedStatus === 'reserved'
                ? 'financial.errors.deduction_allocation_not_reserved'
                : 'financial.errors.deduction_allocation_not_confirmed';

            throw ValidationException::withMessages([
                'status' => __($errorKey),
            ]);
        }

        $allocId = (string) ($allocation['id'] ?? '');
        $linkedId = (string) ($linkedEntry['id'] ?? '');
        $allocHalalas = (int) round((float) ($allocation['amount'] ?? 0) * 100);
        $linkedHalalas = (int) round((float) ($linkedEntry['amount'] ?? 0) * 100);

        if ($allocId === ''
            || $allocId !== $linkedId
            || (string) ($allocation['request_key'] ?? $requestKey) !== $requestKey
            || (string) ($linkedEntry['request_key'] ?? $requestKey) !== $requestKey
            || (int) ($allocation['collection_record_id'] ?? 0) !== (int) $lockedCollection->id
            || (int) ($allocation['payroll_record_id'] ?? 0) !== (int) $lockedPayroll->id
            || (int) ($linkedEntry['collection_record_id'] ?? 0) !== (int) $lockedCollection->id
            || $allocHalalas <= 0
            || $allocHalalas !== $linkedHalalas) {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.deduction_allocation_not_found'),
            ]);
        }
    }
}
