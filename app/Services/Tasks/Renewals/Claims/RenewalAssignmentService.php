<?php

namespace App\Services\Tasks\Renewals\Claims;

use App\Enums\GeneralStatus;
use App\Enums\TaskStatus;
use App\Models\Employee;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Operations\OperationsAuditService;
use App\Services\Tasks\Renewals\Access\RenewalActionPolicyService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RenewalAssignmentService
{
    /** @var list<array{request_id: int, company_id: int, auto_assigned: bool}> */
    private static array $assignmentContextStack = [];

    /**
     * Read-only accessor consumed by TaskAssignmentObserver to authorize renewal assignments.
     *
     * @return array{request_id: int, company_id: int, auto_assigned: bool}|null
     */
    public static function activeAssignmentContext(): ?array
    {
        if (self::$assignmentContextStack === []) {
            return null;
        }

        return self::$assignmentContextStack[count(self::$assignmentContextStack) - 1];
    }

    /**
     * Atomically claim an available document renewal request and create
     * one dedicated TaskAssignment with one TaskAssignmentItem.
     *
     * @return array{request: UnifiedDeficiencyTask, item: TaskAssignmentItem, already_claimed_by_user: bool}
     */
    public static function claim(User $user, UnifiedDeficiencyTask $request): array
    {
        return DB::transaction(function () use ($user, $request): array {
            $locked = UnifiedDeficiencyTask::query()
                ->lockForUpdate()
                ->findOrFail($request->getKey());

            if (! $locked->isDocumentRenewal()) {
                throw ValidationException::withMessages([
                    'request' => __('document_renewals.errors.invalid_request_type'),
                ]);
            }

            $employee = $user->employee;

            // Idempotent re-claim by the same assignee
            if (
                $employee instanceof Employee
                && (int) $locked->responsible_employee_id === (int) $employee->id
                && in_array($locked->status, [
                    UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
                    UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
                    UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
                    UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
                ], true)
            ) {
                $existingItem = TaskAssignmentItem::query()
                    ->where('renewal_request_id', $locked->id)
                    ->firstOrFail();

                return [
                    'request' => $locked,
                    'item' => $existingItem,
                    'already_claimed_by_user' => true,
                ];
            }

            if ($locked->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE || $locked->responsible_employee_id !== null) {
                throw ValidationException::withMessages([
                    'request' => __('document_renewals.errors.already_claimed_or_closed'),
                ]);
            }

            if (! RenewalActionPolicyService::canClaim($user, $locked)) {
                throw new AuthorizationException(__('document_renewals.errors.not_eligible_to_claim'));
            }

            self::assertSourceConsistent($locked);

            return self::assignLockedRequest($locked, $employee, $user, autoAssigned: false);
        }, 3);
    }

    /**
     * @internal Restricted strictly to RenewalClaimEvaluationService sole-candidate auto-assignment.
     * Enforces direct caller identity, active transaction, and V2 available/unassigned invariants
     * before delegating to private assignLockedRequest(..., autoAssigned: true).
     *
     * @return array{request: UnifiedDeficiencyTask, item: TaskAssignmentItem, already_claimed_by_user: bool}
     */
    public static function assignSoleCandidateToLockedV2Request(
        UnifiedDeficiencyTask $locked,
        Employee $soleEmployee,
    ): array {
        self::assertDirectCaller(RenewalClaimEvaluationService::class);

        if (DB::transactionLevel() <= 0) {
            throw new \LogicException('Sole-candidate auto-assignment requires an active database transaction.');
        }

        if (
            ! $locked->exists
            || ! $locked->isDocumentRenewal()
            || ! $locked->isRenewalV2()
            || $locked->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE
            || $locked->responsible_employee_id !== null
        ) {
            throw new \LogicException('Sole-candidate auto-assignment requires an available unassigned V2 renewal request.');
        }

        if (! $soleEmployee->exists || $soleEmployee->status !== GeneralStatus::ACTIVE) {
            throw new \LogicException('Sole-candidate auto-assignment requires an active employee record.');
        }

        return self::assignLockedRequest($locked, $soleEmployee, null, autoAssigned: true);
    }

    /**
     * @internal Restricted strictly to RenewalReassignmentService trusted TaskAssignment creation.
     * Enforces direct caller identity, active transaction, valid in-flight renewal request state,
     * matching locked item ownership, and distinct target employee before invoking private
     * withTrustedAssignmentContext().
     */
    public static function createReassignmentTaskAssignment(
        UnifiedDeficiencyTask $locked,
        TaskAssignmentItem $lockedItem,
        Employee $targetEmployee,
        User $actor,
        ?TaskAssignment $oldAssignment,
    ): TaskAssignment {
        self::assertDirectCaller(RenewalReassignmentService::class);

        if (DB::transactionLevel() <= 0) {
            throw new \LogicException('Renewal reassignment requires an active database transaction.');
        }

        if (
            ! $locked->exists
            || ! $locked->isDocumentRenewal()
            || $locked->responsible_employee_id === null
            || ! in_array($locked->status, [
                UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
                UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
                UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
                UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
            ], true)
        ) {
            throw new \LogicException('Renewal reassignment requires an active claimed renewal request.');
        }

        if (! $lockedItem->exists || (int) $lockedItem->renewal_request_id !== (int) $locked->id) {
            throw new \LogicException('Renewal reassignment requires the matching locked TaskAssignmentItem.');
        }

        if (! $targetEmployee->exists || (int) $locked->responsible_employee_id === (int) $targetEmployee->id) {
            throw new \LogicException('Renewal reassignment requires a distinct persisted target employee.');
        }

        return self::withTrustedAssignmentContext(
            [
                'request_id' => (int) $locked->id,
                'company_id' => (int) $locked->company_id,
                'auto_assigned' => false,
            ],
            fn (): TaskAssignment => TaskAssignment::query()->create([
                'assignment_date' => Carbon::now(config('app.timezone'))->toDateString(),
                'employee_id' => $targetEmployee->id,
                'from_date' => $oldAssignment?->from_date,
                'to_date' => $oldAssignment?->to_date,
                'created_by' => $actor->id,
                'notes' => $locked->title,
                'metadata' => [
                    'source' => 'document_renewal',
                    'renewal_request_id' => $locked->id,
                    'company_id' => $locked->company_id,
                    'reassigned_from_assignment_id' => $oldAssignment?->id,
                ],
            ]),
        );
    }

    public static function assertSourceConsistent(UnifiedDeficiencyTask $locked): void
    {
        $documentType = (string) ($locked->metadata['document_type'] ?? '');
        $expectedExpiry = (string) ($locked->metadata['cycle_expiry_date'] ?? '');

        $source = $locked->taskable;
        if (! $source) {
            throw ValidationException::withMessages([
                'request' => __('document_renewals.errors.source_missing'),
            ]);
        }

        if (! RenewalDocumentRegistry::isSourceActiveForCompany($documentType, $source, (int) $locked->company_id)) {
            throw ValidationException::withMessages([
                'request' => __('document_renewals.errors.source_company_or_status_changed'),
            ]);
        }

        $currentExpiry = RenewalDocumentRegistry::extractExpiryDate($documentType, $source);
        if ($currentExpiry !== $expectedExpiry) {
            throw ValidationException::withMessages([
                'request' => __('document_renewals.errors.source_expiry_changed'),
            ]);
        }
    }

    /**
     * Enforce package-private caller boundary so trusted assignment writers cannot be invoked
     * independently of their verified business flows (zero extra SQL queries).
     *
     * @param  class-string  $allowedCallerClass
     */
    private static function assertDirectCaller(string $allowedCallerClass): void
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        $callerClass = $trace[2]['class'] ?? null;

        if ($callerClass !== $allowedCallerClass) {
            throw new \LogicException(sprintf(
                'Restricted internal renewal assignment method may only be called by %s.',
                $allowedCallerClass
            ));
        }
    }

    /**
     * @param  array{request_id: int, company_id: int, auto_assigned: bool}  $context
     */
    private static function withTrustedAssignmentContext(array $context, callable $callback): mixed
    {
        self::$assignmentContextStack[] = $context;

        try {
            return TaskAssignment::withoutRenewalGuard($callback);
        } finally {
            array_pop(self::$assignmentContextStack);
        }
    }

    /**
     * Shared atomic assignment creation used by both manual claim and sole-candidate auto-assign.
     *
     * @return array{request: UnifiedDeficiencyTask, item: TaskAssignmentItem, already_claimed_by_user: bool}
     */
    private static function assignLockedRequest(
        UnifiedDeficiencyTask $locked,
        Employee $employee,
        ?User $actorUser,
        bool $autoAssigned,
    ): array {
        $documentType = (string) ($locked->metadata['document_type'] ?? '');
        $expectedExpiry = (string) ($locked->metadata['cycle_expiry_date'] ?? '');

        $systemTask = RenewalDocumentRegistry::ensureSystemTask($documentType);

        $snapshot = is_array($locked->metadata['settings_snapshot'] ?? null)
            ? $locked->metadata['settings_snapshot']
            : RenewalDocumentRegistry::settingsSnapshot();

        $deadlineDays = max(1, (int) ($snapshot['deadline_days'] ?? RenewalDocumentRegistry::deadlineDays()));
        $weight = max(0.01, round((float) ($snapshot['task_weight'] ?? RenewalDocumentRegistry::taskWeight()), 2));

        $claimedAt = Carbon::now(config('app.timezone'));
        $dueDate = $claimedAt->copy()->addDays($deadlineDays)->toDateString();

        $assignment = self::createClaimTaskAssignment($locked, $employee, $actorUser, $claimedAt, $dueDate, $autoAssigned);
        $item = self::createClaimTaskAssignmentItem($locked, $assignment, $systemTask->id, $weight, $dueDate, $snapshot, $documentType, $expectedExpiry, $autoAssigned);

        $meta = is_array($locked->metadata) ? $locked->metadata : [];
        $meta['claimed_at'] = $claimedAt->toIso8601String();
        $meta['claimed_by_user_id'] = $autoAssigned ? null : $actorUser?->id;
        $meta['assignment_mode'] = $autoAssigned ? 'auto_sole_candidate' : 'manual_claim';
        $meta['task_assignment_id'] = $assignment->id;
        $meta['task_assignment_item_id'] = $item->id;
        $meta['unassignable'] = false;
        if ($autoAssigned) {
            $meta['eligible_claimants_count'] = 1;
        }
        unset($meta['source_conflict'], $meta['source_conflict_reason']);

        $locked->update([
            'responsible_employee_id' => $employee->id,
            'assigned_by_user_id' => $autoAssigned ? null : $actorUser?->id,
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            'due_date' => $dueDate,
            'metadata' => $meta,
        ]);

        OperationsAuditService::record(
            companyId: (int) $locked->company_id,
            transactionId: null,
            actionType: $autoAssigned ? 'document_renewal_auto_assigned' : 'document_renewal_claimed',
            oldStatus: UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            newStatus: UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            payload: [
                'renewal_request_id' => $locked->id,
                'task_assignment_id' => $assignment->id,
                'task_assignment_item_id' => $item->id,
                'employee_id' => $employee->id,
                'due_date' => $dueDate,
                'assignment_mode' => $meta['assignment_mode'],
            ],
            userId: $autoAssigned ? null : $actorUser?->id,
        );

        DB::afterCommit(function () use ($locked, $autoAssigned): void {
            if ($autoAssigned) {
                DocumentRenewalNotificationService::notifyAutoAssigned($locked);
            } else {
                DocumentRenewalNotificationService::notifyClaimed($locked);
            }
        });

        return [
            'request' => $locked->fresh(),
            'item' => $item->fresh(),
            'already_claimed_by_user' => false,
        ];
    }

    private static function createClaimTaskAssignment(
        UnifiedDeficiencyTask $locked,
        Employee $employee,
        ?User $actorUser,
        Carbon $claimedAt,
        string $dueDate,
        bool $autoAssigned,
    ): TaskAssignment {
        return self::withTrustedAssignmentContext(
            [
                'request_id' => (int) $locked->id,
                'company_id' => (int) $locked->company_id,
                'auto_assigned' => $autoAssigned,
            ],
            fn (): TaskAssignment => TaskAssignment::query()->create([
                'assignment_date' => $claimedAt->toDateString(),
                'employee_id' => $employee->id,
                'from_date' => $claimedAt->toDateString(),
                'to_date' => $dueDate,
                'created_by' => $autoAssigned ? null : $actorUser?->id,
                'notes' => $locked->title,
                'metadata' => [
                    'source' => 'document_renewal',
                    'renewal_request_id' => $locked->id,
                    'company_id' => $locked->company_id,
                    'assignment_mode' => $autoAssigned ? 'auto_sole_candidate' : 'manual_claim',
                ],
            ]),
        );
    }

    private static function createClaimTaskAssignmentItem(
        UnifiedDeficiencyTask $locked,
        TaskAssignment $assignment,
        int $systemTaskId,
        float $weight,
        string $dueDate,
        array $snapshot,
        string $documentType,
        string $expectedExpiry,
        bool $autoAssigned,
    ): TaskAssignmentItem {
        return TaskAssignmentItem::withoutReviewGuard(fn (): TaskAssignmentItem => TaskAssignmentItem::query()->create([
            'task_assignment_id' => $assignment->id,
            'task_id' => $systemTaskId,
            'renewal_request_id' => $locked->id,
            'company_id' => $locked->company_id,
            'status' => TaskStatus::IN_PROGRESS,
            'requires_review' => true,
            'weight' => $weight,
            'score' => 0.00,
            'due_date' => $dueDate,
            'original_due_date' => $dueDate,
            'notes' => $locked->description,
            'metadata' => [
                'document_type' => $documentType,
                'cycle_expiry_date' => $expectedExpiry,
                'source_label' => $locked->metadata['source_label'] ?? null,
                'settings_snapshot' => $snapshot,
                'assignment_mode' => $autoAssigned ? 'auto_sole_candidate' : 'manual_claim',
            ],
        ]));
    }
}
