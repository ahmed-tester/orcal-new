<?php

namespace App\Services\Tasks\Renewals;

use App\Models\Employee;
use App\Models\TaskAssignmentItem;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Tasks\Renewals\Claims\RenewalAssignmentService;
use App\Services\Tasks\Renewals\Claims\RenewalClaimEvaluationService;
use App\Services\Tasks\Renewals\Claims\RenewalReassignmentService;
use Illuminate\Support\Collection;

class DocumentRenewalClaimService
{
    /**
     * @return array{request_id: int, company_id: int, auto_assigned: bool}|null
     */
    public static function activeAssignmentContext(): ?array
    {
        return RenewalAssignmentService::activeAssignmentContext();
    }

    /**
     * Atomically claim an available document renewal request and create
     * one dedicated TaskAssignment with one TaskAssignmentItem.
     *
     * @return array{request: UnifiedDeficiencyTask, item: TaskAssignmentItem, already_claimed_by_user: bool}
     */
    public static function claim(User $user, UnifiedDeficiencyTask $request): array
    {
        return RenewalAssignmentService::claim($user, $request);
    }

    /**
     * Atomically assign a newly created v2 request inside the creator transaction
     * when exactly one eligible claimant exists. Always re-verifies live claimants
     * under current read before assigning.
     *
     * @return array{outcome: string, eligible_count: int, request: UnifiedDeficiencyTask, item: ?TaskAssignmentItem}
     */
    public static function assignCreatedRequestToSoleCandidate(
        UnifiedDeficiencyTask $lockedRequest,
        ?Employee $soleEmployee = null,
    ): array {
        return RenewalClaimEvaluationService::assignCreatedRequestToSoleCandidate($lockedRequest, $soleEmployee);
    }

    /**
     * Re-evaluate an open available v2 request under lock:
     * - 0 eligible claimants -> mark unassignable and alert admins (deduplicated)
     * - 1 eligible claimant  -> auto-assign atomically (system assignment, no user impersonation)
     * - 2+ eligible claimants -> keep available and notify newly eligible claimants (deduplicated)
     *
     * @param  Collection<int, User>|null  $cachedSuperAdmins
     * @param  array<string, true>|null  $precheckedDelivered
     * @return array{outcome: string, eligible_count: int, request: ?UnifiedDeficiencyTask, item: ?TaskAssignmentItem}
     */
    public static function autoAssignSoleCandidate(
        UnifiedDeficiencyTask $request,
        ?Collection $cachedSuperAdmins = null,
        ?array $precheckedDelivered = null,
    ): array {
        return RenewalClaimEvaluationService::autoAssignSoleCandidate(
            $request,
            $cachedSuperAdmins,
            $precheckedDelivered,
        );
    }

    /**
     * Shared transactional V2 evaluation used by both request creation and re-evaluation.
     *
     * @param  Collection<int, User>|null  $cachedSuperAdmins
     * @param  array<string, true>|null  $precheckedDelivered
     * @return array{outcome: string, eligible_count: int, request: UnifiedDeficiencyTask, item: ?TaskAssignmentItem}
     */
    public static function evaluateLockedV2Request(
        UnifiedDeficiencyTask $locked,
        ?Collection $cachedSuperAdmins = null,
        ?array $precheckedDelivered = null,
    ): array {
        return RenewalClaimEvaluationService::evaluateLockedV2Request(
            $locked,
            $cachedSuperAdmins,
            $precheckedDelivered,
        );
    }

    /**
     * Dedicated renewal reassignment that preserves the single TaskAssignmentItem,
     * UnifiedDeficiencyTask, Invoice, due_date, and settings snapshot.
     */
    public static function reassign(
        User $actor,
        UnifiedDeficiencyTask $request,
        Employee $targetEmployee,
        string $reason,
    ): TaskAssignmentItem {
        return RenewalReassignmentService::reassign($actor, $request, $targetEmployee, $reason);
    }

    public static function assertSourceConsistent(UnifiedDeficiencyTask $locked): void
    {
        RenewalAssignmentService::assertSourceConsistent($locked);
    }
}
