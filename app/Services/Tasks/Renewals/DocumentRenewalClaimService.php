<?php

namespace App\Services\Tasks\Renewals;

use App\Enums\TaskStatus;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\TaskAssignmentItemReview;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Operations\OperationsAuditService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DocumentRenewalClaimService
{
    /** @var list<array{request_id: int, company_id: int, auto_assigned: bool}> */
    private static array $assignmentContextStack = [];

    /**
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

            if (! DocumentRenewalAccessService::canClaim($user, $locked)) {
                throw new AuthorizationException(__('document_renewals.errors.not_eligible_to_claim'));
            }

            self::assertSourceConsistent($locked);

            return self::assignLockedRequest($locked, $employee, $user, autoAssigned: false);
        }, 3);
    }

    /**
     * Atomically assign a newly created v2 request inside the creator transaction
     * when exactly one eligible claimant exists. Always re-verifies live claimants
     * under current read before assigning.
     *
     * @return array{outcome: string, eligible_count: int, request: UnifiedDeficiencyTask, item: ?TaskAssignmentItem}
     */
    public static function assignCreatedRequestToSoleCandidate(UnifiedDeficiencyTask $lockedRequest, ?Employee $soleEmployee = null): array
    {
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
            $claimants = DocumentRenewalAccessService::eligibleClaimantsForCompany((int) $locked->company_id, currentRead: true);
            $count = $claimants->count();
            $meta = is_array($locked->metadata) ? $locked->metadata : [];

            // Always verify source document consistency regardless of candidate count (0 / 1 / 2+)
            // before clearing any existing source_conflict, auto-assigning, or sending claim invitations.
            try {
                self::assertSourceConsistent($locked);
            } catch (ValidationException $e) {
                $reason = $e->validator->errors()->first();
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

            if ($count === 0) {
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

            if ($count > 1) {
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

            /** @var Employee $soleEmployee */
            $soleEmployee = $claimants->first();

            // Defensive live re-verification immediately before creating the assignment
            $confirmed = DocumentRenewalAccessService::eligibleClaimantsForCompany((int) $locked->company_id, currentRead: true);
            $soleUser = $soleEmployee->user;
            $stillSoleAndEligible = $confirmed->count() === 1
                && (int) $confirmed->first()->id === (int) $soleEmployee->id
                && $soleUser instanceof User
                && DocumentRenewalAccessService::isUserActive($soleUser)
                && DocumentRenewalAccessService::isActiveOwnerOrLayer3Supervisor($soleUser, (int) $locked->company_id, fresh: true);

            if (! $stillSoleAndEligible) {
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

            $assigned = self::assignLockedRequest($locked, $soleEmployee, null, autoAssigned: true);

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
     * Dedicated renewal reassignment that preserves the single TaskAssignmentItem,
     * UnifiedDeficiencyTask, Invoice, due_date, and settings snapshot.
     */
    public static function reassign(
        User $actor,
        UnifiedDeficiencyTask $request,
        Employee $targetEmployee,
        string $reason,
    ): TaskAssignmentItem {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => __('document_renewals.errors.reassignment_reason_required'),
            ]);
        }

        return DB::transaction(function () use ($actor, $request, $targetEmployee, $cleanReason): TaskAssignmentItem {
            $locked = UnifiedDeficiencyTask::query()
                ->lockForUpdate()
                ->findOrFail($request->getKey());

            if (! DocumentRenewalAccessService::canReassign($actor, $locked)) {
                throw new AuthorizationException(__('document_renewals.errors.cannot_reassign'));
            }

            $item = TaskAssignmentItem::query()
                ->where('renewal_request_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if (! $item) {
                throw ValidationException::withMessages([
                    'request' => __('document_renewals.errors.not_claimed_yet'),
                ]);
            }

            if ((int) $locked->responsible_employee_id === (int) $targetEmployee->id) {
                throw ValidationException::withMessages([
                    'target_employee_id' => __('document_renewals.errors.reassign_same_employee'),
                ]);
            }

            if (! EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($targetEmployee)) {
                throw ValidationException::withMessages([
                    'target_employee_id' => __('tasks.validation.saudi_only'),
                ]);
            }

            if (! DocumentRenewalAccessService::canBeAssignedAsTarget($targetEmployee, $locked)) {
                throw ValidationException::withMessages([
                    'target_employee_id' => $locked->isRenewalV2()
                        ? __('document_renewals.errors.target_not_eligible_v2')
                        : __('document_renewals.errors.target_missing_renewal_permission'),
                ]);
            }

            $oldAssignment = $item->taskAssignment;
            $oldEmployeeId = $locked->responsible_employee_id;
            $oldStatus = (string) $locked->status;

            $newAssignment = self::withTrustedAssignmentContext(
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

            $wasPendingReview = in_array($oldStatus, [
                UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
                UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
            ], true);

            if ($wasPendingReview) {
                if ($locked->isRenewalV2()) {
                    DocumentRenewalApprovalService::releaseTreasuryReservation($locked);
                }

                TaskAssignmentItemReview::query()
                    ->where('task_assignment_item_id', $item->id)
                    ->where('decision', TaskAssignmentItemReview::DECISION_PENDING)
                    ->lockForUpdate()
                    ->update([
                        'decision' => TaskAssignmentItemReview::DECISION_RETURNED,
                        'decided_by' => $actor->id,
                        'decided_at' => now(),
                        'return_category' => TaskAssignmentItemReview::RETURN_SCOPE_CHANGE,
                        'decision_reason' => $cleanReason,
                    ]);

                $invoiceId = (int) ($locked->metadata['invoice_id'] ?? 0);
                if ($invoiceId > 0) {
                    $invoice = Invoice::query()->lockForUpdate()->find($invoiceId);
                    if ($invoice instanceof Invoice && $invoice->isRenewalExpense()) {
                        $invoiceMeta = is_array($invoice->metadata) ? $invoice->metadata : [];
                        $invoiceMeta['renewal_workflow_status'] = 'draft';
                        unset($invoiceMeta['treasury_approved_at'], $invoiceMeta['treasury_approved_by_user_id']);
                        $invoice->update(['metadata' => $invoiceMeta]);
                    }
                }
            }

            TaskAssignmentItem::withoutReviewGuard(function () use ($item, $newAssignment, $wasPendingReview): void {
                $updates = [
                    'task_assignment_id' => $newAssignment->id,
                ];
                if ($wasPendingReview) {
                    $updates['status'] = TaskStatus::IN_PROGRESS;
                }
                $item->update($updates);
            });

            $meta = is_array($locked->metadata) ? $locked->metadata : [];
            $history = is_array($meta['reassignment_history'] ?? null) ? $meta['reassignment_history'] : [];
            $history[] = [
                'from_employee_id' => $oldEmployeeId,
                'to_employee_id' => $targetEmployee->id,
                'reason' => $cleanReason,
                'by_user_id' => $actor->id,
                'at' => now()->toIso8601String(),
            ];
            $meta['reassignment_history'] = $history;
            $meta['task_assignment_id'] = $newAssignment->id;

            if ($wasPendingReview) {
                unset(
                    $meta['treasury_approved_at'],
                    $meta['treasury_approved_by_user_id'],
                    $meta['treasury_approved_version'],
                    $meta['treasury_note'],
                    $meta['manager_user_id'],
                    $meta['manager_employee_id'],
                    $meta['manager_department_id'],
                    $meta['manager_root_department_id'],
                    $meta['assignee_department_id'],
                    $meta['manager_path_ids'],
                    $meta['manager_blocker_reason'],
                    $meta['reserved_treasury_transaction_id'],
                    $meta['treasury_reviewer_department_id'],
                );
            }

            $requestUpdates = [
                'responsible_employee_id' => $targetEmployee->id,
                'metadata' => $meta,
            ];
            if ($wasPendingReview) {
                $requestUpdates['status'] = UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED;
            }

            $locked->update($requestUpdates);

            $oldAssignment?->fresh()?->recalculateTotals();
            $newAssignment->fresh()?->recalculateTotals();

            OperationsAuditService::record(
                companyId: (int) $locked->company_id,
                transactionId: null,
                actionType: 'document_renewal_reassigned',
                oldStatus: "employee:{$oldEmployeeId}",
                newStatus: "employee:{$targetEmployee->id}",
                payload: [
                    'renewal_request_id' => $locked->id,
                    'task_assignment_item_id' => $item->id,
                    'old_assignment_id' => $oldAssignment?->id,
                    'new_assignment_id' => $newAssignment->id,
                    'reset_pending_review' => $wasPendingReview,
                    'reason' => $cleanReason,
                ],
                userId: $actor->id,
            );

            $reassignmentIndex = count($history);
            DB::afterCommit(function () use ($locked, $targetEmployee, $cleanReason, $reassignmentIndex): void {
                DocumentRenewalNotificationService::notifyReassigned($locked, $targetEmployee, $cleanReason, $reassignmentIndex);
            });

            return $item->fresh();
        }, 3);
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

        $assignment = self::withTrustedAssignmentContext(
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

        $item = TaskAssignmentItem::withoutReviewGuard(fn (): TaskAssignmentItem => TaskAssignmentItem::query()->create([
            'task_assignment_id' => $assignment->id,
            'task_id' => $systemTask->id,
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
}
