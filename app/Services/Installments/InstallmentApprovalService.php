<?php

namespace App\Services\Installments;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Company;
use App\Models\FinancialReceipt;
use App\Models\InstallmentPayment;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestLog;
use App\Models\User;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\FinancialApprovalNotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallmentApprovalService
{
    private static ?int $updatingDescriptionPaymentId = null;

    private static ?int $settlingRejectedReceiptRequestId = null;

    public static function isUpdatingDescription(?int $paymentId): bool
    {
        return $paymentId !== null
            && $paymentId > 0
            && static::$updatingDescriptionPaymentId === $paymentId
            && DB::transactionLevel() > 0;
    }

    public static function isSettlingRejectedReceipt(?int $requestId): bool
    {
        return $requestId !== null
            && $requestId > 0
            && static::$settlingRejectedReceiptRequestId === $requestId
            && DB::transactionLevel() > 0;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function submitAdvanceDisbursement(
        array $input,
        User $submitter,
        ?string $notes = null,
        ?string $attemptKey = null,
        ?int $parentRequestId = null,
    ): FinancialApprovalRequest {
        return InstallmentApprovalSubmissionService::submitAdvanceDisbursement($input, $submitter, $notes, $attemptKey, $parentRequestId);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function submitRepayment(
        array $input,
        User $submitter,
        ?string $notes = null,
        ?string $attemptKey = null,
        ?int $parentRequestId = null,
    ): FinancialApprovalRequest {
        return InstallmentApprovalSubmissionService::submitRepayment($input, $submitter, $notes, $attemptKey, $parentRequestId);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function resubmitReturned(
        FinancialApprovalRequest $returnedRequest,
        array $input,
        User $submitter,
        ?string $notes = null,
        ?string $attemptKey = null,
    ): FinancialApprovalRequest {
        $parentData = InstallmentApprovalData::fromRequest($returnedRequest);

        if ($parentData->isAdvanceDisbursement()) {
            return static::submitAdvanceDisbursement($input, $submitter, $notes, $attemptKey, (int) $returnedRequest->id);
        }

        return static::submitRepayment($input, $submitter, $notes, $attemptKey, (int) $returnedRequest->id);
    }

    public static function approveFirstStage(
        FinancialApprovalRequest $request,
        User $reviewer,
        ?string $notes = null,
        ?int $expectedVersion = null,
        bool $cashReceived = false,
    ): FinancialApprovalRequest {
        $updated = DB::transaction(fn (): FinancialApprovalRequest => static::applyFirstStageInTransaction($request, $reviewer, $notes, $expectedVersion, $cashReceived));

        $recipients = collect([$updated->managerUser])
            ->filter()
            ->merge(InstallmentApprovalScopeService::findActiveSuperAdmins((int) $reviewer->id))
            ->unique('id')
            ->values();

        if ($recipients->isNotEmpty()) {
            FinancialApprovalNotificationService::dispatch(
                $recipients,
                $updated,
                'InstallmentApprovalManagerPending',
                'finance.installments.approval.notifications.manager_pending_title',
                'finance.installments.approval.notifications.manager_pending_body',
                'manager',
                'info',
            );
        }

        return $updated;
    }

    public static function approveManager(
        FinancialApprovalRequest $request,
        User $manager,
        ?string $notes = null,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        return InstallmentApprovalExecutionService::approveManager($request, $manager, $notes, $expectedVersion);
    }

    public static function reroute(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        $cleanReason = static::requireReason($reason);

        $outcome = DB::transaction(fn (): array => static::applyRerouteInTransaction($request, $actor, $cleanReason, $expectedVersion));

        $recipients = $outcome['reviewers']
            ->merge(InstallmentApprovalScopeService::findActiveSuperAdmins((int) $actor->id))
            ->unique('id')
            ->values();

        if ($recipients->isNotEmpty()) {
            FinancialApprovalNotificationService::dispatch(
                $recipients,
                $outcome['request'],
                'InstallmentApprovalRerouted',
                'finance.installments.approval.notifications.submitted_title',
                'finance.installments.approval.notifications.submitted_body',
                'treasury',
                'warning',
            );
        }

        return $outcome['request'];
    }

    public static function returnRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return static::transitionNegative($request, $actor, $reason, FinancialApprovalStatus::RETURNED, 'returned', $expectedVersion);
    }

    public static function rejectRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return static::transitionNegative($request, $actor, $reason, FinancialApprovalStatus::REJECTED, 'rejected', $expectedVersion);
    }

    /**
     * Explicit, audited settlement of confirmed cash custody for a finally REJECTED repayment request.
     * Lifts custody via FinancialReceiptService::reverse() without touching treasury or contract balances.
     */
    public static function settleRejectedCashReceipt(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        string $recipientName,
        string $proofPath,
    ): FinancialReceipt {
        $cleanReason = static::requireReason($reason);
        $cleanRecipient = trim($recipientName);
        $cleanProof = trim($proofPath);

        if ($cleanRecipient === '' || $cleanProof === '') {
            throw ValidationException::withMessages([
                'recipient_name' => __('finance.installments.approval.errors.cash_refund_documentation_required'),
            ]);
        }

        $initialCompanyId = InstallmentApprovalScopeService::resolveRequestCompanyId($request);

        return DB::transaction(function () use ($request, $actor, $cleanReason, $cleanRecipient, $cleanProof, $initialCompanyId): FinancialReceipt {
            if ($initialCompanyId && $initialCompanyId > 0) {
                DB::table('companies')->where('id', $initialCompanyId)->lockForUpdate()->first();
            }

            $lockedRequest = FinancialApprovalRequest::query()
                ->with(['companies:id'])
                ->lockForUpdate()
                ->findOrFail($request->id);

            static::assertInstallmentSource($lockedRequest);

            if ($lockedRequest->status !== FinancialApprovalStatus::REJECTED) {
                throw ValidationException::withMessages([
                    'status' => __('finance.installments.approval.errors.only_rejected_can_settle_receipt'),
                ]);
            }

            if (! InstallmentApprovalScopeService::canSettleRejectedReceipt($actor, $lockedRequest)) {
                throw new AuthorizationException(__('finance.installments.approval.errors.unauthorized_receipt_settlement'));
            }

            if (InstallmentPayment::query()->where('financial_approval_request_id', $lockedRequest->id)->exists()) {
                throw ValidationException::withMessages([
                    'status' => __('finance.installments.approval.errors.parent_already_paid'),
                ]);
            }

            $receipt = FinancialReceipt::query()
                ->forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, (int) $lockedRequest->id)
                ->lockForUpdate()
                ->first();

            if (! $receipt || ! $receipt->isCash()) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.cash_custody_not_found'),
                ]);
            }

            if ($receipt->status === FinancialReceiptStatus::REVERSED) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.receipt_already_settled'),
                ]);
            }

            if ($receipt->status !== FinancialReceiptStatus::CONFIRMED) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.cash_custody_not_confirmed'),
                ]);
            }

            if (InstallmentPayment::query()->where('financial_receipt_id', $receipt->id)->exists()) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.parent_already_paid'),
                ]);
            }

            $inHandover = $receipt->handoverItems()
                ->whereHas('handover', fn ($q) => $q->whereIn('status', [
                    FinancialHandoverStatus::SUBMITTED->value,
                    FinancialHandoverStatus::CONFIRMED->value,
                ]))
                ->exists();

            if ($inHandover) {
                throw ValidationException::withMessages([
                    'receipt' => __('financial.errors.receipt_in_handover'),
                ]);
            }

            static::$settlingRejectedReceiptRequestId = (int) $lockedRequest->id;
            try {
                $reversed = FinancialReceiptService::reverse($receipt, $cleanReason, $actor);
            } finally {
                static::$settlingRejectedReceiptRequestId = null;
            }

            $meta = is_array($reversed->metadata) ? $reversed->metadata : [];
            $meta['rejected_cash_settlement'] = [
                'recipient_name' => $cleanRecipient,
                'proof_path' => $cleanProof,
                'reason' => $cleanReason,
                'settled_by' => $actor->id,
                'settled_by_name' => $actor->name,
                'settled_at' => now()->toDateTimeString(),
            ];
            $reversed->update(['metadata' => $meta]);

            static::recordLog(
                request: $lockedRequest,
                action: 'rejected_cash_custody_settled',
                actor: $actor,
                actorRole: $actor->isSuperAdmin() ? 'super_admin' : 'treasury_settlement',
                fromStatus: FinancialApprovalStatus::REJECTED->value,
                toStatus: FinancialApprovalStatus::REJECTED->value,
                reason: $cleanReason,
                context: [
                    'financial_receipt_id' => $reversed->id,
                    'receipt_number' => $reversed->receipt_number,
                    'recipient_name' => $cleanRecipient,
                    'proof_path' => $cleanProof,
                    'amount' => (float) $reversed->amount,
                ],
            );

            return $reversed->refresh();
        });
    }

    /**
     * Explicit, audited cancellation of a PENDING_CONFIRMATION bank receipt linked to a finally REJECTED
     * installment request. Preserves FinancialReceiptService::reverse() general guards, prevents concurrent
     * confirmation/cancellation via unified lock order, and frees the bank reference without touching treasury.
     */
    public static function cancelRejectedPendingBankReceipt(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
    ): FinancialReceipt {
        $cleanReason = static::requireReason($reason);
        $initialCompanyId = InstallmentApprovalScopeService::resolveRequestCompanyId($request);

        return DB::transaction(function () use ($request, $actor, $cleanReason, $initialCompanyId): FinancialReceipt {
            // Unified lock order: companies -> FinancialApprovalRequest -> FinancialReceipt.
            if ($initialCompanyId && $initialCompanyId > 0) {
                DB::table('companies')->where('id', $initialCompanyId)->lockForUpdate()->first();
            }

            $lockedRequest = FinancialApprovalRequest::query()
                ->with(['companies:id'])
                ->lockForUpdate()
                ->findOrFail($request->id);

            static::assertInstallmentSource($lockedRequest);

            if ($lockedRequest->status !== FinancialApprovalStatus::REJECTED) {
                throw ValidationException::withMessages([
                    'status' => __('finance.installments.approval.errors.only_rejected_can_settle_receipt'),
                ]);
            }

            if (! InstallmentApprovalScopeService::canSettleRejectedReceipt($actor, $lockedRequest)) {
                throw new AuthorizationException(__('finance.installments.approval.errors.unauthorized_receipt_settlement'));
            }

            if (InstallmentPayment::query()->where('financial_approval_request_id', $lockedRequest->id)->exists()) {
                throw ValidationException::withMessages([
                    'status' => __('finance.installments.approval.errors.parent_already_paid'),
                ]);
            }

            $receipt = FinancialReceipt::query()
                ->forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, (int) $lockedRequest->id)
                ->lockForUpdate()
                ->first();

            if (! $receipt || $receipt->isCash()) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.pending_bank_receipt_not_found'),
                ]);
            }

            if ($receipt->status === FinancialReceiptStatus::REVERSED) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.receipt_already_settled'),
                ]);
            }

            if ($receipt->status !== FinancialReceiptStatus::PENDING_CONFIRMATION) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.pending_bank_receipt_not_found'),
                ]);
            }

            if (InstallmentPayment::query()->where('financial_receipt_id', $receipt->id)->exists()
                || ! empty($receipt->metadata['treasury_transaction_id'])) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.bank_receipt_invalid'),
                ]);
            }

            $meta = is_array($receipt->metadata) ? $receipt->metadata : [];
            $meta['reversal_reason'] = $cleanReason;
            $meta['reversed_at'] = now()->toDateTimeString();
            $meta['reversed_by'] = $actor->id;
            $meta['pending_bank_cancellation'] = [
                'request_id' => $lockedRequest->id,
                'request_number' => $lockedRequest->request_number,
                'reason' => $cleanReason,
                'cancelled_by' => $actor->id,
                'cancelled_by_name' => $actor->name,
                'cancelled_at' => now()->toDateTimeString(),
            ];

            $receipt->update([
                'status' => FinancialReceiptStatus::REVERSED->value,
                'metadata' => $meta,
            ]);

            static::recordLog(
                request: $lockedRequest,
                action: 'rejected_bank_receipt_cancelled',
                actor: $actor,
                actorRole: $actor->isSuperAdmin() ? 'super_admin' : 'treasury_settlement',
                fromStatus: FinancialApprovalStatus::REJECTED->value,
                toStatus: FinancialApprovalStatus::REJECTED->value,
                reason: $cleanReason,
                context: [
                    'financial_receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                    'reference_number' => $receipt->reference_number,
                    'amount' => (float) $receipt->amount,
                ],
            );

            return $receipt->refresh();
        });
    }

    public static function updatePaymentDescription(
        InstallmentPayment $payment,
        ?string $newDescription,
        User $actor,
    ): InstallmentPayment {
        if (! DepartmentManagerResolverService::isActiveStatus($actor->status)
            || ! $actor->can('update', $payment)) {
            throw new AuthorizationException(__('finance.installments.approval.errors.unauthorized_description_edit'));
        }

        $cleanDescription = $newDescription !== null ? trim($newDescription) : null;
        $cleanDescription = $cleanDescription === '' ? null : $cleanDescription;

        return DB::transaction(function () use ($payment, $cleanDescription, $actor): InstallmentPayment {
            $locked = InstallmentPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($locked->description === $cleanDescription) {
                return $locked;
            }

            $meta = is_array($locked->metadata) ? $locked->metadata : [];
            $meta['description_audit'][] = [
                'old_description' => $locked->description,
                'new_description' => $cleanDescription,
                'actor_id' => $actor->id,
                'actor_name' => $actor->name,
                'updated_at' => now()->toDateTimeString(),
            ];

            static::$updatingDescriptionPaymentId = (int) $locked->id;
            try {
                $locked->description = $cleanDescription;
                $locked->metadata = $meta;
                $locked->save();
            } finally {
                static::$updatingDescriptionPaymentId = null;
            }

            return $locked->refresh();
        });
    }

    public static function assertInstallmentSource(FinancialApprovalRequest $request): void
    {
        if ($request->source_type !== FinancialApprovalRequest::SOURCE_INSTALLMENT) {
            throw ValidationException::withMessages([
                'source_type' => __('financial.errors.unsupported_approval_source'),
            ]);
        }
    }

    public static function assertExpectedVersion(FinancialApprovalRequest $locked, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && (int) $locked->version !== $expectedVersion) {
            throw ValidationException::withMessages([
                'version' => __('finance.installments.approval.errors.stale_request_version'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function recordLog(
        FinancialApprovalRequest $request,
        string $action,
        ?User $actor,
        string $actorRole,
        ?string $fromStatus,
        ?string $toStatus,
        ?string $reason = null,
        array $context = [],
    ): void {
        FinancialApprovalRequestLog::create([
            'request_id' => $request->id,
            'version' => $request->version,
            'action' => $action,
            'actor_id' => $actor?->id,
            'actor_role' => $actorRole,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'reason' => $reason,
            'context' => $context ?: null,
            'created_at' => now(),
        ]);
    }

    protected static function applyFirstStageInTransaction(
        FinancialApprovalRequest $request,
        User $reviewer,
        ?string $notes,
        ?int $expectedVersion = null,
        bool $cashReceived = false,
    ): FinancialApprovalRequest {
        $initialCompanyId = InstallmentApprovalScopeService::resolveRequestCompanyId($request);
        if ($initialCompanyId && $initialCompanyId > 0) {
            DB::table('companies')->where('id', $initialCompanyId)->lockForUpdate()->first();
        }

        $locked = FinancialApprovalRequest::query()->with(['companies:id'])->lockForUpdate()->findOrFail($request->id);
        static::assertInstallmentSource($locked);
        static::assertExpectedVersion($locked, $expectedVersion);

        if ($locked->status !== FinancialApprovalStatus::PENDING_TREASURY) {
            throw ValidationException::withMessages(['status' => __('financial.errors.request_not_pending_treasury')]);
        }

        if ((int) $locked->submitted_by === (int) $reviewer->id) {
            throw new AuthorizationException(__('finance.installments.approval.errors.submitter_cannot_review'));
        }

        $data = InstallmentApprovalData::fromRequest($locked);
        if (! InstallmentApprovalScopeService::coversCompany($reviewer, $data->companyId, (int) $locked->submitted_by)) {
            throw new AuthorizationException(__('financial.errors.unauthorized_treasury_review'));
        }

        $resolved = DepartmentManagerResolverService::resolveForUser($reviewer);
        if (! $resolved['ok'] || ! $resolved['root_department'] || ! $resolved['manager_employee'] || ! $resolved['manager_user']) {
            throw ValidationException::withMessages(['manager_id' => __('financial.errors.manager_path_unavailable')]);
        }

        if ($data->isDirectCash()) {
            InstallmentDirectCashService::acknowledge($locked, $data, $reviewer, $cashReceived);
        }

        $locked->update([
            'status' => FinancialApprovalStatus::PENDING_MANAGER,
            'treasury_reviewer_id' => $reviewer->id,
            'treasury_reviewer_department_id' => $resolved['department']->id,
            'treasury_reviewed_at' => now(),
            'manager_department_id' => $resolved['root_department']->id,
            'manager_employee_id' => $resolved['manager_employee']->id,
            'manager_user_id' => $resolved['manager_user']->id,
            'last_error' => null,
        ]);

        static::recordLog(
            request: $locked,
            action: 'treasury_approved',
            actor: $reviewer,
            actorRole: 'treasury_reviewer',
            fromStatus: FinancialApprovalStatus::PENDING_TREASURY->value,
            toStatus: FinancialApprovalStatus::PENDING_MANAGER->value,
            reason: $notes,
            context: [
                ...($data->isDirectCash() ? ['direct_cash' => $locked->metadata['direct_cash']] : []),
                'reviewer_department_id' => $resolved['department']->id,
                'manager_department_id' => $resolved['root_department']->id,
                'manager_employee_id' => $resolved['manager_employee']->id,
                'manager_user_id' => $resolved['manager_user']->id,
                'path_ids' => $resolved['path_ids'],
            ],
        );

        return $locked->refresh()->load(['companies', 'managerUser']);
    }

    /**
     * @return array{request: FinancialApprovalRequest, reviewers: Collection<int, User>}
     */
    protected static function applyRerouteInTransaction(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        ?int $expectedVersion = null,
    ): array {
        $initialCompanyId = InstallmentApprovalScopeService::resolveRequestCompanyId($request);
        if ($initialCompanyId && $initialCompanyId > 0) {
            DB::table('companies')->where('id', $initialCompanyId)->lockForUpdate()->first();
        }

        $locked = FinancialApprovalRequest::query()->with(['companies:id'])->lockForUpdate()->findOrFail($request->id);
        static::assertInstallmentSource($locked);
        static::assertExpectedVersion($locked, $expectedVersion);

        if (! InstallmentApprovalScopeService::canReroute($actor, $locked)) {
            throw new AuthorizationException(__('financial.errors.unauthorized_reroute_request'));
        }

        $data = InstallmentApprovalData::fromRequest($locked);
        $eligibleReviewers = InstallmentApprovalScopeService::findEligibleReviewers($data->companyId, (int) $locked->submitted_by);
        if ($eligibleReviewers->isEmpty()) {
            $companyName = Company::query()->whereKey($data->companyId)->value('trade_name') ?: ('#'.$data->companyId);
            throw ValidationException::withMessages([
                'companies' => __('financial.errors.no_eligible_treasury_reviewer', ['companies' => $companyName]),
            ]);
        }

        $fromStatus = $locked->status->value;
        $oldRoute = $locked->only([
            'version',
            'treasury_reviewer_id',
            'treasury_reviewer_department_id',
            'manager_department_id',
            'manager_employee_id',
            'manager_user_id',
        ]);
        $nextVersion = ((int) $locked->version) + 1;

        $locked->update([
            'version' => $nextVersion,
            'status' => FinancialApprovalStatus::PENDING_TREASURY,
            'treasury_reviewer_id' => null,
            'treasury_reviewer_department_id' => null,
            'treasury_reviewed_at' => null,
            'manager_department_id' => null,
            'manager_employee_id' => null,
            'manager_user_id' => null,
            'manager_decided_at' => null,
            'last_error' => null,
        ]);

        static::recordLog(
            request: $locked,
            action: 'rerouted',
            actor: $actor,
            actorRole: $actor->isSuperAdmin() ? 'super_admin' : 'submitter',
            fromStatus: $fromStatus,
            toStatus: FinancialApprovalStatus::PENDING_TREASURY->value,
            reason: $reason,
            context: [
                'old_route' => $oldRoute,
                'new_version' => $nextVersion,
                'eligible_reviewer_ids' => $eligibleReviewers->pluck('id')->all(),
            ],
        );

        return ['request' => $locked->refresh()->load(['companies']), 'reviewers' => $eligibleReviewers];
    }

    protected static function transitionNegative(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        FinancialApprovalStatus $targetStatus,
        string $action,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        $cleanReason = static::requireReason($reason);
        $initialCompanyId = InstallmentApprovalScopeService::resolveRequestCompanyId($request);

        $updated = DB::transaction(function () use ($request, $actor, $cleanReason, $targetStatus, $action, $expectedVersion, $initialCompanyId): FinancialApprovalRequest {
            if ($initialCompanyId && $initialCompanyId > 0) {
                DB::table('companies')->where('id', $initialCompanyId)->lockForUpdate()->first();
            }

            $locked = FinancialApprovalRequest::query()->with(['companies:id'])->lockForUpdate()->findOrFail($request->id);
            static::assertInstallmentSource($locked);
            static::assertExpectedVersion($locked, $expectedVersion);

            $fromStatus = $locked->status;
            $actorRole = static::authorizeNegativeTransition($locked, $actor);

            $locked->update(['status' => $targetStatus, 'last_error' => null]);

            static::recordLog($locked, $action, $actor, $actorRole, $fromStatus->value, $targetStatus->value, $cleanReason);

            return $locked->refresh()->load(['submitter', 'treasuryReviewer']);
        });

        static::notifyNegativeOutcome($updated, $actor, $targetStatus, $action, $cleanReason);

        return $updated;
    }

    protected static function notifyNegativeOutcome(
        FinancialApprovalRequest $updated,
        User $actor,
        FinancialApprovalStatus $targetStatus,
        string $action,
        string $reason,
    ): void {
        $recipients = collect([$updated->submitter, $updated->treasuryReviewer])
            ->merge(InstallmentApprovalScopeService::findActiveSuperAdmins((int) $actor->id))
            ->filter(fn ($u) => $u instanceof User && (int) $u->id !== (int) $actor->id && DepartmentManagerResolverService::isActiveStatus($u->status))
            ->unique('id')
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $isRejected = $targetStatus === FinancialApprovalStatus::REJECTED;

        FinancialApprovalNotificationService::dispatch(
            $recipients,
            $updated,
            'InstallmentApproval'.ucfirst($action),
            $isRejected ? 'finance.installments.approval.notifications.rejected_title' : 'finance.installments.approval.notifications.returned_title',
            $isRejected ? 'finance.installments.approval.notifications.rejected_body' : 'finance.installments.approval.notifications.returned_body',
            $action,
            $isRejected ? 'danger' : 'warning',
            ['reason' => $reason],
        );
    }

    protected static function authorizeNegativeTransition(FinancialApprovalRequest $locked, User $actor): string
    {
        if ($locked->status === FinancialApprovalStatus::PENDING_TREASURY) {
            if ((int) $locked->submitted_by === (int) $actor->id) {
                throw new AuthorizationException(__('finance.installments.approval.errors.submitter_cannot_review'));
            }
            if (! InstallmentApprovalScopeService::canReviewFirstStage($actor, $locked)) {
                throw new AuthorizationException(__('financial.errors.unauthorized_treasury_review'));
            }

            return 'treasury_reviewer';
        }

        if ($locked->status === FinancialApprovalStatus::PENDING_MANAGER) {
            if (! InstallmentApprovalScopeService::isAssignedManager($actor, $locked)) {
                throw new AuthorizationException(__('financial.errors.unauthorized_manager_approval'));
            }

            return 'department_manager';
        }

        throw ValidationException::withMessages(['status' => __('financial.errors.request_cannot_be_decided')]);
    }

    protected static function requireReason(string $reason): string
    {
        $clean = trim($reason);
        if ($clean === '') {
            throw ValidationException::withMessages([
                'reason' => __('financial.errors.decision_reason_required'),
            ]);
        }

        return $clean;
    }
}
