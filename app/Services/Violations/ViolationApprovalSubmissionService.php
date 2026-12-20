<?php

namespace App\Services\Violations;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Company;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Models\Violation;
use App\Services\CodeGeneratorService;
use App\Services\Payroll\FinancialApprovalNotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ViolationApprovalSubmissionService
{
    /**
     * Submit a new or resubmitted violation fund voucher request for two-stage approval.
     *
     * @param  array<string, mixed>  $input
     */
    public static function submit(
        array $input,
        User $submitter,
        ?string $notes = null,
        ?string $attemptKey = null,
        ?int $parentRequestId = null,
    ): FinancialApprovalRequest {
        $normalized = ViolationTransactionFormService::normalizeLinkData($input);
        $companyId = static::extractValidatedCompanyId($normalized);
        $violationIds = ViolationApprovalData::extractAllReferencedViolationIds($normalized);
        $cleanAttemptKey = $attemptKey !== null && trim($attemptKey) !== '' ? trim($attemptKey) : null;

        try {
            $outcome = DB::transaction(fn (): array => static::submitInTransaction(
                normalized: $normalized,
                companyId: $companyId,
                violationIds: $violationIds,
                submitter: $submitter,
                notes: $notes,
                attemptKey: $cleanAttemptKey,
                parentRequestId: $parentRequestId,
            ));
        } catch (UniqueConstraintViolationException $e) {
            if ($recovered = static::recoverFromUniqueCollision($cleanAttemptKey, $submitter, $normalized, $violationIds)) {
                return $recovered;
            }
            throw $e;
        }

        if (! $outcome['idempotent'] && $outcome['reviewers']->isNotEmpty()) {
            FinancialApprovalNotificationService::dispatch(
                $outcome['reviewers'],
                $outcome['request'],
                'ViolationFundApprovalSubmitted',
                'violations.transactions.notifications.submitted_title',
                'violations.transactions.notifications.submitted_body',
                'violation_reviewer',
                'warning',
            );
        }

        return $outcome['request'];
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  list<int>  $violationIds
     * @return array{request: FinancialApprovalRequest, reviewers: Collection<int, User>, idempotent: bool}
     */
    protected static function submitInTransaction(
        array $normalized,
        int $companyId,
        array $violationIds,
        User $submitter,
        ?string $notes,
        ?string $attemptKey,
        ?int $parentRequestId,
    ): array {
        [$parentRequest, $version] = static::lockAndValidateParent($parentRequestId, $submitter);

        $lockedViolations = ViolationApprovalExecutionService::lockViolations($violationIds);
        if ($lockedViolations->count() !== count($violationIds)) {
            throw ValidationException::withMessages([
                'violation_id' => __('violations.transactions.errors.violation_not_found'),
            ]);
        }

        ViolationApprovalScopeService::authorizeSubmitter($submitter, $companyId, $lockedViolations);
        $data = ViolationApprovalData::fromSubmission($normalized, $lockedViolations);

        if ($existing = static::findIdempotentSubmission($attemptKey, $submitter, $data->fingerprint)) {
            return ['request' => $existing, 'reviewers' => collect(), 'idempotent' => true];
        }

        $eligibleReviewers = ViolationApprovalScopeService::findEligibleReviewers($companyId, (int) $submitter->id);
        if ($eligibleReviewers->isEmpty()) {
            $companyName = Company::query()->whereKey($companyId)->value('trade_name') ?: ('#'.$companyId);
            throw ValidationException::withMessages([
                'companies' => __('violations.transactions.errors.no_eligible_reviewer', ['company' => $companyName]),
            ]);
        }

        $request = static::persistSubmittedRequest($data, $submitter, $notes, $attemptKey, $parentRequest, $version);

        return ['request' => $request, 'reviewers' => $eligibleReviewers, 'idempotent' => false];
    }

    /**
     * @return array{0: ?FinancialApprovalRequest, 1: int}
     */
    protected static function lockAndValidateParent(?int $parentRequestId, User $submitter): array
    {
        if ($parentRequestId === null) {
            return [null, 1];
        }

        $parent = FinancialApprovalRequest::query()->lockForUpdate()->findOrFail($parentRequestId);

        if ($parent->source_type !== FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('financial.errors.unsupported_approval_source'),
            ]);
        }

        if (! $submitter->isSuperAdmin() && (int) $parent->submitted_by !== (int) $submitter->id) {
            throw new AuthorizationException(__('violations.transactions.errors.unauthorized_resubmit'));
        }

        if ($parent->status !== FinancialApprovalStatus::RETURNED) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('violations.transactions.errors.only_returned_can_resubmit'),
            ]);
        }

        // Prevent branching from any superseded returned version; only the latest returned leaf can spawn a child.
        $alreadySuperseded = FinancialApprovalRequest::query()
            ->where('parent_request_id', $parent->id)
            ->where('status', '!=', FinancialApprovalStatus::CANCELLED->value)
            ->lockForUpdate()
            ->exists();

        if ($alreadySuperseded) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('violations.transactions.errors.resubmission_already_active'),
            ]);
        }

        return [$parent, ((int) $parent->version) + 1];
    }

    protected static function findIdempotentSubmission(
        ?string $attemptKey,
        User $submitter,
        string $inputFingerprint,
    ): ?FinancialApprovalRequest {
        if (! $attemptKey) {
            return null;
        }

        $existing = FinancialApprovalRequest::query()
            ->where('submitted_by', $submitter->id)
            ->where('attempt_key', $attemptKey)
            ->where('status', '!=', FinancialApprovalStatus::CANCELLED->value)
            ->lockForUpdate()
            ->first();

        if (! $existing) {
            return null;
        }

        if ($existing->source_type !== FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION
            || ($existing->input_fingerprint !== null && $existing->input_fingerprint !== $inputFingerprint)) {
            throw ValidationException::withMessages([
                'attempt_key' => __('financial.errors.request_key_reused'),
            ]);
        }

        if (! ViolationApprovalScopeService::canViewRequest($submitter, $existing)) {
            throw new AuthorizationException(__('violations.transactions.errors.unauthorized_submit'));
        }

        return $existing->load(['companies']);
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  list<int>  $violationIds
     */
    protected static function recoverFromUniqueCollision(
        ?string $attemptKey,
        User $submitter,
        array $normalized,
        array $violationIds,
    ): ?FinancialApprovalRequest {
        if ($attemptKey === null) {
            return null;
        }

        $existing = FinancialApprovalRequest::query()
            ->where('submitted_by', $submitter->id)
            ->where('attempt_key', $attemptKey)
            ->where('status', '!=', FinancialApprovalStatus::CANCELLED->value)
            ->first();

        if (! $existing || $existing->source_type !== FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION) {
            return null;
        }

        $violations = Violation::query()->whereIn('id', $violationIds)->get()->keyBy('id');
        $data = ViolationApprovalData::fromSubmission($normalized, $violations);

        if ($existing->input_fingerprint === $data->fingerprint
            && ViolationApprovalScopeService::canViewRequest($submitter, $existing)) {
            return $existing->load(['companies']);
        }

        throw ValidationException::withMessages([
            'attempt_key' => __('financial.errors.request_key_reused'),
        ]);
    }

    protected static function persistSubmittedRequest(
        ViolationApprovalData $data,
        User $submitter,
        ?string $notes,
        ?string $attemptKey,
        ?FinancialApprovalRequest $parentRequest,
        int $version,
    ): FinancialApprovalRequest {
        $requestNumber = CodeGeneratorService::generate(
            modelClass: FinancialApprovalRequest::class,
            column: 'request_number',
            prefix: 'FAR',
            padLength: 5,
            ignoreCompany: true,
            sequenceFromMaximum: true,
        );

        $request = FinancialApprovalRequest::create([
            'request_number' => $requestNumber,
            'source_type' => FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION,
            'parent_request_id' => $parentRequest?->id,
            'payroll_month' => null,
            'version' => $version,
            'status' => FinancialApprovalStatus::PENDING_TREASURY,
            'submitted_by' => $submitter->id,
            'submitted_at' => now(),
            'employees_count' => 0,
            'total_amount' => $data->amountDecimal(),
            'notes' => $notes,
            'attempt_key' => $attemptKey,
            'input_fingerprint' => $data->fingerprint,
            'metadata' => ['violation' => $data->toArray()],
        ]);

        $request->companies()->sync([$data->companyId]);

        ViolationApprovalService::recordLog(
            request: $request,
            action: $parentRequest ? 'resubmitted' : 'submitted',
            actor: $submitter,
            actorRole: 'submitter',
            fromStatus: null,
            toStatus: FinancialApprovalStatus::PENDING_TREASURY->value,
            reason: $notes,
            context: [
                'company_id' => $data->companyId,
                'transaction_type' => $data->transactionType->value,
                'link_type' => $data->linkType,
                'total_amount' => $data->amountDecimal(),
                'parent_request_id' => $parentRequest?->id,
            ],
        );

        return $request->load(['companies']);
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    protected static function extractValidatedCompanyId(array $normalized): int
    {
        $companyId = (int) ($normalized['company_id'] ?? 0);
        if ($companyId <= 0) {
            throw ValidationException::withMessages([
                'company_id' => __('violations.transactions.errors.company_required'),
            ]);
        }

        return $companyId;
    }
}
