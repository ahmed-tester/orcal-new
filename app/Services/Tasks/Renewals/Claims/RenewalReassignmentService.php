<?php

namespace App\Services\Tasks\Renewals\Claims;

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
use App\Services\Tasks\Renewals\Access\RenewalActionPolicyService;
use App\Services\Tasks\Renewals\Access\RenewalClaimantResolver;
use App\Services\Tasks\Renewals\Approval\RenewalPaymentService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RenewalReassignmentService
{
    /**
     * Dedicated renewal reassignment that preserves the single TaskAssignmentItem,
     * UnifiedDeficiencyTask, Invoice, due_date, and settings snapshot.
     *
     * Lock acquisition order when reassigning from pending review:
     * 1. UnifiedDeficiencyTask (lockForUpdate)
     * 2. TaskAssignmentItem (lockForUpdate)
     * 3. TreasuryTransaction (lockForUpdate via RenewalPaymentService::releaseTreasuryReservation for V2)
     * 4. TaskAssignmentItemReview (lockForUpdate)
     * 5. Invoice (lockForUpdate)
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
            // Lock 1: UnifiedDeficiencyTask
            $locked = UnifiedDeficiencyTask::query()
                ->lockForUpdate()
                ->findOrFail($request->getKey());

            if (! RenewalActionPolicyService::canReassign($actor, $locked)) {
                throw new AuthorizationException(__('document_renewals.errors.cannot_reassign'));
            }

            // Lock 2: TaskAssignmentItem
            $item = TaskAssignmentItem::query()
                ->where('renewal_request_id', $locked->id)
                ->lockForUpdate()
                ->first();

            $item = self::assertReassignmentEligible($locked, $item, $targetEmployee);

            $oldAssignment = $item->taskAssignment;
            $oldEmployeeId = $locked->responsible_employee_id;
            $oldStatus = (string) $locked->status;

            $newAssignment = RenewalAssignmentService::createReassignmentTaskAssignment(
                locked: $locked,
                lockedItem: $item,
                targetEmployee: $targetEmployee,
                actor: $actor,
                oldAssignment: $oldAssignment,
            );

            $wasPendingReview = in_array($oldStatus, [
                UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
                UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
            ], true);

            if ($wasPendingReview) {
                self::resetPendingReviewState($locked, $item, $actor, $cleanReason);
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

            $reassignmentIndex = self::persistReassignedRequestMetadata(
                locked: $locked,
                targetEmployee: $targetEmployee,
                actor: $actor,
                newAssignment: $newAssignment,
                oldEmployeeId: $oldEmployeeId !== null ? (int) $oldEmployeeId : null,
                cleanReason: $cleanReason,
                wasPendingReview: $wasPendingReview,
            );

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

            DB::afterCommit(function () use ($locked, $targetEmployee, $cleanReason, $reassignmentIndex): void {
                DocumentRenewalNotificationService::notifyReassigned($locked, $targetEmployee, $cleanReason, $reassignmentIndex);
            });

            return $item->fresh();
        }, 3);
    }

    private static function assertReassignmentEligible(
        UnifiedDeficiencyTask $locked,
        ?TaskAssignmentItem $item,
        Employee $targetEmployee,
    ): TaskAssignmentItem {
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

        if (! RenewalClaimantResolver::canBeAssignedAsTarget($targetEmployee, $locked)) {
            throw ValidationException::withMessages([
                'target_employee_id' => $locked->isRenewalV2()
                    ? __('document_renewals.errors.target_not_eligible_v2')
                    : __('document_renewals.errors.target_missing_renewal_permission'),
            ]);
        }

        return $item;
    }

    /**
     * Release V2 treasury reservation (Lock 3), return pending reviews (Lock 4),
     * and reset renewal invoice workflow metadata to draft (Lock 5).
     */
    private static function resetPendingReviewState(
        UnifiedDeficiencyTask $locked,
        TaskAssignmentItem $item,
        User $actor,
        string $cleanReason,
    ): void {
        // Lock 3: TreasuryTransaction (when V2 reservation exists)
        if ($locked->isRenewalV2()) {
            RenewalPaymentService::releaseTreasuryReservation($locked);
        }

        // Lock 4: TaskAssignmentItemReview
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

        // Lock 5: Invoice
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

    private static function persistReassignedRequestMetadata(
        UnifiedDeficiencyTask $locked,
        Employee $targetEmployee,
        User $actor,
        TaskAssignment $newAssignment,
        ?int $oldEmployeeId,
        string $cleanReason,
        bool $wasPendingReview,
    ): int {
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

        return count($history);
    }
}
