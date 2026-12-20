<?php

namespace App\Services\Installments;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\InstallmentSchedule;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Services\CodeGeneratorService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\FinancialApprovalNotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallmentApprovalSubmissionService
{
    private static ?int $recordingReceiptForRequestId = null;

    public static function isRecordingReceiptForRequest(?int $requestId): bool
    {
        return $requestId !== null
            && $requestId > 0
            && static::$recordingReceiptForRequestId === $requestId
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
        return static::submit(
            operationType: InstallmentApprovalData::OPERATION_ADVANCE_DISBURSEMENT,
            input: $input,
            submitter: $submitter,
            notes: $notes,
            attemptKey: $attemptKey,
            parentRequestId: $parentRequestId,
        );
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
        return static::submit(
            operationType: InstallmentApprovalData::OPERATION_REPAYMENT,
            input: $input,
            submitter: $submitter,
            notes: $notes,
            attemptKey: $attemptKey,
            parentRequestId: $parentRequestId,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected static function submit(
        string $operationType,
        array $input,
        User $submitter,
        ?string $notes,
        ?string $attemptKey,
        ?int $parentRequestId,
    ): FinancialApprovalRequest {
        $cleanAttemptKey = $attemptKey !== null && trim($attemptKey) !== '' ? trim($attemptKey) : null;
        $preCompanyId = static::resolvePreliminaryCompanyId($operationType, $input, $parentRequestId);

        try {
            $outcome = DB::transaction(fn (): array => static::submitInTransaction(
                operationType: $operationType,
                input: $input,
                preCompanyId: $preCompanyId,
                submitter: $submitter,
                notes: $notes,
                attemptKey: $cleanAttemptKey,
                parentRequestId: $parentRequestId,
            ));
        } catch (UniqueConstraintViolationException $e) {
            if ($recovered = static::recoverFromUniqueCollision($cleanAttemptKey, $submitter)) {
                if ($operationType === InstallmentApprovalData::OPERATION_REPAYMENT) {
                    return static::replayRepayment($recovered, $input, $submitter, $parentRequestId)['request'];
                }

                return $recovered;
            }
            throw $e;
        }

        if (! $outcome['idempotent']) {
            $recipients = $outcome['reviewers']
                ->merge(InstallmentApprovalScopeService::findActiveSuperAdmins((int) $submitter->id))
                ->unique('id')
                ->values();

            if ($recipients->isNotEmpty()) {
                FinancialApprovalNotificationService::dispatch(
                    $recipients,
                    $outcome['request'],
                    'InstallmentApprovalSubmitted',
                    'finance.installments.approval.notifications.submitted_title',
                    'finance.installments.approval.notifications.submitted_body',
                    'treasury',
                    'warning',
                );
            }
        }

        return $outcome['request'];
    }

    private static function replayRepayment(FinancialApprovalRequest $prior, array $input, User $submitter, ?int $parentId): array
    {
        $invalid = ValidationException::withMessages(['attempt_key' => __('financial.errors.request_key_reused')]);
        if (! $prior->isInstallment() || (int) $prior->parent_request_id !== (int) $parentId
            || $prior->status === FinancialApprovalStatus::CANCELLED || ! InstallmentApprovalScopeService::canViewRequest($submitter, $prior)) {
            throw $invalid;
        }
        $original = InstallmentApprovalData::fromRequest($prior);
        if (! $original->isRepayment() || (int) ($input['installment_id'] ?? 0) !== $original->installmentId
            || (int) ($input['installment_schedule_id'] ?? 0) !== (int) $original->installmentScheduleId) {
            throw $invalid;
        }
        $contract = Installment::query()->lockForUpdate()->findOrFail($original->installmentId);
        InstallmentApprovalScopeService::authorizeSubmitter($submitter, $original->operationType, $original->companyId, installment: $contract);
        $input['payment_date'] ??= $input['transaction_date'] ?? $original->transactionDate;
        $input['received_at'] ??= $original->details['received_at'] ?? null;
        $input['collector_employee_id'] ??= $submitter->employee?->id;
        $candidate = InstallmentApprovalData::fromRepaymentSubmission($input, $contract, $prior->installmentSchedule,
            $original->details['snapshot_remaining_halalas'], $original->details['snapshot_schedule_remaining_halalas'], ! $original->isDirectCash());
        if ($candidate->fingerprint !== $original->fingerprint) {
            throw $invalid;
        }

        return ['request' => $prior, 'reviewers' => collect(), 'idempotent' => true];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{request: FinancialApprovalRequest, reviewers: Collection<int, User>, idempotent: bool}
     */
    protected static function submitInTransaction(
        string $operationType,
        array $input,
        ?int $preCompanyId,
        User $submitter,
        ?string $notes,
        ?string $attemptKey,
        ?int $parentRequestId,
    ): array {
        // Unified lock order step 1: companies.
        if ($preCompanyId && $preCompanyId > 0) {
            static::lockCompanyRow($preCompanyId);
        }

        if ($attemptKey && $operationType === InstallmentApprovalData::OPERATION_REPAYMENT) {
            $prior = FinancialApprovalRequest::query()->where('submitted_by', $submitter->id)
                ->where('attempt_key', $attemptKey)->lockForUpdate()->first();
            if ($prior) {
                return static::replayRepayment($prior, $input, $submitter, $parentRequestId);
            }
        }

        // Unified lock order step 2: FinancialApprovalRequest (parent if resubmitting).
        [$parentRequest, $version] = static::lockAndValidateParent($parentRequestId, $submitter, $operationType);

        if ($operationType === InstallmentApprovalData::OPERATION_ADVANCE_DISBURSEMENT) {
            return static::submitAdvanceInTransaction($input, $preCompanyId, $submitter, $notes, $attemptKey, $parentRequest, $version);
        }

        return static::submitRepaymentInTransaction($input, $preCompanyId, $submitter, $notes, $attemptKey, $parentRequest, $version);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{request: FinancialApprovalRequest, reviewers: Collection<int, User>, idempotent: bool}
     */
    protected static function submitAdvanceInTransaction(
        array $input,
        ?int $preCompanyId,
        User $submitter,
        ?string $notes,
        ?string $attemptKey,
        ?FinancialApprovalRequest $parentRequest,
        int $version,
    ): array {
        $employee = null;
        if (($input['beneficiary_type'] ?? 'internal') === 'internal' && ! empty($input['employee_id'])) {
            $employee = Employee::query()->with('user')->find((int) $input['employee_id']);
        }

        $data = InstallmentApprovalData::fromAdvanceSubmission($input, $employee);

        if ($preCompanyId !== $data->companyId) {
            static::lockCompanyRow($data->companyId);
        }

        InstallmentApprovalScopeService::authorizeSubmitter(
            submitter: $submitter,
            operationType: InstallmentApprovalData::OPERATION_ADVANCE_DISBURSEMENT,
            companyId: $data->companyId,
            employee: $employee,
        );

        if ($existing = static::findIdempotentSubmission($attemptKey, $submitter, $data->fingerprint)) {
            return ['request' => $existing, 'reviewers' => collect(), 'idempotent' => true];
        }

        $eligibleReviewers = static::requireEligibleReviewers($data->companyId, (int) $submitter->id);

        $request = static::persistSubmittedRequest($data, $submitter, $notes, $attemptKey, $parentRequest, $version);

        return ['request' => $request, 'reviewers' => $eligibleReviewers, 'idempotent' => false];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{request: FinancialApprovalRequest, reviewers: Collection<int, User>, idempotent: bool}
     */
    protected static function submitRepaymentInTransaction(
        array $input,
        ?int $preCompanyId,
        User $submitter,
        ?string $notes,
        ?string $attemptKey,
        ?FinancialApprovalRequest $parentRequest,
        int $version,
    ): array {
        $installmentId = (int) ($input['installment_id'] ?? 0);
        if ($installmentId <= 0) {
            throw ValidationException::withMessages([
                'installment_id' => __('finance.installments.approval.errors.installment_required'),
            ]);
        }

        // Unified lock order step 3: Installment.
        $installment = Installment::query()->with('employee.user')->whereKey($installmentId)->lockForUpdate()->first();
        if (! $installment) {
            throw ValidationException::withMessages([
                'installment_id' => __('finance.installments.approval.errors.installment_not_found'),
            ]);
        }

        $companyId = (int) ($installment->company_id ?? 0);
        if ($companyId <= 0) {
            throw ValidationException::withMessages([
                'company_id' => __('finance.installments.approval.errors.legacy_contract_missing_company'),
            ]);
        }

        if ($preCompanyId !== $companyId) {
            throw ValidationException::withMessages(['company_id' => __('finance.installments.approval.errors.snapshot_changed')]);
        }

        // Unified lock order step 4: InstallmentSchedule (when provided).
        $schedule = null;
        $scheduleId = ! empty($input['installment_schedule_id']) ? (int) $input['installment_schedule_id'] : null;
        if ($scheduleId !== null) {
            $schedule = InstallmentSchedule::query()->whereKey($scheduleId)->lockForUpdate()->first();
            if (! $schedule) {
                throw ValidationException::withMessages([
                    'installment_schedule_id' => __('finance.installments.approval.errors.schedule_contract_mismatch'),
                ]);
            }
        }

        InstallmentApprovalScopeService::authorizeSubmitter(
            submitter: $submitter,
            operationType: InstallmentApprovalData::OPERATION_REPAYMENT,
            companyId: $companyId,
            installment: $installment,
        );

        $parentData = $parentRequest ? InstallmentApprovalData::fromRequest($parentRequest) : null;
        $legacyCash = $parentData?->isCash() && ! $parentData->isDirectCash();
        if ($legacyCash) {
            $input['collector_employee_id'] = $parentData->details['collector_employee_id'];
            $input['received_at'] = $parentData->details['received_at'];
        } elseif (empty($input['collector_employee_id']) && $submitter->employee?->id) {
            $input['collector_employee_id'] = (int) $submitter->employee->id;
        }

        $availability = InstallmentApprovalReservationService::computeRepaymentAvailability($installment, $schedule, $parentRequest?->id);

        $data = InstallmentApprovalData::fromRepaymentSubmission(
            input: $input,
            installment: $installment,
            schedule: $schedule,
            contractRemainingHalalas: $availability['contract_remaining_halalas'],
            scheduleRemainingHalalas: $availability['schedule_remaining_halalas'],
            legacyCash: $legacyCash,
        );

        if ($parentData && ($parentData->isDirectCash() !== $data->isDirectCash() || $parentData->paymentMethod !== $data->paymentMethod)) {
            throw ValidationException::withMessages(['parent_request_id' => __('direct_cash.invalid')]);
        }

        if ($existing = static::findIdempotentSubmission($attemptKey, $submitter, $data->fingerprint)) {
            return ['request' => $existing, 'reviewers' => collect(), 'idempotent' => true];
        }

        if ($data->amountHalalas > $availability['effective_available_halalas']) {
            throw ValidationException::withMessages([
                'amount' => __('finance.installments.approval.errors.exceeds_available_remaining', [
                    'amount' => number_format(InstallmentApprovalData::fromHalalas($availability['effective_available_halalas']), 2),
                ]),
            ]);
        }

        // Validate collector employee activity, company, and scope before recording cash custody.
        if ($legacyCash) {
            InstallmentApprovalScopeService::validateCollectorForRepayment(
                submitter: $submitter,
                companyId: $data->companyId,
                collectorEmployeeId: $data->details['collector_employee_id'] ?? null,
                targetBranchId: $installment->employee?->branch_id ? (int) $installment->employee->branch_id : null,
            );
        }

        // Unified lock order step 5: FinancialReceipt (when resubmitting a returned repayment).
        $existingReceipt = null;
        if ($parentRequest && ! $data->isDirectCash()) {
            $existingReceipt = static::lockAndValidateParentReceiptForResubmit($parentRequest, $data);
        }

        // Validate bank reference uniqueness across all non-reversed non-cash receipts in the company.
        if ($data->isBank()) {
            FinancialReceiptService::assertUniqueBankReference(
                companyId: $data->companyId,
                referenceNumber: $data->details['reference_number'] ?? null,
                excludeReceiptId: $existingReceipt?->id ? (int) $existingReceipt->id : null,
            );
        }

        $eligibleReviewers = static::requireEligibleReviewers($data->companyId, (int) $submitter->id);

        $request = static::persistSubmittedRequest($data, $submitter, $notes, $attemptKey, $parentRequest, $version);

        if ($data->isDirectCash()) {
            if ($parentRequest) {
                InstallmentDirectCashService::transfer($parentRequest, $request, $data, $submitter);
            }
        } elseif ($existingReceipt) {
            static::transferReceiptToResubmittedRequest($existingReceipt, $parentRequest, $request, $data, $submitter, $notes);
        } else {
            static::recordInitialReceiptForRequest($request, $data, $submitter, $attemptKey);
        }

        return ['request' => $request->refresh()->load(['companies', 'installment', 'installmentSchedule']), 'reviewers' => $eligibleReviewers, 'idempotent' => false];
    }

    protected static function lockAndValidateParentReceiptForResubmit(
        FinancialApprovalRequest $parentRequest,
        InstallmentApprovalData $newData,
    ): FinancialReceipt {
        $parentData = InstallmentApprovalData::fromRequest($parentRequest);

        if (InstallmentPayment::query()->where('financial_approval_request_id', $parentRequest->id)->exists()) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('finance.installments.approval.errors.parent_already_paid'),
            ]);
        }

        $receipt = FinancialReceipt::query()
            ->forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, (int) $parentRequest->id)
            ->lockForUpdate()
            ->first();

        if (! $receipt) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('finance.installments.approval.errors.receipt_missing'),
            ]);
        }

        if (InstallmentPayment::query()->where('financial_receipt_id', $receipt->id)->exists()) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('finance.installments.approval.errors.parent_already_paid'),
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
                'parent_request_id' => __('financial.errors.receipt_in_handover'),
            ]);
        }

        // Core immutable fields must remain identical when transferring an existing receipt on resubmit.
        $sameCore = $parentData->companyId === $newData->companyId
            && $parentData->installmentId === $newData->installmentId
            && $parentData->installmentScheduleId === $newData->installmentScheduleId
            && $parentData->amountHalalas === $newData->amountHalalas
            && $parentData->paymentMethod === $newData->paymentMethod;

        if (! $sameCore) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('finance.installments.approval.errors.resubmit_immutable_fields_changed'),
            ]);
        }

        if ($parentData->isCash()) {
            if (! $receipt->isCash() || $receipt->status !== FinancialReceiptStatus::CONFIRMED) {
                throw ValidationException::withMessages([
                    'parent_request_id' => __('finance.installments.approval.errors.cash_custody_not_confirmed'),
                ]);
            }

            if ((int) ($parentData->details['collector_employee_id'] ?? 0) !== (int) ($newData->details['collector_employee_id'] ?? 0)
                || (string) ($parentData->details['payer_name'] ?? '') !== (string) ($newData->details['payer_name'] ?? '')) {
                throw ValidationException::withMessages([
                    'parent_request_id' => __('finance.installments.approval.errors.resubmit_immutable_fields_changed'),
                ]);
            }
        } else {
            if ($receipt->isCash() || $receipt->status !== FinancialReceiptStatus::PENDING_CONFIRMATION) {
                throw ValidationException::withMessages([
                    'parent_request_id' => __('finance.installments.approval.errors.bank_receipt_invalid'),
                ]);
            }
        }

        return $receipt;
    }

    protected static function transferReceiptToResubmittedRequest(
        FinancialReceipt $receipt,
        FinancialApprovalRequest $parentRequest,
        FinancialApprovalRequest $newRequest,
        InstallmentApprovalData $newData,
        User $submitter,
        ?string $reason,
    ): void {
        $meta = is_array($receipt->metadata) ? $receipt->metadata : [];
        $meta['transfers'][] = [
            'from_request_id' => $parentRequest->id,
            'from_request_number' => $parentRequest->request_number,
            'to_request_id' => $newRequest->id,
            'to_request_number' => $newRequest->request_number,
            'actor_id' => $submitter->id,
            'reason' => $reason,
            'transferred_at' => now()->toDateTimeString(),
        ];

        $updates = [
            'source_id' => $newRequest->id,
            'metadata' => $meta,
        ];

        if ($newData->isBank()) {
            $updates['reference_number'] = $newData->details['reference_number'] ?? $receipt->reference_number;
            $updates['destination_type'] = $newData->details['destination_type'] ?? $receipt->destination_type;
            $updates['destination_reference'] = $newData->details['destination_reference'] ?? $receipt->destination_reference;
            $updates['proof_path'] = $newData->details['proof_path'] ?? $receipt->proof_path;
        }

        $receipt->update($updates);

        InstallmentApprovalService::recordLog(
            request: $parentRequest,
            action: 'receipt_transferred',
            actor: $submitter,
            actorRole: 'submitter',
            fromStatus: $parentRequest->status->value,
            toStatus: $parentRequest->status->value,
            reason: $reason,
            context: [
                'from_request_number' => $parentRequest->request_number,
                'to_request_id' => $newRequest->id,
                'to_request_number' => $newRequest->request_number,
                'financial_receipt_id' => $receipt->id,
                'receipt_number' => $receipt->receipt_number,
            ],
        );
    }

    protected static function recordInitialReceiptForRequest(
        FinancialApprovalRequest $request,
        InstallmentApprovalData $data,
        User $submitter,
        ?string $attemptKey,
    ): FinancialReceipt {
        $receiptKey = $attemptKey
            ? 'inst-rcp:'.substr(hash('sha256', $submitter->id.':'.$attemptKey), 0, 48)
            : 'inst-rcp:'.$request->id;

        static::$recordingReceiptForRequestId = (int) $request->id;
        try {
            return FinancialReceiptService::recordFor(
                sourceType: FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL,
                sourceId: (int) $request->id,
                data: [
                    'request_key' => $receiptKey,
                    'amount' => $data->amountDecimal(),
                    'payment_method' => $data->isCash()
                        ? FinancialPaymentMethod::CASH->value
                        : FinancialPaymentMethod::BANK_TRANSFER->value,
                    'collector_employee_id' => $data->details['collector_employee_id'] ?? null,
                    'payer_name' => $data->details['payer_name'] ?? $data->beneficiaryName,
                    'received_at' => $data->details['received_at'] ?? now(),
                    'reference_number' => $data->details['reference_number'] ?? null,
                    'destination_type' => $data->details['destination_type'] ?? null,
                    'destination_reference' => $data->details['destination_reference'] ?? null,
                    'proof_path' => $data->details['proof_path'] ?? null,
                    'notes' => $data->description,
                    // Never auto-confirm non-cash receipts on submission.
                    'confirm' => false,
                ],
                user: $submitter,
            );
        } finally {
            static::$recordingReceiptForRequestId = null;
        }
    }

    /**
     * @return array{0: ?FinancialApprovalRequest, 1: int}
     */
    protected static function lockAndValidateParent(?int $parentRequestId, User $submitter, string $operationType): array
    {
        if ($parentRequestId === null) {
            return [null, 1];
        }

        $parent = FinancialApprovalRequest::query()->lockForUpdate()->findOrFail($parentRequestId);

        if ($parent->source_type !== FinancialApprovalRequest::SOURCE_INSTALLMENT) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('financial.errors.unsupported_approval_source'),
            ]);
        }

        $parentData = InstallmentApprovalData::fromRequest($parent);
        if ($parentData->operationType !== $operationType) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('finance.installments.approval.errors.resubmit_immutable_fields_changed'),
            ]);
        }

        if (! $submitter->isSuperAdmin() && (int) $parent->submitted_by !== (int) $submitter->id) {
            throw new AuthorizationException(__('finance.installments.approval.errors.unauthorized_resubmit'));
        }

        if ($parent->status !== FinancialApprovalStatus::RETURNED) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('finance.installments.approval.errors.only_returned_can_resubmit'),
            ]);
        }

        $alreadySuperseded = FinancialApprovalRequest::query()
            ->where('parent_request_id', $parent->id)
            ->where('status', '!=', FinancialApprovalStatus::CANCELLED->value)
            ->lockForUpdate()
            ->exists();

        if ($alreadySuperseded) {
            throw ValidationException::withMessages([
                'parent_request_id' => __('finance.installments.approval.errors.resubmission_already_active'),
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

        if ($existing->source_type !== FinancialApprovalRequest::SOURCE_INSTALLMENT
            || ($existing->input_fingerprint !== null && $existing->input_fingerprint !== $inputFingerprint)) {
            throw ValidationException::withMessages([
                'attempt_key' => __('financial.errors.request_key_reused'),
            ]);
        }

        if (! InstallmentApprovalScopeService::canViewRequest($submitter, $existing)) {
            throw new AuthorizationException(__('finance.installments.approval.errors.unauthorized_submit'));
        }

        return $existing->load(['companies', 'installment', 'installmentSchedule']);
    }

    protected static function recoverFromUniqueCollision(
        ?string $attemptKey,
        User $submitter,
    ): ?FinancialApprovalRequest {
        if ($attemptKey === null) {
            return null;
        }

        $existing = FinancialApprovalRequest::query()
            ->where('submitted_by', $submitter->id)
            ->where('attempt_key', $attemptKey)
            ->where('status', '!=', FinancialApprovalStatus::CANCELLED->value)
            ->first();

        if ($existing && $existing->source_type === FinancialApprovalRequest::SOURCE_INSTALLMENT
            && InstallmentApprovalScopeService::canViewRequest($submitter, $existing)) {
            return $existing->load(['companies', 'installment', 'installmentSchedule']);
        }

        return null;
    }

    /**
     * @return Collection<int, User>
     */
    protected static function requireEligibleReviewers(int $companyId, int $excludeSubmitterId): Collection
    {
        $eligible = InstallmentApprovalScopeService::findEligibleReviewers($companyId, $excludeSubmitterId);

        if ($eligible->isEmpty()) {
            $companyName = Company::query()->whereKey($companyId)->value('trade_name') ?: ('#'.$companyId);
            throw ValidationException::withMessages([
                'companies' => __('financial.errors.no_eligible_treasury_reviewer', ['companies' => $companyName]),
            ]);
        }

        return $eligible;
    }

    protected static function persistSubmittedRequest(
        InstallmentApprovalData $data,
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
            'source_type' => FinancialApprovalRequest::SOURCE_INSTALLMENT,
            'parent_request_id' => $parentRequest?->id,
            'installment_id' => $data->installmentId,
            'installment_schedule_id' => $data->installmentScheduleId,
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
            'metadata' => ['installment' => $data->toArray()],
        ]);

        $request->companies()->sync([$data->companyId]);

        InstallmentApprovalService::recordLog(
            request: $request,
            action: $parentRequest ? 'resubmitted' : 'submitted',
            actor: $submitter,
            actorRole: 'submitter',
            fromStatus: null,
            toStatus: FinancialApprovalStatus::PENDING_TREASURY->value,
            reason: $notes,
            context: [
                'company_id' => $data->companyId,
                'operation_type' => $data->operationType,
                'payment_method' => $data->paymentMethod,
                'installment_id' => $data->installmentId,
                'installment_schedule_id' => $data->installmentScheduleId,
                'total_amount' => $data->amountDecimal(),
                'parent_request_id' => $parentRequest?->id,
            ],
        );

        return $request->load(['companies', 'installment', 'installmentSchedule']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected static function resolvePreliminaryCompanyId(string $operationType, array $input, ?int $parentRequestId): ?int
    {
        if ($parentRequestId !== null) {
            $parent = FinancialApprovalRequest::query()->find($parentRequestId);
            if ($parent) {
                $id = InstallmentApprovalScopeService::resolveRequestCompanyId($parent);
                if ($id) {
                    return $id;
                }
            }
        }

        if ($operationType === InstallmentApprovalData::OPERATION_REPAYMENT && ! empty($input['installment_id'])) {
            $companyId = Installment::query()->whereKey((int) $input['installment_id'])->value('company_id');

            return is_numeric($companyId) && (int) $companyId > 0 ? (int) $companyId : null;
        }

        if (! empty($input['employee_id']) && ($input['beneficiary_type'] ?? 'internal') === 'internal') {
            $companyId = Employee::query()->whereKey((int) $input['employee_id'])->value('company_id');
            if (is_numeric($companyId) && (int) $companyId > 0) {
                return (int) $companyId;
            }
        }

        return ! empty($input['company_id']) ? (int) $input['company_id'] : null;
    }

    protected static function lockCompanyRow(int $companyId): void
    {
        DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();
    }
}
