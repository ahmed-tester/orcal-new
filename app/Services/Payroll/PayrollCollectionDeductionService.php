<?php

namespace App\Services\Payroll;

use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Payroll\Sheet\PayrollCollectionChoice;
use App\Services\Payroll\Sheet\PayrollCollectionPreview;
use App\Services\Payroll\Sheet\PayrollSheetRowStateService;
use App\Services\Payroll\Sheet\PayrollSheetScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PayrollCollectionDeductionService
{
    /**
     * Coordinate a salary deduction reservation and optional immediate zero-cash confirmation
     * within a single transaction, enforcing dual-record live authorization, active approval checks,
     * integer halalas precision, and strict replay verification.
     *
     * @param  array{company: int, month: string, record: int, cents: int, note: ?string}|null  $expectedContext
     * @return array{
     *     status: 'deduction_reserved'|'deduction_settled'|'already_executed',
     *     allocation_status: string,
     *     allocation: array<string, mixed>,
     *     collection_id: int,
     *     payroll_id: int,
     *     amount_halalas: int,
     * }
     */
    public static function execute(
        PayrollRecord $collection,
        PayrollRecord $payroll,
        mixed $amount,
        string $requestKey,
        ?User $actor = null,
        ?array $expectedContext = null,
        ?int $expectedPayrollAvailableHalalas = null,
        ?callable $beforeConfirmHook = null,
    ): array {
        $actor = self::resolveAndAuthorize($collection, $payroll, $actor);

        $requestKey = trim($requestKey);
        if ($requestKey === '') {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.request_key_required'),
            ]);
        }

        $amountHalalas = is_int($amount)
            ? ($amount > 0 ? $amount : throw ValidationException::withMessages(['amount' => __('financial.errors.invalid_amount')]))
            : PayrollCollectionChoice::parseAmountToHalalas($amount);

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

        return DB::transaction(function () use (
            $collection,
            $payroll,
            $amountHalalas,
            $requestKey,
            $actor,
            $expectedContext,
            $expectedPayrollAvailableHalalas,
            $beforeConfirmHook,
        ): array {
            DB::table('companies')->where('id', $collection->company_id)->lockForUpdate()->firstOrFail();

            $ids = [(int) $collection->id, (int) $payroll->id];
            sort($ids);
            $lockedMap = PayrollRecord::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            /** @var PayrollRecord|null $lockedCollection */
            $lockedCollection = $lockedMap->get((int) $collection->id);
            /** @var PayrollRecord|null $lockedPayroll */
            $lockedPayroll = $lockedMap->get((int) $payroll->id);

            if (! $lockedCollection || ! $lockedPayroll) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('financial.errors.payroll_record_not_found'),
                ]);
            }

            if (! $lockedCollection->isCollection() || ! $lockedPayroll->isPayroll()
                || (int) $lockedCollection->company_id !== (int) $lockedPayroll->company_id
                || (int) $lockedCollection->employee_id !== (int) $lockedPayroll->employee_id) {
                throw ValidationException::withMessages([
                    'employee_id' => __('financial.errors.settlement_scope_mismatch'),
                ]);
            }

            self::resolveAndAuthorize($lockedCollection, $lockedPayroll, $actor);

            // Check verified replay BEFORE balance/approval/context freshness checks.
            $replay = self::inspectLockedReplay($lockedCollection, $lockedPayroll, $requestKey, $amountHalalas, $actor);
            if ($replay !== null) {
                return [
                    'status' => 'already_executed',
                    'allocation_status' => (string) ($replay['status'] ?? 'reserved'),
                    'allocation' => $replay,
                    'collection_id' => (int) $lockedCollection->id,
                    'payroll_id' => (int) $lockedPayroll->id,
                    'amount_halalas' => $amountHalalas,
                ];
            }

            if ($lockedPayroll->hasActiveApprovalRequest() || $lockedCollection->hasActiveApprovalRequest()) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('financial.errors.cannot_modify_with_financial_records'),
                ]);
            }

            if ($expectedContext !== null) {
                if ((int) $lockedCollection->company_id !== (int) $expectedContext['company']
                    || $lockedCollection->payroll_month->toDateString() !== $expectedContext['month']
                    || PayrollSheetRowStateService::normalizeNote($lockedCollection->notes) !== $expectedContext['note']
                    || ($lockedCollection->hasFinancialImpact() && ! PayrollCollectionPreview::onlyRejectedTransfers($lockedCollection))) {
                    PayrollSheetScope::invalidContext();
                }
            }

            if (! EligiblePayrollQuery::isManagedEligible($lockedPayroll)) {
                throw ValidationException::withMessages([
                    'payroll_record' => __('financial.errors.legacy_record_not_eligible'),
                ]);
            }

            $colAvailableHalalas = (int) round(PayrollRecordFinancialService::collectionSummary($lockedCollection)['available_to_settle'] * 100);
            $payAvailableHalalas = (int) round(PayrollRecordFinancialService::payrollSummary($lockedPayroll)['available_for_disbursement'] * 100);

            if ($expectedContext !== null && $colAvailableHalalas !== (int) $expectedContext['cents']) {
                PayrollSheetScope::invalidContext();
            }

            if ($expectedPayrollAvailableHalalas !== null && $payAvailableHalalas !== $expectedPayrollAvailableHalalas) {
                PayrollSheetScope::invalidContext();
            }

            if ($amountHalalas > $colAvailableHalalas) {
                throw ValidationException::withMessages([
                    'amount' => __('financial.errors.exceeds_available_collection'),
                ]);
            }

            if ($amountHalalas > $payAvailableHalalas) {
                throw ValidationException::withMessages([
                    'amount' => __('financial.errors.exceeds_available_payroll'),
                ]);
            }

            $allocation = PayrollDeductionSettlementService::reserve(
                collection: $lockedCollection,
                payroll: $lockedPayroll,
                amount: $amountHalalas / 100,
                requestKey: $requestKey,
                actor: $actor,
            );

            $freshPayroll = $lockedPayroll->fresh();
            $paySummaryAfter = PayrollRecordFinancialService::payrollSummary($freshPayroll);
            $remainingAvailableHalalas = (int) round(((float) $paySummaryAfter['available_for_disbursement']) * 100);

            if ($remainingAvailableHalalas <= 0) {
                $reservedKeys = collect($freshPayroll->metadata['linked_collection_deductions'] ?? [])
                    ->where('status', 'reserved')
                    ->keys()
                    ->values()
                    ->all();

                if ($reservedKeys !== []) {
                    if ($beforeConfirmHook !== null) {
                        $beforeConfirmHook($lockedCollection->fresh(), $freshPayroll, $allocation);
                    }

                    $confirmedList = PayrollDeductionSettlementService::confirmBatch(
                        payroll: $freshPayroll,
                        requestKeys: $reservedKeys,
                        actor: $actor,
                        allowZeroCashOnly: true,
                    );

                    foreach ($confirmedList as $confirmed) {
                        if (($confirmed['request_key'] ?? null) === $requestKey) {
                            $allocation = $confirmed;
                            break;
                        }
                    }

                    return [
                        'status' => 'deduction_settled',
                        'allocation_status' => 'confirmed',
                        'allocation' => $allocation,
                        'collection_id' => (int) $lockedCollection->id,
                        'payroll_id' => (int) $lockedPayroll->id,
                        'amount_halalas' => $amountHalalas,
                    ];
                }
            }

            return [
                'status' => 'deduction_reserved',
                'allocation_status' => 'reserved',
                'allocation' => $allocation,
                'collection_id' => (int) $lockedCollection->id,
                'payroll_id' => (int) $lockedPayroll->id,
                'amount_halalas' => $amountHalalas,
            ];
        });
    }

    /**
     * Verify an idempotent deduction replay for Phase 1 of PayrollSheetSaver (before assertDraftBaseline).
     * Returns the matched allocation array if this requestKey was already successfully reserved/confirmed
     * by the same actor with matching collection, payroll, and amount; returns null if not found.
     * Throws ValidationException if the key exists with mismatched inputs, different actor, or cancelled/reversed status.
     *
     * @return array<string, mixed>|null
     */
    public static function findVerifiedReplay(
        PayrollRecord $lockedCollection,
        PayrollCollectionChoice $choice,
        ?User $actor = null,
    ): ?array {
        if (! $choice->type->isSalaryDeduction() || $choice->payrollRecordId === null || $choice->amountHalalas === null) {
            return null;
        }

        $allocations = $lockedCollection->metadata['salary_deduction_allocations'] ?? [];
        if (! is_array($allocations) || ! array_key_exists($choice->key, $allocations)) {
            return null;
        }

        $payroll = PayrollRecord::query()->whereKey($choice->payrollRecordId)->first();
        if (! $payroll) {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.request_key_reused'),
            ]);
        }

        $actor = self::resolveAndAuthorize($lockedCollection, $payroll, $actor);

        return self::inspectLockedReplay(
            lockedCollection: $lockedCollection,
            lockedPayroll: $payroll,
            requestKey: $choice->key,
            amountHalalas: $choice->amountHalalas,
            actor: $actor,
        );
    }

    private static function resolveAndAuthorize(PayrollRecord $collection, PayrollRecord $payroll, ?User $actor = null): User
    {
        $actor = $actor ?? auth()->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException(__('financial.errors.unauthenticated'));
        }

        $auth = app(CompanyAuthorizationService::class);
        $auth->authorize($actor, 'disburse_payroll_salary', $collection);
        $auth->authorize($actor, 'disburse_payroll_salary', $payroll);

        return $actor;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function inspectLockedReplay(
        PayrollRecord $lockedCollection,
        PayrollRecord $lockedPayroll,
        string $requestKey,
        int $amountHalalas,
        User $actor,
    ): ?array {
        $colAllocations = $lockedCollection->metadata['salary_deduction_allocations'] ?? [];
        $payLinked = $lockedPayroll->metadata['linked_collection_deductions'] ?? [];

        $hasCol = is_array($colAllocations) && array_key_exists($requestKey, $colAllocations);
        $hasPay = is_array($payLinked) && array_key_exists($requestKey, $payLinked);

        if (! $hasCol && ! $hasPay) {
            return null;
        }

        if (! $hasCol || ! $hasPay || ! is_array($colAllocations[$requestKey]) || ! is_array($payLinked[$requestKey])) {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.request_key_reused'),
            ]);
        }

        $allocation = $colAllocations[$requestKey];
        $linked = $payLinked[$requestKey];

        $expectedFingerprint = hash('sha256', json_encode([
            'collection_id' => $lockedCollection->id,
            'payroll_id' => $lockedPayroll->id,
            'amount' => round($amountHalalas / 100, 2),
        ], JSON_THROW_ON_ERROR));

        $allocHalalas = (int) round(((float) ($allocation['amount'] ?? 0)) * 100);
        $linkedHalalas = (int) round(((float) ($linked['amount'] ?? 0)) * 100);

        $allocStatus = (string) ($allocation['status'] ?? '');
        $linkedStatus = (string) ($linked['status'] ?? '');

        if (! in_array($allocStatus, ['reserved', 'confirmed'], true)
            || $allocStatus !== $linkedStatus) {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.deduction_replay_cancelled_or_reversed'),
            ]);
        }

        if (($allocation['fingerprint'] ?? null) !== $expectedFingerprint
            || (int) ($allocation['created_by'] ?? 0) !== (int) $actor->id
            || (int) ($allocation['collection_record_id'] ?? 0) !== (int) $lockedCollection->id
            || (int) ($allocation['payroll_record_id'] ?? 0) !== (int) $lockedPayroll->id
            || (int) ($linked['collection_record_id'] ?? 0) !== (int) $lockedCollection->id
            || (string) ($allocation['id'] ?? '') === ''
            || (string) ($allocation['id'] ?? '') !== (string) ($linked['id'] ?? '')
            || $allocHalalas !== $amountHalalas
            || $linkedHalalas !== $amountHalalas) {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.request_key_reused'),
            ]);
        }

        return $allocation;
    }
}
