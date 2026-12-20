<?php

namespace App\Services\Violations;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Company;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestLog;
use App\Models\User;
use App\Models\ViolationTransaction;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Payroll\FinancialApprovalNotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ViolationApprovalService
{
    private static ?int $updatingDescriptionTransactionId = null;

    public static function isExecutingRequest(?int $requestId, ?int $version = null): bool
    {
        return ViolationApprovalExecutionService::isExecutingRequest($requestId, $version);
    }

    public static function isUpdatingDescription(?int $transactionId): bool
    {
        return $transactionId !== null
            && $transactionId > 0
            && static::$updatingDescriptionTransactionId === $transactionId
            && DB::transactionLevel() > 0;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function submit(
        array $input,
        User $submitter,
        ?string $notes = null,
        ?string $attemptKey = null,
        ?int $parentRequestId = null,
    ): FinancialApprovalRequest {
        return ViolationApprovalSubmissionService::submit($input, $submitter, $notes, $attemptKey, $parentRequestId);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function resubmitReturned(
        FinancialApprovalRequest $returnedRequest,
        array $input,
        User $submitter,
        ?string $notes = null,
        ?string $attemptKey = null,
    ): FinancialApprovalRequest {
        return ViolationApprovalSubmissionService::submit($input, $submitter, $notes, $attemptKey, (int) $returnedRequest->id);
    }

    /**
     * Stage 1: First valid violation fund reviewer approval atomically claims the request
     * and routes it to their Layer 1 manager. No voucher or balance change occurs here.
     */
    public static function approveFirstStage(
        FinancialApprovalRequest $request,
        User $reviewer,
        ?string $notes = null,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        $updated = DB::transaction(fn (): FinancialApprovalRequest => static::applyFirstStageInTransaction($request, $reviewer, $notes, $expectedVersion));

        if ($updated->managerUser) {
            FinancialApprovalNotificationService::dispatch(
                collect([$updated->managerUser]),
                $updated,
                'ViolationFundApprovalManagerPending',
                'violations.transactions.notifications.manager_pending_title',
                'violations.transactions.notifications.manager_pending_body',
                'manager',
                'info',
            );
        }

        return $updated;
    }

    public static function approveManager(
        FinancialApprovalRequest $request,
        User $manager,
        ?string $notes = null,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        return ViolationApprovalExecutionService::approveManager($request, $manager, $notes, $expectedVersion);
    }

    /**
     * Reroute a pending violation request back to eligible reviewers when the route changed or became invalid.
     */
    public static function reroute(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        $cleanReason = static::requireReason($reason);

        $outcome = DB::transaction(fn (): array => static::applyRerouteInTransaction($request, $actor, $cleanReason, $expectedVersion));

        FinancialApprovalNotificationService::dispatch(
            $outcome['reviewers'],
            $outcome['request'],
            'ViolationFundApprovalRerouted',
            'violations.transactions.notifications.submitted_title',
            'violations.transactions.notifications.submitted_body',
            'violation_reviewer',
            'warning',
        );

        return $outcome['request'];
    }

    public static function returnRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return static::transitionNegative($request, $actor, $reason, FinancialApprovalStatus::RETURNED, 'returned', $expectedVersion);
    }

    public static function rejectRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return static::transitionNegative($request, $actor, $reason, FinancialApprovalStatus::REJECTED, 'rejected', $expectedVersion);
    }

    /**
     * Audited description-only correction on a posted voucher (including legacy vouchers).
     */
    public static function updateDescription(
        ViolationTransaction $transaction,
        ?string $newDescription,
        User $actor,
    ): ViolationTransaction {
        if (! DepartmentManagerResolverService::isActiveStatus($actor->status)
            || ! $actor->can('update', $transaction)) {
            throw new AuthorizationException(__('violations.transactions.errors.unauthorized_description_edit'));
        }

        $cleanDescription = $newDescription !== null ? trim($newDescription) : null;
        $cleanDescription = $cleanDescription === '' ? null : $cleanDescription;

        return DB::transaction(function () use ($transaction, $cleanDescription, $actor): ViolationTransaction {
            $locked = ViolationTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if ($locked->description === $cleanDescription) {
                return $locked;
            }

            $meta = is_array($locked->metadata) ? $locked->metadata : [];
            $meta['description_audit'][] = [
                'old_description' => $locked->description,
                'new_description' => $cleanDescription,
                'actor_id' => $actor->id,
                'actor_name' => $actor->name,
                'updated_at' => now()->toDateTimeString(),
            ];

            static::$updatingDescriptionTransactionId = (int) $locked->id;
            try {
                $locked->description = $cleanDescription;
                $locked->metadata = $meta;
                $locked->save();
            } finally {
                static::$updatingDescriptionTransactionId = null;
            }

            return $locked->refresh();
        });
    }

    public static function assertViolationSource(FinancialApprovalRequest $request): void
    {
        if ($request->source_type !== FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION) {
            throw ValidationException::withMessages([
                'source_type' => __('financial.errors.unsupported_approval_source'),
            ]);
        }
    }

    public static function assertExpectedVersion(FinancialApprovalRequest $locked, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && (int) $locked->version !== $expectedVersion) {
            throw ValidationException::withMessages([
                'version' => __('violations.transactions.errors.stale_request_version'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function recordLog(
        FinancialApprovalRequest $request,
        string $action,
        ?User $actor,
        string $actorRole,
        ?string $fromStatus,
        ?string $toStatus,
        ?string $reason = null,
        array $context = [],
    ): void {
        FinancialApprovalRequestLog::create([
            'request_id' => $request->id,
            'version' => $request->version,
            'action' => $action,
            'actor_id' => $actor?->id,
            'actor_role' => $actorRole,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'reason' => $reason,
            'context' => $context ?: null,
            'created_at' => now(),
        ]);
    }

    protected static function applyFirstStageInTransaction(
        FinancialApprovalRequest $request,
        User $reviewer,
        ?string $notes,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        $locked = FinancialApprovalRequest::query()->with(['companies:id'])->lockForUpdate()->findOrFail($request->id);
        static::assertViolationSource($locked);
        static::assertExpectedVersion($locked, $expectedVersion);

        if ($locked->status !== FinancialApprovalStatus::PENDING_TREASURY) {
            throw ValidationException::withMessages(['status' => __('violations.transactions.errors.request_not_pending_review')]);
        }

        if ((int) $locked->submitted_by === (int) $reviewer->id) {
            throw new AuthorizationException(__('violations.transactions.errors.submitter_cannot_review'));
        }

        $data = ViolationApprovalData::fromRequest($locked);
        if (! ViolationApprovalScopeService::coversCompany($reviewer, $data->companyId, (int) $locked->submitted_by)) {
            throw new AuthorizationException(__('violations.transactions.errors.unauthorized_review'));
        }

        $resolved = DepartmentManagerResolverService::resolveForUser($reviewer);
        if (! $resolved['ok'] || ! $resolved['root_department'] || ! $resolved['manager_employee'] || ! $resolved['manager_user']) {
            throw ValidationException::withMessages(['manager_id' => __('financial.errors.manager_path_unavailable')]);
        }

        $locked->update([
            'status' => FinancialApprovalStatus::PENDING_MANAGER,
            'treasury_reviewer_id' => $reviewer->id,
            'treasury_reviewer_department_id' => $resolved['department']->id,
            'treasury_reviewed_at' => now(),
            'manager_department_id' => $resolved['root_department']->id,
            'manager_employee_id' => $resolved['manager_employee']->id,
            'manager_user_id' => $resolved['manager_user']->id,
            'last_error' => null,
        ]);

        static::recordLog(
            request: $locked,
            action: 'violation_reviewed',
            actor: $reviewer,
            actorRole: 'violation_reviewer',
            fromStatus: FinancialApprovalStatus::PENDING_TREASURY->value,
            toStatus: FinancialApprovalStatus::PENDING_MANAGER->value,
            reason: $notes,
            context: [
                'reviewer_department_id' => $resolved['department']->id,
                'manager_department_id' => $resolved['root_department']->id,
                'manager_employee_id' => $resolved['manager_employee']->id,
                'manager_user_id' => $resolved['manager_user']->id,
                'path_ids' => $resolved['path_ids'],
            ],
        );

        return $locked->refresh()->load(['companies', 'managerUser']);
    }

    /**
     * @return array{request: FinancialApprovalRequest, reviewers: Collection<int, User>}
     */
    protected static function applyRerouteInTransaction(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        ?int $expectedVersion = null,
    ): array {
        $locked = FinancialApprovalRequest::query()->with(['companies:id'])->lockForUpdate()->findOrFail($request->id);
        static::assertViolationSource($locked);
        static::assertExpectedVersion($locked, $expectedVersion);

        if (! ViolationApprovalScopeService::canReroute($actor, $locked)) {
            throw new AuthorizationException(__('financial.errors.unauthorized_reroute_request'));
        }

        $data = ViolationApprovalData::fromRequest($locked);
        $lockedViolations = ViolationApprovalExecutionService::lockViolations($data->violationIds());
        ViolationApprovalExecutionService::verifyCurrentViolationsMatchSnapshot($data, $lockedViolations);

        $eligibleReviewers = ViolationApprovalScopeService::findEligibleReviewers($data->companyId, (int) $locked->submitted_by);
        if ($eligibleReviewers->isEmpty()) {
            $companyName = Company::query()->whereKey($data->companyId)->value('trade_name') ?: ('#'.$data->companyId);
            throw ValidationException::withMessages([
                'companies' => __('violations.transactions.errors.no_eligible_reviewer', ['company' => $companyName]),
            ]);
        }

        $fromStatus = $locked->status->value;
        $oldRoute = $locked->only([
            'version',
            'treasury_reviewer_id',
            'treasury_reviewer_department_id',
            'manager_department_id',
            'manager_employee_id',
            'manager_user_id',
        ]);
        $nextVersion = ((int) $locked->version) + 1;

        $locked->update([
            'version' => $nextVersion,
            'status' => FinancialApprovalStatus::PENDING_TREASURY,
            'treasury_reviewer_id' => null,
            'treasury_reviewer_department_id' => null,
            'treasury_reviewed_at' => null,
            'manager_department_id' => null,
            'manager_employee_id' => null,
            'manager_user_id' => null,
            'manager_decided_at' => null,
            'last_error' => null,
        ]);

        static::recordLog(
            request: $locked,
            action: 'rerouted',
            actor: $actor,
            actorRole: $actor->isSuperAdmin() ? 'super_admin' : 'submitter',
            fromStatus: $fromStatus,
            toStatus: FinancialApprovalStatus::PENDING_TREASURY->value,
            reason: $reason,
            context: [
                'old_route' => $oldRoute,
                'new_version' => $nextVersion,
                'eligible_reviewer_ids' => $eligibleReviewers->pluck('id')->all(),
            ],
        );

        return ['request' => $locked->refresh()->load(['companies']), 'reviewers' => $eligibleReviewers];
    }

    protected static function transitionNegative(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        FinancialApprovalStatus $targetStatus,
        string $action,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        $cleanReason = static::requireReason($reason);

        $updated = DB::transaction(function () use ($request, $actor, $cleanReason, $targetStatus, $action, $expectedVersion): FinancialApprovalRequest {
            $locked = FinancialApprovalRequest::query()->with(['companies:id'])->lockForUpdate()->findOrFail($request->id);
            static::assertViolationSource($locked);
            static::assertExpectedVersion($locked, $expectedVersion);

            $fromStatus = $locked->status;
            $actorRole = static::authorizeNegativeTransition($locked, $actor);

            $locked->update(['status' => $targetStatus, 'last_error' => null]);

            static::recordLog($locked, $action, $actor, $actorRole, $fromStatus->value, $targetStatus->value, $cleanReason);

            return $locked->refresh()->load(['submitter', 'treasuryReviewer']);
        });

        static::notifyNegativeOutcome($updated, $actor, $targetStatus, $action, $cleanReason);

        return $updated;
    }

    protected static function notifyNegativeOutcome(
        FinancialApprovalRequest $updated,
        User $actor,
        FinancialApprovalStatus $targetStatus,
        string $action,
        string $reason,
    ): void {
        $recipients = collect([$updated->submitter, $updated->treasuryReviewer])
            ->filter(fn ($u) => $u instanceof User && (int) $u->id !== (int) $actor->id && DepartmentManagerResolverService::isActiveStatus($u->status))
            ->unique('id')
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $isRejected = $targetStatus === FinancialApprovalStatus::REJECTED;

        FinancialApprovalNotificationService::dispatch(
            $recipients,
            $updated,
            'ViolationFundApproval'.ucfirst($action),
            $isRejected ? 'violations.transactions.notifications.rejected_title' : 'violations.transactions.notifications.returned_title',
            $isRejected ? 'violations.transactions.notifications.rejected_body' : 'violations.transactions.notifications.returned_body',
            $action,
            $isRejected ? 'danger' : 'warning',
            ['reason' => $reason],
        );
    }

    protected static function authorizeNegativeTransition(FinancialApprovalRequest $locked, User $actor): string
    {
        if ($locked->status === FinancialApprovalStatus::PENDING_TREASURY) {
            if ((int) $locked->submitted_by === (int) $actor->id) {
                throw new AuthorizationException(__('violations.transactions.errors.submitter_cannot_review'));
            }
            if (! ViolationApprovalScopeService::canReviewFirstStage($actor, $locked)) {
                throw new AuthorizationException(__('violations.transactions.errors.unauthorized_review'));
            }

            return 'violation_reviewer';
        }

        if ($locked->status === FinancialApprovalStatus::PENDING_MANAGER) {
            if (! ViolationApprovalScopeService::isAssignedManager($actor, $locked)) {
                throw new AuthorizationException(__('financial.errors.unauthorized_manager_approval'));
            }

            return 'department_manager';
        }

        throw ValidationException::withMessages(['status' => __('financial.errors.request_cannot_be_decided')]);
    }

    protected static function requireReason(string $reason): string
    {
        $clean = trim($reason);
        if ($clean === '') {
            throw ValidationException::withMessages([
                'reason' => __('financial.errors.decision_reason_required'),
            ]);
        }

        return $clean;
    }
}
