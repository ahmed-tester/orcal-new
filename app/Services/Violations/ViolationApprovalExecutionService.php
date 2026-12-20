<?php

namespace App\Services\Violations;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Enums\ViolationTransactionType;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationTransaction;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Payroll\FinancialApprovalNotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ViolationApprovalExecutionService
{
    private static ?int $executingRequestId = null;

    private static ?int $executingRequestVersion = null;

    public static function isExecutingRequest(?int $requestId, ?int $version = null): bool
    {
        if ($requestId === null || $requestId <= 0 || static::$executingRequestId !== $requestId) {
            return false;
        }

        if ($version !== null && static::$executingRequestVersion !== $version) {
            return false;
        }

        return DB::transactionLevel() > 0;
    }

    /**
     * Final Layer 1 manager approval: executes voucher creation, balance update, and settlement atomically.
     */
    public static function approveManager(
        FinancialApprovalRequest $request,
        User $manager,
        ?string $notes = null,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        $alreadyExecuted = false;

        try {
            $executed = static::executeInTransaction($request, $manager, $notes, $expectedVersion, $alreadyExecuted);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            static::recordExecutionFailure($request, $manager, $e->getMessage());
            throw $e;
        }

        if (! $alreadyExecuted) {
            static::notifyExecuted($executed);
        }

        return $executed;
    }

    /**
     * Lock linked violations in deterministic ascending ID order to avoid deadlocks.
     *
     * @param  list<int>  $violationIds
     * @return Collection<int, Violation>
     */
    public static function lockViolations(array $violationIds): Collection
    {
        if ($violationIds === []) {
            return collect();
        }

        sort($violationIds);

        return Violation::query()
            ->whereIn('id', $violationIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * Re-verify every linked violation's existence, company ownership, remaining balance, and allocation against the approved snapshot.
     *
     * @param  Collection<int, Violation>  $lockedViolations
     */
    public static function verifyCurrentViolationsMatchSnapshot(
        ViolationApprovalData $data,
        Collection $lockedViolations,
    ): void {
        if ($data->linkType === ViolationTransactionFormService::LINK_UNLINKED) {
            return;
        }

        if ($lockedViolations->count() !== count($data->violationIds())) {
            throw ValidationException::withMessages([
                'violations' => __('violations.transactions.errors.snapshot_violation_changed'),
            ]);
        }

        foreach ($data->allocations as $allocation) {
            $violation = $lockedViolations->get($allocation['violation_id']);
            if (! $violation || (int) $violation->company_id !== $data->companyId) {
                throw ValidationException::withMessages([
                    'violations' => __('violations.transactions.errors.snapshot_violation_changed'),
                ]);
            }

            if ($data->transactionType === ViolationTransactionType::OUTGOING) {
                $currentRemaining = ViolationApprovalData::toHalalas($violation->remaining_amount);
                if ($currentRemaining !== $allocation['remaining_halalas']
                    || $allocation['allocated_halalas'] <= 0
                    || $allocation['allocated_halalas'] > $currentRemaining) {
                    throw ValidationException::withMessages([
                        'violations' => __('violations.transactions.errors.snapshot_violation_changed'),
                    ]);
                }
            }
        }
    }

    protected static function executeInTransaction(
        FinancialApprovalRequest $request,
        User $manager,
        ?string $notes,
        ?int $expectedVersion = null,
        bool &$alreadyExecuted = false,
    ): FinancialApprovalRequest {
        return DB::transaction(function () use ($request, $manager, $notes, $expectedVersion, &$alreadyExecuted): FinancialApprovalRequest {
            $locked = FinancialApprovalRequest::query()
                ->with(['companies:id'])
                ->lockForUpdate()
                ->findOrFail($request->id);

            ViolationApprovalService::assertViolationSource($locked);
            ViolationApprovalService::assertExpectedVersion($locked, $expectedVersion);

            if ($locked->status === FinancialApprovalStatus::EXECUTED) {
                return static::handleAlreadyExecuted($locked, $manager, $alreadyExecuted);
            }

            static::assertManagerCanExecute($locked, $manager);

            $data = ViolationApprovalData::fromRequest($locked);
            static::lockCompanyRow($data->companyId);

            $lockedViolations = static::lockViolations($data->violationIds());
            static::verifyCurrentViolationsMatchSnapshot($data, $lockedViolations);

            $newBalanceHalalas = static::computeValidatedNewBalanceHalalas($data);
            $voucher = static::createApprovedVoucher($locked, $data, $manager, $newBalanceHalalas);

            $locked->update([
                'status' => FinancialApprovalStatus::EXECUTED,
                'manager_decided_at' => now(),
                'executed_at' => now(),
                'last_error' => null,
            ]);

            ViolationApprovalService::recordLog(
                request: $locked,
                action: 'manager_approved',
                actor: $manager,
                actorRole: 'department_manager',
                fromStatus: FinancialApprovalStatus::PENDING_MANAGER->value,
                toStatus: FinancialApprovalStatus::EXECUTED->value,
                reason: $notes,
                context: [
                    'violation_transaction_id' => $voucher->id,
                    'voucher_number' => $voucher->voucher_number,
                    'balance_after' => (float) $voucher->balance_after,
                    'total_amount' => (float) $locked->total_amount,
                ],
            );

            return $locked->refresh()->load(['companies', 'submitter', 'treasuryReviewer', 'violationTransaction']);
        });
    }

    protected static function handleAlreadyExecuted(
        FinancialApprovalRequest $locked,
        User $manager,
        bool &$alreadyExecuted,
    ): FinancialApprovalRequest {
        if (! ViolationApprovalScopeService::isAssignedManager($manager, $locked)
            && ! ViolationApprovalScopeService::canViewRequest($manager, $locked)) {
            throw new AuthorizationException(__('financial.errors.unauthorized_manager_approval'));
        }

        $alreadyExecuted = true;

        return $locked->load(['companies', 'submitter', 'treasuryReviewer', 'violationTransaction']);
    }

    protected static function assertManagerCanExecute(FinancialApprovalRequest $locked, User $manager): void
    {
        if ($locked->status !== FinancialApprovalStatus::PENDING_MANAGER) {
            throw ValidationException::withMessages([
                'status' => __('financial.errors.request_not_pending_manager'),
            ]);
        }

        if (! ViolationApprovalScopeService::isAssignedManager($manager, $locked)) {
            throw new AuthorizationException(__('financial.errors.unauthorized_manager_approval'));
        }
    }

    protected static function lockCompanyRow(int $companyId): void
    {
        if (! DB::table('companies')->where('id', $companyId)->lockForUpdate()->first()) {
            throw ValidationException::withMessages([
                'company_id' => __('violations.transactions.errors.company_required'),
            ]);
        }
    }

    protected static function computeValidatedNewBalanceHalalas(ViolationApprovalData $data): int
    {
        $lastTx = ViolationTransaction::query()
            ->where('company_id', $data->companyId)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        $previousHalalas = $lastTx ? ViolationApprovalData::toHalalas($lastTx->balance_after) : 0;
        $newHalalas = $data->transactionType === ViolationTransactionType::INCOMING
            ? $previousHalalas + $data->amountHalalas
            : $previousHalalas - $data->amountHalalas;

        if ($data->transactionType === ViolationTransactionType::OUTGOING && $newHalalas < 0) {
            throw ValidationException::withMessages([
                'amount' => __('violations.transactions.errors.insufficient_fund_balance', [
                    'balance' => number_format(ViolationApprovalData::fromHalalas($previousHalalas), 2),
                    'requested' => number_format($data->amountDecimal(), 2),
                ]),
            ]);
        }

        return $newHalalas;
    }

    protected static function createApprovedVoucher(
        FinancialApprovalRequest $locked,
        ViolationApprovalData $data,
        User $manager,
        int $newBalanceHalalas,
    ): ViolationTransaction {
        $voucherMetadata = ['link_type' => $data->linkType];
        if ($data->linkType === ViolationTransactionFormService::LINK_MULTIPLE) {
            $voucherMetadata['selected_violation_ids'] = $data->violationIds();
        }
        if ($data->receiptEvidence !== null) {
            $voucherMetadata['receipt_evidence'] = $data->receiptEvidence;
        }

        static::$executingRequestId = (int) $locked->id;
        static::$executingRequestVersion = (int) $locked->version;

        try {
            return ViolationTransaction::create([
                'company_id' => $data->companyId,
                'violation_id' => $data->linkType === ViolationTransactionFormService::LINK_SINGLE ? $data->violationId : null,
                'transaction_type' => $data->transactionType,
                'amount' => $data->amountDecimal(),
                'transaction_date' => $data->transactionDate,
                'description' => $data->description,
                'executed_by' => $manager->id,
                'financial_approval_request_id' => $locked->id,
                'balance_after' => ViolationApprovalData::fromHalalas($newBalanceHalalas),
                'metadata' => $voucherMetadata,
            ]);
        } finally {
            static::$executingRequestId = null;
            static::$executingRequestVersion = null;
        }
    }

    protected static function notifyExecuted(FinancialApprovalRequest $executed): void
    {
        $recipients = collect([$executed->submitter, $executed->treasuryReviewer])
            ->filter(fn ($u) => $u instanceof User && DepartmentManagerResolverService::isActiveStatus($u->status))
            ->unique('id')
            ->values();

        if ($recipients->isNotEmpty()) {
            FinancialApprovalNotificationService::dispatch(
                $recipients,
                $executed,
                'ViolationFundApprovalExecuted',
                'violations.transactions.notifications.executed_title',
                'violations.transactions.notifications.executed_body',
                'executed',
                'success',
            );
        }
    }

    protected static function recordExecutionFailure(FinancialApprovalRequest $request, User $manager, string $message): void
    {
        FinancialApprovalRequest::query()
            ->whereKey($request->id)
            ->where('status', FinancialApprovalStatus::PENDING_MANAGER->value)
            ->update(['last_error' => $message]);

        ViolationApprovalService::recordLog(
            request: $request,
            action: 'execution_failed',
            actor: $manager,
            actorRole: 'department_manager',
            fromStatus: FinancialApprovalStatus::PENDING_MANAGER->value,
            toStatus: FinancialApprovalStatus::PENDING_MANAGER->value,
            reason: $message,
        );
    }
}
