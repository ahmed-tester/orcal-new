<?php

namespace App\Services\Tasks\Renewals\Claims;

use App\Models\Employee;
use App\Models\TaskAssignmentItem;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Tasks\Renewals\Access\RenewalClaimantResolver;
use App\Services\Tasks\Renewals\Access\RenewalDepartmentScopeService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RenewalClaimEvaluationService
{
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
        return self::evaluateLockedV2Request($lockedRequest);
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
        return DB::transaction(function () use ($request, $cachedSuperAdmins, $precheckedDelivered): array {
            $locked = UnifiedDeficiencyTask::query()
                ->lockForUpdate()
                ->find($request->getKey());

            if (
                ! $locked instanceof UnifiedDeficiencyTask
                || ! $locked->isRenewalV2()
                || $locked->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE
                || $locked->responsible_employee_id !== null
            ) {
                return [
                    'outcome' => 'skipped',
                    'eligible_count' => 0,
                    'request' => $locked,
                    'item' => null,
                ];
            }

            return self::evaluateLockedV2Request($locked, $cachedSuperAdmins, $precheckedDelivered);
        }, 3);
    }

    /**
     * Shared transactional V2 evaluation used by both request creation and re-evaluation.
     * Uses live current reads (sharedLock on MySQL) and a bounded stability check before
     * creating an automatic sole-candidate assignment.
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
        $maxAttempts = 2;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $claimants = RenewalClaimantResolver::eligibleClaimantsForCompany((int) $locked->company_id, currentRead: true);
            $count = $claimants->count();
            $meta = is_array($locked->metadata) ? $locked->metadata : [];

            // Always verify source document consistency regardless of candidate count (0 / 1 / 2+)
            // before clearing any existing source_conflict, auto-assigning, or sending claim invitations.
            try {
                RenewalAssignmentService::assertSourceConsistent($locked);
            } catch (ValidationException $e) {
                return self::handleSourceConflict($locked, $meta, $count, (string) $e->validator->errors()->first());
            }

            if ($count === 0) {
                return self::handleUnassignable($locked, $meta, $cachedSuperAdmins, $precheckedDelivered);
            }

            if ($count > 1) {
                return self::handleAvailableMultiple($locked, $meta, $claimants, $precheckedDelivered);
            }

            /** @var Employee $soleEmployee */
            $soleEmployee = $claimants->first();
            $confirmed = collect();

            if (! self::isSoleClaimantStillEligible($locked, $soleEmployee, $confirmed)) {
                if ($attempt < $maxAttempts) {
                    continue;
                }

                // Could not stabilize within bounded retries: leave available for next re-evaluation
                $meta['unassignable'] = false;
                $meta['eligible_claimants_count'] = $confirmed->count();
                $locked->update(['metadata' => $meta]);

                return [
                    'outcome' => 'unstable_deferred',
                    'eligible_count' => $confirmed->count(),
                    'request' => $locked,
                    'item' => null,
                ];
            }

            $assigned = RenewalAssignmentService::assignSoleCandidateToLockedV2Request($locked, $soleEmployee);

            return [
                'outcome' => 'auto_assigned',
                'eligible_count' => 1,
                'request' => $assigned['request'],
                'item' => $assigned['item'],
            ];
        }

        return [
            'outcome' => 'unstable_deferred',
            'eligible_count' => 0,
            'request' => $locked,
            'item' => null,
        ];
    }

    /**
     * @return array{outcome: string, eligible_count: int, request: UnifiedDeficiencyTask, item: ?TaskAssignmentItem}
     */
    private static function handleSourceConflict(
        UnifiedDeficiencyTask $locked,
        array $meta,
        int $count,
        string $reason,
    ): array {
        $isUnassignable = $count === 0;
        $changed = empty($meta['source_conflict'])
            || ($meta['source_conflict_reason'] ?? null) !== $reason
            || (int) ($meta['eligible_claimants_count'] ?? -1) !== $count
            || ((bool) ($meta['unassignable'] ?? false)) !== $isUnassignable;

        if ($changed) {
            $meta['unassignable'] = $isUnassignable;
            $meta['source_conflict'] = true;
            $meta['source_conflict_reason'] = $reason;
            $meta['eligible_claimants_count'] = $count;
            $locked->update(['metadata' => $meta]);
        }

        return [
            'outcome' => 'source_conflict',
            'eligible_count' => $count,
            'request' => $locked,
            'item' => null,
        ];
    }

    /**
     * @param  Collection<int, User>|null  $cachedSuperAdmins
     * @param  array<string, true>|null  $precheckedDelivered
     * @return array{outcome: string, eligible_count: int, request: UnifiedDeficiencyTask, item: ?TaskAssignmentItem}
     */
    private static function handleUnassignable(
        UnifiedDeficiencyTask $locked,
        array $meta,
        ?Collection $cachedSuperAdmins,
        ?array $precheckedDelivered,
    ): array {
        $changed = empty($meta['unassignable'])
            || (int) ($meta['eligible_claimants_count'] ?? -1) !== 0
            || ! empty($meta['source_conflict']);

        if ($changed) {
            $meta['unassignable'] = true;
            $meta['eligible_claimants_count'] = 0;
            unset($meta['source_conflict'], $meta['source_conflict_reason']);
            $locked->update(['metadata' => $meta]);
        }

        DB::afterCommit(function () use ($locked, $cachedSuperAdmins, $precheckedDelivered): void {
            DocumentRenewalNotificationService::notifyUnassignable($locked, $cachedSuperAdmins, $precheckedDelivered);
        });

        return [
            'outcome' => 'unassignable',
            'eligible_count' => 0,
            'request' => $locked,
            'item' => null,
        ];
    }

    /**
     * @param  Collection<int, Employee>  $claimants
     * @param  array<string, true>|null  $precheckedDelivered
     * @return array{outcome: string, eligible_count: int, request: UnifiedDeficiencyTask, item: ?TaskAssignmentItem}
     */
    private static function handleAvailableMultiple(
        UnifiedDeficiencyTask $locked,
        array $meta,
        Collection $claimants,
        ?array $precheckedDelivered,
    ): array {
        $count = $claimants->count();
        $changed = ! empty($meta['unassignable'])
            || (int) ($meta['eligible_claimants_count'] ?? -1) !== $count
            || ! empty($meta['source_conflict']);

        if ($changed) {
            $meta['unassignable'] = false;
            $meta['eligible_claimants_count'] = $count;
            unset($meta['source_conflict'], $meta['source_conflict_reason']);
            $locked->update(['metadata' => $meta]);
        }

        DB::afterCommit(function () use ($locked, $claimants, $precheckedDelivered): void {
            DocumentRenewalNotificationService::notifyAvailable($locked, $claimants, $precheckedDelivered);
        });

        return [
            'outcome' => 'available_multiple',
            'eligible_count' => $count,
            'request' => $locked,
            'item' => null,
        ];
    }

    /**
     * Defensive live re-verification immediately before creating a sole-candidate assignment.
     *
     * @param  Collection<int, Employee>  $confirmed
     */
    private static function isSoleClaimantStillEligible(
        UnifiedDeficiencyTask $locked,
        Employee $soleEmployee,
        Collection &$confirmed,
    ): bool {
        $confirmed = RenewalClaimantResolver::eligibleClaimantsForCompany((int) $locked->company_id, currentRead: true);
        $soleUser = $soleEmployee->user;

        return $confirmed->count() === 1
            && (int) $confirmed->first()->id === (int) $soleEmployee->id
            && $soleUser instanceof User
            && RenewalDepartmentScopeService::isUserActive($soleUser)
            && RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($soleUser, (int) $locked->company_id, fresh: true);
    }
}
