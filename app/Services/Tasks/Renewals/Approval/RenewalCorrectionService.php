<?php

namespace App\Services\Tasks\Renewals\Approval;

use App\Enums\TaskStatus;
use App\Models\Invoice;
use App\Models\TaskAssignmentItem;
use App\Models\TaskAssignmentItemReview;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Operations\OperationsAuditService;
use App\Services\Tasks\Renewals\Access\RenewalManagerResolver;
use App\Services\Tasks\Renewals\Access\RenewalTreasuryAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RenewalCorrectionService
{
    /**
     * Return a submitted renewal request for correction with mandatory reason.
     * Supports V1 (treasury), V2 (treasury at pending_treasury), and V2 (Layer 1 manager at pending_manager).
     * Does NOT deduct treasury, update source date, reset due_date, or award score.
     */
    public static function returnForCorrection(
        User $reviewer,
        UnifiedDeficiencyTask $request,
        string $reason,
        int $expectedVersion,
    ): UnifiedDeficiencyTask {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => __('document_renewals.errors.return_reason_required'),
            ]);
        }

        return DB::transaction(function () use ($reviewer, $request, $cleanReason, $expectedVersion): UnifiedDeficiencyTask {
            $locked = UnifiedDeficiencyTask::query()
                ->lockForUpdate()
                ->findOrFail($request->getKey());

            $oldStatus = (string) $locked->status;
            $returnedStage = self::authorizeReturnStage($reviewer, $locked, $oldStatus);

            $currentVersion = (int) ($locked->metadata['submission_version'] ?? 0);
            if ($currentVersion !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'version' => __('document_renewals.errors.stale_submission_version'),
                ]);
            }

            [$invoice, $item, $review] = self::lockCorrectionRecords($locked);

            // Release any reserved previous payment on V2 requests so it can be reselected or used elsewhere
            if ($locked->isRenewalV2()) {
                RenewalPaymentService::releaseTreasuryReservation($locked);
            }

            $now = now();
            self::markReviewAndItemReturned($review, $item, $reviewer, $cleanReason, $now);
            self::persistReturnedInvoiceRequestAndAudit($locked, $invoice, $reviewer, $oldStatus, $returnedStage, $currentVersion, $cleanReason, $now);

            DB::afterCommit(function () use ($locked, $cleanReason, $returnedStage): void {
                $bodyKey = $returnedStage === 'manager'
                    ? 'document_renewals.notifications.returned_by_manager_body'
                    : 'document_renewals.notifications.returned_body';

                DocumentRenewalNotificationService::notifyAssigneeResult(
                    request: $locked,
                    eventKey: 'document_renewal_returned',
                    title: __('document_renewals.notifications.returned_title'),
                    message: __($bodyKey, [
                        'title' => $locked->title,
                        'reason' => $cleanReason,
                    ]),
                    icon: 'heroicon-o-arrow-uturn-left',
                    color: 'warning',
                );
            });

            return $locked->fresh();
        }, 3);
    }

    private static function authorizeReturnStage(User $reviewer, UnifiedDeficiencyTask $locked, string $oldStatus): string
    {
        if ($locked->isRenewalV2() && $oldStatus === UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER) {
            if (! RenewalManagerResolver::canApproveManager($reviewer, $locked, currentRead: true)) {
                throw new AuthorizationException(__('document_renewals.errors.cannot_review_manager'));
            }

            return 'manager';
        }

        if (! RenewalTreasuryAccessService::canApproveTreasury($reviewer, $locked)) {
            throw new AuthorizationException(__('document_renewals.errors.cannot_review_treasury'));
        }

        return 'treasury';
    }

    /**
     * @return array{0: Invoice, 1: TaskAssignmentItem, 2: TaskAssignmentItemReview}
     */
    private static function lockCorrectionRecords(UnifiedDeficiencyTask $locked): array
    {
        $invoice = Invoice::query()->lockForUpdate()->findOrFail((int) ($locked->metadata['invoice_id'] ?? 0));
        $item = TaskAssignmentItem::query()
            ->where('renewal_request_id', $locked->id)
            ->lockForUpdate()
            ->firstOrFail();

        $review = TaskAssignmentItemReview::query()
            ->where('task_assignment_item_id', $item->id)
            ->where('decision', TaskAssignmentItemReview::DECISION_PENDING)
            ->orderByDesc('attempt_number')
            ->lockForUpdate()
            ->firstOrFail();

        return [$invoice, $item, $review];
    }

    private static function markReviewAndItemReturned(
        TaskAssignmentItemReview $review,
        TaskAssignmentItem $item,
        User $reviewer,
        string $cleanReason,
        Carbon $now,
    ): void {
        $review->update([
            'decision' => TaskAssignmentItemReview::DECISION_RETURNED,
            'decided_by' => $reviewer->id,
            'decided_at' => $now,
            'return_category' => TaskAssignmentItemReview::RETURN_EXECUTION_DEFECT,
            'decision_reason' => $cleanReason,
        ]);

        TaskAssignmentItem::withoutReviewGuard(function () use ($item, $cleanReason): void {
            $item->update([
                'status' => TaskStatus::RETURNED_FOR_REVISION,
                'latest_return_reason' => $cleanReason,
                'returned_count' => (int) $item->returned_count + 1,
                'defect_return_count' => (int) $item->defect_return_count + 1,
            ]);
        });
    }

    private static function persistReturnedInvoiceRequestAndAudit(
        UnifiedDeficiencyTask $locked,
        Invoice $invoice,
        User $reviewer,
        string $oldStatus,
        string $returnedStage,
        int $currentVersion,
        string $cleanReason,
        Carbon $now,
    ): void {
        $invoiceMeta = is_array($invoice->metadata) ? $invoice->metadata : [];
        $invoiceMeta['renewal_workflow_status'] = 'returned';
        $invoiceMeta['latest_return_reason'] = $cleanReason;
        unset($invoiceMeta['treasury_approved_at'], $invoiceMeta['treasury_approved_by_user_id']);
        $invoice->update(['metadata' => $invoiceMeta]);

        $meta = is_array($locked->metadata) ? $locked->metadata : [];
        $history = is_array($meta['submission_history'] ?? null) ? $meta['submission_history'] : [];
        if ($history !== []) {
            $lastIdx = count($history) - 1;
            $history[$lastIdx]['status'] = 'returned';
            $history[$lastIdx]['returned_by_stage'] = $returnedStage;
            $history[$lastIdx]['return_reason'] = $cleanReason;
            $history[$lastIdx]['decided_by_user_id'] = $reviewer->id;
            $history[$lastIdx]['decided_at'] = $now->toIso8601String();
        }

        $meta['submission_history'] = $history;
        $meta['latest_return_reason'] = $cleanReason;
        $meta['latest_return_stage'] = $returnedStage;
        unset(
            $meta['reserved_treasury_transaction_id'],
            $meta['treasury_approved_at'],
            $meta['treasury_approved_by_user_id'],
            $meta['treasury_approved_version'],
            $meta['treasury_note'],
            $meta['assignee_department_id'],
            $meta['manager_root_department_id'],
            $meta['manager_path_ids'],
            $meta['manager_user_id'],
            $meta['manager_employee_id'],
            $meta['manager_blocker_reason'],
        );

        $locked->update([
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
            'metadata' => $meta,
        ]);

        OperationsAuditService::record(
            companyId: (int) $locked->company_id,
            transactionId: null,
            actionType: $returnedStage === 'manager' ? 'document_renewal_returned_by_manager' : 'document_renewal_returned',
            oldStatus: $oldStatus,
            newStatus: UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
            payload: [
                'renewal_request_id' => $locked->id,
                'version' => $currentVersion,
                'stage' => $returnedStage,
                'reason' => $cleanReason,
            ],
            userId: $reviewer->id,
        );
    }
}
