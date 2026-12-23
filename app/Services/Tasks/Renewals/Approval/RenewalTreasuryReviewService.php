<?php

namespace App\Services\Tasks\Renewals\Approval;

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

class RenewalTreasuryReviewService
{
    /**
     * V2 Stage 2 — Treasury review approval WITHOUT disbursement, source mutation, or closing.
     * Moves request to pending_manager and records the treasury decision + Layer 1 route snapshot.
     */
    public static function approveTreasuryReview(
        User $reviewer,
        UnifiedDeficiencyTask $request,
        int $expectedVersion,
        ?string $note = null,
    ): UnifiedDeficiencyTask {
        $cleanNote = filled($note) ? trim((string) $note) : null;

        return DB::transaction(function () use ($reviewer, $request, $expectedVersion, $cleanNote): UnifiedDeficiencyTask {
            $locked = UnifiedDeficiencyTask::query()
                ->lockForUpdate()
                ->findOrFail($request->getKey());

            $meta = is_array($locked->metadata) ? $locked->metadata : [];
            $currentVersion = self::assertTreasuryReviewEligible($reviewer, $locked, $meta, $expectedVersion);

            $invoice = self::lockReviewRecords($locked, $meta);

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

            RenewalPaymentService::validateFeeAndReservationForTreasuryReview(
                locked: $locked,
                invoice: $invoice,
                feeMode: $feeMode,
                invoiceAmount: $invoiceAmount,
                alreadyPaidTxId: $alreadyPaidTxId,
                currentVersion: $currentVersion,
            );

            $documentType = (string) ($meta['document_type'] ?? '');
            $cycleExpiry = (string) ($meta['cycle_expiry_date'] ?? '');
            RenewalApprovalSupport::lockAndVerifySource($locked, $documentType, $cycleExpiry);

            $now = now();
            $route = RenewalManagerResolver::resolveV2ManagerRoute($locked, currentRead: true);

            self::persistTreasuryApprovalAndAudit(
                locked: $locked,
                invoice: $invoice,
                reviewer: $reviewer,
                meta: $meta,
                route: $route,
                currentVersion: $currentVersion,
                feeMode: $feeMode,
                invoiceAmount: $invoiceAmount,
                cleanNote: $cleanNote,
                now: $now,
            );

            $managerUser = $route['ok'] ? $route['manager_user'] : null;
            $blockerReason = $route['ok'] ? null : (string) ($route['error'] ?? 'root_manager_invalid');

            DB::afterCommit(function () use ($locked, $managerUser, $blockerReason): void {
                DocumentRenewalNotificationService::notifyAssigneeTreasuryReviewed($locked);

                if ($managerUser instanceof User) {
                    DocumentRenewalNotificationService::notifyPendingManager($locked, $managerUser);
                } elseif ($blockerReason !== null) {
                    DocumentRenewalNotificationService::notifyManagerRouteBlocked($locked, $blockerReason);
                }
            });

            return $locked->fresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function assertTreasuryReviewEligible(
        User $reviewer,
        UnifiedDeficiencyTask $locked,
        array $meta,
        int $expectedVersion,
    ): int {
        if (! $locked->isRenewalV2()) {
            throw ValidationException::withMessages([
                'request' => __('document_renewals.errors.invalid_request_type'),
            ]);
        }

        if (! RenewalTreasuryAccessService::canApproveTreasury($reviewer, $locked)) {
            throw new AuthorizationException(__('document_renewals.errors.cannot_review_treasury'));
        }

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

        return $currentVersion;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function lockReviewRecords(UnifiedDeficiencyTask $locked, array $meta): Invoice
    {
        $invoice = Invoice::query()->lockForUpdate()->findOrFail((int) ($meta['invoice_id'] ?? 0));
        $item = TaskAssignmentItem::query()
            ->where('renewal_request_id', $locked->id)
            ->lockForUpdate()
            ->firstOrFail();

        TaskAssignmentItemReview::query()
            ->where('task_assignment_item_id', $item->id)
            ->where('decision', TaskAssignmentItemReview::DECISION_PENDING)
            ->orderByDesc('attempt_number')
            ->lockForUpdate()
            ->firstOrFail();

        return $invoice;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $route
     */
    private static function persistTreasuryApprovalAndAudit(
        UnifiedDeficiencyTask $locked,
        Invoice $invoice,
        User $reviewer,
        array $meta,
        array $route,
        int $currentVersion,
        string $feeMode,
        float $invoiceAmount,
        ?string $cleanNote,
        Carbon $now,
    ): void {
        $invoiceMeta = is_array($invoice->metadata) ? $invoice->metadata : [];
        $invoiceMeta['renewal_workflow_status'] = 'pending_manager';
        $invoiceMeta['treasury_approved_by_user_id'] = $reviewer->id;
        $invoiceMeta['treasury_approved_at'] = $now->toIso8601String();
        $invoice->update(['metadata' => $invoiceMeta]);

        $history = is_array($meta['submission_history'] ?? null) ? $meta['submission_history'] : [];
        if ($history !== []) {
            $lastIdx = count($history) - 1;
            $history[$lastIdx]['status'] = 'pending_manager';
            $history[$lastIdx]['treasury_approved_by_user_id'] = $reviewer->id;
            $history[$lastIdx]['treasury_approved_at'] = $now->toIso8601String();
            $history[$lastIdx]['treasury_note'] = $cleanNote;
        }

        $meta['submission_history'] = $history;
        $meta['treasury_approved_by_user_id'] = $reviewer->id;
        $meta['treasury_approved_at'] = $now->toIso8601String();
        $meta['treasury_approved_version'] = $currentVersion;
        $meta['treasury_note'] = $cleanNote;

        if ($route['ok']) {
            $meta['assignee_department_id'] = (int) $route['assignee_department']->id;
            $meta['manager_root_department_id'] = (int) $route['root_department']->id;
            $meta['manager_path_ids'] = $route['path_ids'];
            $meta['manager_user_id'] = (int) $route['manager_user']->id;
            $meta['manager_employee_id'] = (int) $route['manager_employee']->id;
            unset($meta['manager_blocker_reason']);
        } else {
            $meta['manager_blocker_reason'] = (string) ($route['error'] ?? 'root_manager_invalid');
            unset(
                $meta['assignee_department_id'],
                $meta['manager_root_department_id'],
                $meta['manager_path_ids'],
                $meta['manager_user_id'],
                $meta['manager_employee_id'],
            );
        }

        $locked->update([
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
            'metadata' => $meta,
        ]);

        OperationsAuditService::record(
            companyId: (int) $locked->company_id,
            transactionId: null,
            actionType: 'document_renewal_treasury_approved',
            oldStatus: UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
            newStatus: UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
            payload: [
                'renewal_request_id' => $locked->id,
                'invoice_id' => $invoice->id,
                'version' => $currentVersion,
                'fee_mode' => $feeMode,
                'amount' => $invoiceAmount,
                'manager_route_ok' => $route['ok'],
                'manager_blocker_reason' => $route['ok'] ? null : $route['error'],
                'manager_user_id' => $route['ok'] ? $route['manager_user']->id : null,
            ],
            userId: $reviewer->id,
        );
    }
}
