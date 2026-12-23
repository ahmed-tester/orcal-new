<?php

namespace App\Services\Tasks\Renewals\Approval;

use App\Enums\TaskStatus;
use App\Models\Invoice;
use App\Models\TaskAssignmentItem;
use App\Models\TaskAssignmentItemReview;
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

class RenewalSubmissionService
{
    /**
     * Submit renewal invoice + proposed new expiry date for treasury review.
     * Does NOT deduct treasury or mutate the official source date yet.
     *
     * @param  array{
     *     fee_mode: string,
     *     amount?: float|int|string|null,
     *     new_expiry_date: string,
     *     payment_method?: ?string,
     *     reference_number?: ?string,
     *     proof_path?: ?string,
     *     document_attachment?: ?string,
     *     notes?: ?string,
     *     already_paid_treasury_transaction_id?: ?int
     * }  $payload
     */
    public static function submitForTreasury(User $user, UnifiedDeficiencyTask $request, array $payload): UnifiedDeficiencyTask
    {
        [$feeMode, $newExpiryDate, $amount, $alreadyPaidTxId] = self::validateAndNormalizePayload($payload);

        return DB::transaction(function () use ($user, $request, $feeMode, $amount, $newExpiryDate, $alreadyPaidTxId, $payload): UnifiedDeficiencyTask {
            // Fixed lock order: Request -> Invoice -> TaskAssignmentItem (-> TreasuryTransaction in V2)
            $locked = UnifiedDeficiencyTask::query()
                ->lockForUpdate()
                ->findOrFail($request->getKey());

            if (! RenewalActionPolicyService::canEditRenewalWork($user, $locked)) {
                throw new AuthorizationException(__('document_renewals.errors.cannot_submit'));
            }

            $documentType = (string) ($locked->metadata['document_type'] ?? '');
            $cycleExpiry = (string) ($locked->metadata['cycle_expiry_date'] ?? '');

            if ($newExpiryDate <= $cycleExpiry) {
                throw ValidationException::withMessages([
                    'new_expiry_date' => __('document_renewals.errors.new_expiry_must_be_after_cycle'),
                ]);
            }

            RenewalApprovalSupport::verifyUnlockedSource($locked, $documentType, $cycleExpiry);

            $invoiceId = (int) ($locked->metadata['invoice_id'] ?? 0);
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);

            if (! $invoice->isRenewalExpense() || (int) ($invoice->metadata['renewal_request_id'] ?? 0) !== (int) $locked->id) {
                throw ValidationException::withMessages([
                    'invoice' => __('document_renewals.errors.invalid_linked_invoice'),
                ]);
            }

            if ($feeMode === Invoice::RENEWAL_FEE_NO_FEE && ((float) $invoice->paid_amount > 0 || $invoice->hasFinancialImpact())) {
                throw ValidationException::withMessages([
                    'fee_mode' => __('document_renewals.errors.no_fee_conflicts_with_payment'),
                ]);
            }

            $item = TaskAssignmentItem::query()
                ->where('renewal_request_id', $locked->id)
                ->lockForUpdate()
                ->firstOrFail();

            $nextVersion = ((int) ($locked->metadata['submission_version'] ?? 0)) + 1;
            $now = now();

            RenewalPaymentService::syncReservationForSubmission(
                locked: $locked,
                alreadyPaidTxId: $alreadyPaidTxId,
                amount: $amount,
                nextVersion: $nextVersion,
                now: $now,
            );

            $submissionData = self::buildSubmissionData(
                locked: $locked,
                user: $user,
                nextVersion: $nextVersion,
                feeMode: $feeMode,
                amount: $amount,
                newExpiryDate: $newExpiryDate,
                alreadyPaidTxId: $alreadyPaidTxId,
                payload: $payload,
                now: $now,
            );

            self::syncInvoiceForSubmission($invoice, $documentType, $feeMode, $amount, $nextVersion, $submissionData);
            $review = self::recordItemSubmissionReview($item, $user, $now, $submissionData);
            self::persistSubmittedRequest($locked, $user, $nextVersion, $feeMode, $newExpiryDate, $alreadyPaidTxId, $submissionData, $review, $now);

            OperationsAuditService::record(
                companyId: (int) $locked->company_id,
                transactionId: null,
                actionType: 'document_renewal_submitted_to_treasury',
                oldStatus: $request->status,
                newStatus: UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
                payload: [
                    'renewal_request_id' => $locked->id,
                    'invoice_id' => $invoice->id,
                    'version' => $nextVersion,
                    'fee_mode' => $feeMode,
                    'amount' => $amount,
                    'proposed_new_expiry_date' => $newExpiryDate,
                ],
                userId: $user->id,
            );

            DB::afterCommit(function () use ($locked, $user): void {
                DocumentRenewalNotificationService::notifyPendingTreasury($locked, $user);
            });

            return $locked->fresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string, 2: float, 3: ?int}
     */
    private static function validateAndNormalizePayload(array $payload): array
    {
        $feeMode = (string) ($payload['fee_mode'] ?? '');
        if (! in_array($feeMode, [Invoice::RENEWAL_FEE_WITH_FEE, Invoice::RENEWAL_FEE_NO_FEE], true)) {
            throw ValidationException::withMessages([
                'fee_mode' => __('document_renewals.errors.invalid_fee_mode'),
            ]);
        }

        $rawNewExpiry = trim((string) ($payload['new_expiry_date'] ?? ''));
        if ($rawNewExpiry === '') {
            throw ValidationException::withMessages([
                'new_expiry_date' => __('document_renewals.errors.new_expiry_required'),
            ]);
        }

        try {
            $newExpiryDate = Carbon::parse($rawNewExpiry)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'new_expiry_date' => __('document_renewals.errors.invalid_new_expiry'),
            ]);
        }

        $amount = round((float) ($payload['amount'] ?? 0), 2);
        $alreadyPaidTxId = filled($payload['already_paid_treasury_transaction_id'] ?? null)
            ? (int) $payload['already_paid_treasury_transaction_id']
            : null;

        if ($feeMode === Invoice::RENEWAL_FEE_NO_FEE) {
            if ($amount !== 0.0 || $alreadyPaidTxId !== null) {
                throw ValidationException::withMessages([
                    'amount' => __('document_renewals.errors.no_fee_must_be_zero'),
                ]);
            }
        } elseif ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('document_renewals.errors.positive_fee_required'),
            ]);
        }

        return [$feeMode, $newExpiryDate, $amount, $alreadyPaidTxId];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function buildSubmissionData(
        UnifiedDeficiencyTask $locked,
        User $user,
        int $nextVersion,
        string $feeMode,
        float $amount,
        string $newExpiryDate,
        ?int $alreadyPaidTxId,
        array $payload,
        Carbon $now,
    ): array {
        $submissionData = [
            'version' => $nextVersion,
            'fee_mode' => $feeMode,
            'amount' => $amount,
            'new_expiry_date' => $newExpiryDate,
            'payment_method' => $feeMode === Invoice::RENEWAL_FEE_WITH_FEE ? ($payload['payment_method'] ?? 'cash') : null,
            'reference_number' => $feeMode === Invoice::RENEWAL_FEE_WITH_FEE ? ($payload['reference_number'] ?? null) : null,
            'proof_path' => $feeMode === Invoice::RENEWAL_FEE_WITH_FEE ? ($payload['proof_path'] ?? null) : null,
            'document_attachment' => $payload['document_attachment'] ?? null,
            'notes' => filled($payload['notes'] ?? null) ? trim((string) $payload['notes']) : null,
            'already_paid_treasury_transaction_id' => $alreadyPaidTxId,
            'submitted_by_user_id' => $user->id,
            'submitted_at' => $now->toIso8601String(),
        ];

        $submissionData['fingerprint'] = RenewalApprovalSupport::computeFingerprint(
            requestId: (int) $locked->id,
            version: $nextVersion,
            feeMode: $feeMode,
            amount: $amount,
            newExpiryDate: $newExpiryDate,
            alreadyPaidTxId: $alreadyPaidTxId,
        );

        return $submissionData;
    }

    /**
     * @param  array<string, mixed>  $submissionData
     */
    private static function syncInvoiceForSubmission(
        Invoice $invoice,
        string $documentType,
        string $feeMode,
        float $amount,
        int $nextVersion,
        array $submissionData,
    ): void {
        $invoice->items()->delete();
        if ($feeMode === Invoice::RENEWAL_FEE_WITH_FEE) {
            $invoice->items()->create([
                'item_name' => __('document_renewals.invoice.fee_line_item', [
                    'type' => RenewalDocumentRegistry::label($documentType),
                ]),
                'quantity' => 1,
                'unit_price' => $amount,
                'subtotal' => $amount,
                'tax_rate' => 0,
                'tax_amount' => 0,
                'total_amount' => $amount,
            ]);
        }

        $invoiceMeta = is_array($invoice->metadata) ? $invoice->metadata : [];
        $invoiceMeta['renewal_fee_mode'] = $feeMode;
        $invoiceMeta['renewal_workflow_status'] = 'pending_treasury';
        $invoiceMeta['submission_version'] = $nextVersion;
        $invoiceMeta['submission_fingerprint'] = $submissionData['fingerprint'];
        $invoiceMeta['payment_method'] = $submissionData['payment_method'];
        $invoiceMeta['reference_number'] = $submissionData['reference_number'];
        $invoiceMeta['proof_path'] = $submissionData['proof_path'];

        $invoice->update([
            'total_amount' => $amount,
            'paid_amount' => 0.00,
            'remaining_amount' => $amount,
            'notes' => $submissionData['notes'] ?? $invoice->notes,
            'metadata' => $invoiceMeta,
        ]);
    }

    /**
     * @param  array<string, mixed>  $submissionData
     */
    private static function recordItemSubmissionReview(
        TaskAssignmentItem $item,
        User $user,
        Carbon $now,
        array $submissionData,
    ): TaskAssignmentItemReview {
        $attempt = ((int) TaskAssignmentItemReview::query()
            ->where('task_assignment_item_id', $item->id)
            ->max('attempt_number')) + 1;

        $review = TaskAssignmentItemReview::query()->create([
            'task_assignment_item_id' => $item->id,
            'attempt_number' => $attempt,
            'submitted_by' => $user->id,
            'submitted_at' => $now,
            'submission_note' => $submissionData['notes'],
            'decision' => TaskAssignmentItemReview::DECISION_PENDING,
        ]);

        TaskAssignmentItem::withoutReviewGuard(function () use ($item, $now, $submissionData): void {
            $item->update([
                'status' => TaskStatus::PENDING_REVIEW,
                'submitted_at' => $now,
                'latest_submission_note' => $submissionData['notes'],
            ]);
        });

        return $review;
    }

    /**
     * @param  array<string, mixed>  $submissionData
     */
    private static function persistSubmittedRequest(
        UnifiedDeficiencyTask $locked,
        User $user,
        int $nextVersion,
        string $feeMode,
        string $newExpiryDate,
        ?int $alreadyPaidTxId,
        array $submissionData,
        TaskAssignmentItemReview $review,
        Carbon $now,
    ): void {
        $meta = is_array($locked->metadata) ? $locked->metadata : [];
        $history = is_array($meta['submission_history'] ?? null) ? $meta['submission_history'] : [];
        $history[] = array_merge($submissionData, ['review_id' => $review->id, 'status' => 'pending_treasury']);

        $meta['submission_version'] = $nextVersion;
        $meta['submission_fingerprint'] = $submissionData['fingerprint'];
        $meta['renewal_fee_mode'] = $feeMode;
        $meta['proposed_new_expiry_date'] = $newExpiryDate;
        $meta['submitted_by_user_id'] = $user->id;
        $meta['submitted_at'] = $now->toIso8601String();
        $meta['latest_review_id'] = $review->id;
        $meta['latest_submission'] = $submissionData;
        $meta['submission_history'] = $history;

        if ($locked->isRenewalV2() && $alreadyPaidTxId !== null) {
            $meta['reserved_treasury_transaction_id'] = $alreadyPaidTxId;
        } else {
            unset($meta['reserved_treasury_transaction_id']);
        }

        unset(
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
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
            'metadata' => $meta,
        ]);
    }
}
