<?php

namespace App\Services\Tasks\Renewals\Approval;

use App\Enums\TaskStatus;
use App\Models\Invoice;
use App\Models\TaskAssignmentItem;
use App\Models\TaskAssignmentItemReview;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Operations\OperationsAuditService;
use App\Services\Tasks\Renewals\Access\RenewalManagerResolver;
use App\Services\Tasks\Renewals\Access\RenewalTreasuryAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RenewalFinalizationService
{
    /**
     * V2 Stage 3 — Final Layer 1 administration manager approval.
     * Re-verifies live manager route & eligibility under lock (without requiring the 9 renewal permissions),
     * then atomically settles treasury (if with_fee), updates source expiry, closes request + item, and scores.
     */
    public static function approveByManager(
        User $manager,
        UnifiedDeficiencyTask $request,
        int $expectedVersion,
        ?string $note = null,
    ): UnifiedDeficiencyTask {
        $cleanNote = filled($note) ? trim((string) $note) : null;

        return DB::transaction(function () use ($manager, $request, $expectedVersion, $cleanNote): UnifiedDeficiencyTask {
            $locked = UnifiedDeficiencyTask::query()
                ->lockForUpdate()
                ->findOrFail($request->getKey());

            if (! $locked->isRenewalV2()) {
                throw ValidationException::withMessages([
                    'request' => __('document_renewals.errors.invalid_request_type'),
                ]);
            }

            if ($locked->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER) {
                throw ValidationException::withMessages([
                    'request' => __('document_renewals.errors.requires_treasury_review_first'),
                ]);
            }

            if (! RenewalManagerResolver::canApproveManager($manager, $locked, currentRead: true)) {
                throw new AuthorizationException(__('document_renewals.errors.cannot_review_manager'));
            }

            $meta = is_array($locked->metadata) ? $locked->metadata : [];
            $currentVersion = (int) ($meta['submission_version'] ?? 0);
            if ($currentVersion !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'version' => __('document_renewals.errors.stale_submission_version'),
                ]);
            }

            if (
                empty($meta['treasury_approved_at'])
                || (int) ($meta['treasury_approved_version'] ?? 0) !== $currentVersion
            ) {
                throw ValidationException::withMessages([
                    'request' => __('document_renewals.errors.requires_treasury_review_first'),
                ]);
            }

            if (! empty($meta['approved_at']) || ! empty($meta['treasury_transaction_id'])) {
                throw ValidationException::withMessages([
                    'request' => __('document_renewals.errors.already_approved'),
                ]);
            }

            return self::finalizeApprovedRenewal(
                approver: $manager,
                locked: $locked,
                meta: $meta,
                currentVersion: $currentVersion,
                cleanNote: $cleanNote,
                oldStatus: UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
                auditActionType: 'document_renewal_manager_approved',
            );
        }, 3);
    }

    /**
     * V1 final treasury approval: atomically posts/links treasury (only for with_fee),
     * updates the official source document expiry date, closes request + item,
     * and awards on-time or late score based on the accepted submission date.
     */
    public static function approve(
        User $reviewer,
        UnifiedDeficiencyTask $request,
        int $expectedVersion,
        ?string $note = null,
    ): UnifiedDeficiencyTask {
        $cleanNote = filled($note) ? trim((string) $note) : null;

        return DB::transaction(function () use ($reviewer, $request, $expectedVersion, $cleanNote): UnifiedDeficiencyTask {
            // Fixed lock order: Request -> Invoice -> TaskAssignmentItem -> Source -> TreasuryTransaction
            $locked = UnifiedDeficiencyTask::query()
                ->lockForUpdate()
                ->findOrFail($request->getKey());

            if (! RenewalTreasuryAccessService::canApproveTreasury($reviewer, $locked)) {
                throw new AuthorizationException(__('document_renewals.errors.cannot_review_treasury'));
            }

            // Safety guard: v2 renewal requests MUST NOT be deducted or closed directly
            // by treasury without final Layer 1 manager approval.
            if ($locked->isRenewalV2()) {
                throw ValidationException::withMessages([
                    'request' => __('document_renewals.errors.v2_requires_manager_approval'),
                ]);
            }

            $meta = is_array($locked->metadata) ? $locked->metadata : [];
            $currentVersion = (int) ($meta['submission_version'] ?? 0);
            if ($currentVersion !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'version' => __('document_renewals.errors.stale_submission_version'),
                ]);
            }

            if (! empty($meta['approved_at']) || ! empty($meta['treasury_transaction_id'])) {
                throw ValidationException::withMessages([
                    'request' => __('document_renewals.errors.already_approved'),
                ]);
            }

            return self::finalizeApprovedRenewal(
                approver: $reviewer,
                locked: $locked,
                meta: $meta,
                currentVersion: $currentVersion,
                cleanNote: $cleanNote,
                oldStatus: UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
                auditActionType: 'document_renewal_approved',
            );
        }, 3);
    }

    /**
     * Shared atomic finalization used by V1 treasury approval and V2 Layer 1 manager approval.
     * Executes strictly inside the caller's active DB::transaction.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function finalizeApprovedRenewal(
        User $approver,
        UnifiedDeficiencyTask $locked,
        array $meta,
        int $currentVersion,
        ?string $cleanNote,
        string $oldStatus,
        string $auditActionType,
    ): UnifiedDeficiencyTask {
        [$invoice, $item, $review] = self::lockFinalizationRecords($locked, $meta);

        $latestSubmission = is_array($meta['latest_submission'] ?? null) ? $meta['latest_submission'] : [];
        $feeMode = (string) ($latestSubmission['fee_mode'] ?? $meta['renewal_fee_mode'] ?? '');
        $newExpiryDate = (string) ($latestSubmission['new_expiry_date'] ?? $meta['proposed_new_expiry_date'] ?? '');
        $alreadyPaidTxId = filled($latestSubmission['already_paid_treasury_transaction_id'] ?? null)
            ? (int) $latestSubmission['already_paid_treasury_transaction_id']
            : null;
        $invoiceAmount = round((float) $invoice->total_amount, 2);

        RenewalApprovalSupport::assertFingerprintMatches(
            locked: $locked,
            meta: $meta,
            invoice: $invoice,
            version: $currentVersion,
            feeMode: $feeMode,
            amount: $invoiceAmount,
            newExpiryDate: $newExpiryDate,
            alreadyPaidTxId: $alreadyPaidTxId,
        );

        $documentType = (string) ($meta['document_type'] ?? '');
        $cycleExpiry = (string) ($meta['cycle_expiry_date'] ?? '');
        $source = RenewalApprovalSupport::lockAndVerifySource($locked, $documentType, $cycleExpiry);

        $now = now();

        // 1. Financial settlement step
        $treasuryTransaction = RenewalPaymentService::settleApprovedPayment(
            approver: $approver,
            locked: $locked,
            invoice: $invoice,
            context: [
                'meta' => $meta,
                'latest_submission' => $latestSubmission,
                'document_type' => $documentType,
                'fee_mode' => $feeMode,
                'invoice_amount' => $invoiceAmount,
                'already_paid_tx_id' => $alreadyPaidTxId,
                'current_version' => $currentVersion,
            ],
            now: $now,
        );

        // 2. Atomic source expiry date update (strictly whitelisted field only)
        RenewalApprovalSupport::applyNewExpiryToSource($documentType, $source, $newExpiryDate);

        // 3. Score calculation, review & item completion
        [$awardedScore, $isOnTime, $acceptedDate, $acceptedSubmittedAt] = self::calculateAwardedScore($item, $review, $meta);
        self::completeReviewAndItem($review, $item, $approver, $cleanNote, $awardedScore, $acceptedDate, $acceptedSubmittedAt, $now);

        // 4. Request completion & audit trail
        self::persistCompletedRequestAndAudit(
            locked: $locked,
            invoice: $invoice,
            approver: $approver,
            meta: $meta,
            treasuryTransaction: $treasuryTransaction,
            feeMode: $feeMode,
            invoiceAmount: $invoiceAmount,
            newExpiryDate: $newExpiryDate,
            awardedScore: $awardedScore,
            isOnTime: $isOnTime,
            cleanNote: $cleanNote,
            oldStatus: $oldStatus,
            auditActionType: $auditActionType,
            now: $now,
        );

        // 5. Post-commit notification
        DB::afterCommit(function () use ($locked, $awardedScore, $newExpiryDate): void {
            DocumentRenewalNotificationService::notifyAssigneeResult(
                request: $locked,
                eventKey: 'document_renewal_approved',
                title: __('document_renewals.notifications.approved_title'),
                message: __('document_renewals.notifications.approved_body', [
                    'title' => $locked->title,
                    'expiry' => $newExpiryDate,
                    'score' => number_format($awardedScore, 2),
                ]),
                icon: 'heroicon-o-check-circle',
                color: 'success',
            );
        });

        return $locked->fresh();
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{0: Invoice, 1: TaskAssignmentItem, 2: TaskAssignmentItemReview}
     */
    private static function lockFinalizationRecords(UnifiedDeficiencyTask $locked, array $meta): array
    {
        $invoice = Invoice::query()->lockForUpdate()->findOrFail((int) ($meta['invoice_id'] ?? 0));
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

    /**
     * @param  array<string, mixed>  $meta
     * @return array{0: float, 1: bool, 2: string, 3: Carbon}
     */
    private static function calculateAwardedScore(
        TaskAssignmentItem $item,
        TaskAssignmentItemReview $review,
        array $meta,
    ): array {
        $snapshot = is_array($meta['settings_snapshot'] ?? null)
            ? $meta['settings_snapshot']
            : RenewalDocumentRegistry::settingsSnapshot();

        $weight = (float) $item->weight;
        $latePct = (float) ($snapshot['late_completion_percentage'] ?? RenewalDocumentRegistry::lateCompletionPercentage());

        $acceptedSubmittedAt = $review->submitted_at->copy();
        $acceptedDate = $acceptedSubmittedAt->copy()->timezone(config('app.timezone'))->toDateString();
        $dueDateString = $item->due_date?->toDateString();

        $isOnTime = $dueDateString === null || $acceptedDate <= $dueDateString;
        $awardedScore = $isOnTime
            ? round($weight, 2)
            : round($weight * ($latePct / 100.0), 2);

        return [$awardedScore, $isOnTime, $acceptedDate, $acceptedSubmittedAt];
    }

    private static function completeReviewAndItem(
        TaskAssignmentItemReview $review,
        TaskAssignmentItem $item,
        User $approver,
        ?string $cleanNote,
        float $awardedScore,
        string $acceptedDate,
        Carbon $acceptedSubmittedAt,
        Carbon $now,
    ): void {
        $review->update([
            'decision' => TaskAssignmentItemReview::DECISION_APPROVED,
            'decided_by' => $approver->id,
            'decided_at' => $now,
            'decision_reason' => $cleanNote,
            'awarded_score' => $awardedScore,
        ]);

        TaskAssignmentItem::withoutReviewGuard(function () use ($item, $awardedScore, $acceptedDate, $acceptedSubmittedAt, $now, $approver): void {
            $item->update([
                'status' => TaskStatus::COMPLETED,
                'score' => $awardedScore,
                'completed_at' => $acceptedDate,
                'accepted_submission_at' => $acceptedSubmittedAt,
                'approved_at' => $now,
                'approved_by' => $approver->id,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function persistCompletedRequestAndAudit(
        UnifiedDeficiencyTask $locked,
        Invoice $invoice,
        User $approver,
        array $meta,
        ?TreasuryTransaction $treasuryTransaction,
        string $feeMode,
        float $invoiceAmount,
        string $newExpiryDate,
        float $awardedScore,
        bool $isOnTime,
        ?string $cleanNote,
        string $oldStatus,
        string $auditActionType,
        Carbon $now,
    ): void {
        $history = is_array($meta['submission_history'] ?? null) ? $meta['submission_history'] : [];
        if ($history !== []) {
            $lastIdx = count($history) - 1;
            $history[$lastIdx]['status'] = 'approved';
            $history[$lastIdx]['decided_by_user_id'] = $approver->id;
            $history[$lastIdx]['decided_at'] = $now->toIso8601String();
            $history[$lastIdx]['awarded_score'] = $awardedScore;
            $history[$lastIdx]['on_time'] = $isOnTime;
        }
        $meta['submission_history'] = $history;
        $meta['approved_by_user_id'] = $approver->id;
        $meta['approved_at'] = $now->toIso8601String();
        $meta['applied_expiry_date'] = $newExpiryDate;
        $meta['treasury_transaction_id'] = $treasuryTransaction?->id;
        $meta['awarded_score'] = $awardedScore;
        $meta['on_time'] = $isOnTime;
        unset($meta['reserved_treasury_transaction_id'], $meta['manager_blocker_reason']);

        $locked->update([
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
            'resolved_at' => $now,
            'resolved_by_user_id' => $approver->id,
            'resolution_notes' => $cleanNote,
            'metadata' => $meta,
        ]);

        OperationsAuditService::record(
            companyId: (int) $locked->company_id,
            transactionId: null,
            actionType: $auditActionType,
            oldStatus: $oldStatus,
            newStatus: UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
            payload: [
                'renewal_request_id' => $locked->id,
                'invoice_id' => $invoice->id,
                'fee_mode' => $feeMode,
                'amount' => $invoiceAmount,
                'treasury_transaction_id' => $treasuryTransaction?->id,
                'applied_expiry_date' => $newExpiryDate,
                'awarded_score' => $awardedScore,
                'on_time' => $isOnTime,
            ],
            userId: $approver->id,
        );
    }
}
