<?php

namespace App\Services\Tasks\Renewals;

use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Tasks\Renewals\Approval\RenewalApprovalSupport;
use App\Services\Tasks\Renewals\Approval\RenewalCorrectionService;
use App\Services\Tasks\Renewals\Approval\RenewalFinalizationService;
use App\Services\Tasks\Renewals\Approval\RenewalPaymentService;
use App\Services\Tasks\Renewals\Approval\RenewalSubmissionService;
use App\Services\Tasks\Renewals\Approval\RenewalTreasuryReviewService;

class DocumentRenewalApprovalService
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
        return RenewalSubmissionService::submitForTreasury($user, $request, $payload);
    }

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
        return RenewalCorrectionService::returnForCorrection($reviewer, $request, $reason, $expectedVersion);
    }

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
        return RenewalTreasuryReviewService::approveTreasuryReview($reviewer, $request, $expectedVersion, $note);
    }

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
        return RenewalFinalizationService::approveByManager($manager, $request, $expectedVersion, $note);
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
        return RenewalFinalizationService::approve($reviewer, $request, $expectedVersion, $note);
    }

    /**
     * Release any temporary treasury transaction reservation held by a renewal request.
     */
    public static function releaseTreasuryReservation(UnifiedDeficiencyTask $request): void
    {
        RenewalPaymentService::releaseTreasuryReservation($request);
    }

    public static function computeFingerprint(
        int $requestId,
        int $version,
        string $feeMode,
        float $amount,
        string $newExpiryDate,
        ?int $alreadyPaidTxId,
    ): string {
        return RenewalApprovalSupport::computeFingerprint(
            requestId: $requestId,
            version: $version,
            feeMode: $feeMode,
            amount: $amount,
            newExpiryDate: $newExpiryDate,
            alreadyPaidTxId: $alreadyPaidTxId,
        );
    }
}
