<?php

namespace App\Services\Installments;

use App\Enums\ApprovalStatus;
use App\Enums\FinancialCashDirection;
use App\Enums\FinancialReceiptStatus;
use App\Enums\InstallmentPaymentSource;
use App\Enums\InstallmentStatus;
use App\Enums\PaymentItemCategory;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\InstallmentSchedule;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Payroll\FinancialApprovalNotificationService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallmentApprovalExecutionService
{
    private static ?int $executingRequestId = null;

    private static ?int $executingRequestVersion = null;

    private static ?int $recalculatingInstallmentId = null;

    public static function isExecutingRequest(?int $requestId, ?int $version = null): bool
    {
        if ($requestId === null || $requestId <= 0 || static::$executingRequestId !== $requestId) {
            return false;
        }

        if ($version !== null && static::$executingRequestVersion !== $version) {
            return false;
        }

        return DB::transactionLevel() > 0;
    }

    public static function isRecalculatingInstallment(int $installmentId): bool
    {
        return $installmentId > 0
            && static::$recalculatingInstallmentId === $installmentId
            && DB::transactionLevel() > 0;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withRecalculatingInstallment(int $installmentId, callable $callback): mixed
    {
        $previous = static::$recalculatingInstallmentId;
        static::$recalculatingInstallmentId = $installmentId;

        try {
            return $callback();
        } finally {
            static::$recalculatingInstallmentId = $previous;
        }
    }

    /**
     * Final Layer 1 manager approval: executes advance disbursement or repayment atomically.
     */
    public static function approveManager(
        FinancialApprovalRequest $request,
        User $manager,
        ?string $notes = null,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        $alreadyExecuted = false;

        try {
            $executed = static::executeInTransaction($request, $manager, $notes, $expectedVersion, $alreadyExecuted);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            static::recordExecutionFailure($request, $manager, $e->getMessage());
            throw $e;
        }

        if (! $alreadyExecuted) {
            static::notifyExecuted($executed, $manager);
        }

        return $executed;
    }

    protected static function executeInTransaction(
        FinancialApprovalRequest $request,
        User $manager,
        ?string $notes,
        ?int $expectedVersion,
        bool &$alreadyExecuted,
    ): FinancialApprovalRequest {
        // Pre-resolve company ID so the unified lock order ALWAYS starts with companies.
        $initialCompanyId = InstallmentApprovalScopeService::resolveRequestCompanyId($request);

        return DB::transaction(function () use ($request, $manager, $notes, $expectedVersion, $initialCompanyId, &$alreadyExecuted): FinancialApprovalRequest {
            if ($initialCompanyId && $initialCompanyId > 0) {
                static::lockCompanyRow($initialCompanyId);
            }

            $locked = FinancialApprovalRequest::query()
                ->with(['companies:id'])
                ->lockForUpdate()
                ->findOrFail($request->id);

            InstallmentApprovalService::assertInstallmentSource($locked);
            InstallmentApprovalService::assertExpectedVersion($locked, $expectedVersion);

            if ($locked->status === FinancialApprovalStatus::EXECUTED) {
                return static::handleAlreadyExecuted($locked, $manager, $alreadyExecuted);
            }

            static::assertManagerCanExecute($locked, $manager);

            $data = InstallmentApprovalData::fromRequest($locked);
            if ($initialCompanyId !== $data->companyId) {
                static::lockCompanyRow($data->companyId);
            }

            static::$executingRequestId = (int) $locked->id;
            static::$executingRequestVersion = (int) $locked->version;

            try {
                if ($data->isAdvanceDisbursement()) {
                    $logContext = static::executeAdvanceDisbursement($locked, $data, $manager);
                } else {
                    $logContext = static::executeRepayment($locked, $data, $manager);
                }

                $locked->update([
                    'status' => FinancialApprovalStatus::EXECUTED,
                    'manager_decided_at' => now(),
                    'executed_at' => now(),
                    'last_error' => null,
                ]);

                InstallmentApprovalService::recordLog(
                    request: $locked,
                    action: 'manager_approved',
                    actor: $manager,
                    actorRole: 'department_manager',
                    fromStatus: FinancialApprovalStatus::PENDING_MANAGER->value,
                    toStatus: FinancialApprovalStatus::EXECUTED->value,
                    reason: $notes,
                    context: $logContext,
                );
            } finally {
                static::$executingRequestId = null;
                static::$executingRequestVersion = null;
            }

            return $locked->refresh()->load([
                'companies',
                'submitter',
                'treasuryReviewer',
                'installment',
                'installmentSchedule',
                'disbursedInstallment',
                'installmentPayment',
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected static function executeAdvanceDisbursement(
        FinancialApprovalRequest $locked,
        InstallmentApprovalData $data,
        User $manager,
    ): array {
        $details = $data->details;

        // Re-verify internal beneficiary employee, activity, company, and branch under lock before disbursement.
        if ($data->beneficiaryType === 'internal') {
            $lockedEmployee = Employee::query()
                ->with('user')
                ->whereKey($data->employeeId)
                ->lockForUpdate()
                ->first();

            if (! $lockedEmployee
                || ! DepartmentManagerResolverService::isActiveStatus($lockedEmployee->status)
                || ($lockedEmployee->user && ! DepartmentManagerResolverService::isActiveStatus($lockedEmployee->user->status))
                || (int) $lockedEmployee->company_id !== $data->companyId) {
                throw ValidationException::withMessages([
                    'employee_id' => __('finance.installments.approval.errors.beneficiary_changed'),
                ]);
            }

            if (array_key_exists('snapshot_branch_id', $details)) {
                $currentBranchId = $lockedEmployee->branch_id ? (int) $lockedEmployee->branch_id : null;
                $snapshotBranchId = $details['snapshot_branch_id'] !== null ? (int) $details['snapshot_branch_id'] : null;

                if ($currentBranchId !== $snapshotBranchId) {
                    throw ValidationException::withMessages([
                        'employee_id' => __('finance.installments.approval.errors.beneficiary_changed'),
                    ]);
                }
            }
        }

        $monthsCount = max(1, (int) ($details['months_count'] ?? 1));
        $scheduleAmounts = InstallmentApprovalData::buildScheduleAmountsHalalas($data->amountHalalas, $monthsCount);
        $startDueDate = Carbon::parse((string) ($details['start_due_date'] ?? $data->transactionDate));

        $scheduleDueDates = [];
        for ($index = 0; $index < $monthsCount; $index++) {
            $scheduleDueDates[] = $startDueDate->copy()->addMonthsNoOverflow($index)->toDateString();
        }
        $finalDueDateString = $scheduleDueDates[$monthsCount - 1];

        $treasuryTx = FinancialTreasuryService::post(
            companyId: $data->companyId,
            direction: FinancialCashDirection::OUTGOING,
            amount: $data->amountDecimal(),
            description: __('finance.installments.approval.descriptions.advance_disbursement', [
                'beneficiary' => $data->beneficiaryName,
                'request' => $locked->request_number,
            ]),
            metadata: [
                'source' => 'installment_advance_disbursement',
                'financial_approval_request_id' => $locked->id,
                'request_number' => $locked->request_number,
                'payment_method' => $data->paymentMethod,
                'reference_number' => $details['reference_number'] ?? null,
                'destination_reference' => $details['destination_reference'] ?? null,
                'proof_path' => $details['proof_path'] ?? null,
            ],
            executedByEmployeeId: $manager->employee?->id,
            counterparty: $data->beneficiaryName,
            category: PaymentItemCategory::INSTALLMENTS,
            transactionDate: $data->transactionDate,
        );

        $external = is_array($details['external'] ?? null) ? $details['external'] : [];

        $installment = Installment::create([
            'transaction_type' => 'advance',
            'beneficiary_type' => $data->beneficiaryType,
            'installment_date' => $data->transactionDate,
            'company_id' => $data->companyId,
            'employee_id' => $data->employeeId,
            'external_name' => $external['external_name'] ?? null,
            'external_national_id' => $external['external_national_id'] ?? null,
            'external_phone' => $external['external_phone'] ?? null,
            'external_email' => $external['external_email'] ?? null,
            'external_address' => $external['external_address'] ?? null,
            'guarantor_id' => $details['guarantor_id'] ?? null,
            'installment_type_id' => $details['installment_type_id'] ?? null,
            'total_amount' => $data->amountDecimal(),
            'down_payment' => 0,
            'monthly_amount' => InstallmentApprovalData::fromHalalas($scheduleAmounts[0]),
            'paid_amount' => 0,
            'remaining_amount' => $data->amountDecimal(),
            'months_count' => $monthsCount,
            'start_due_date' => $startDueDate->toDateString(),
            'final_due_date' => $finalDueDateString,
            'notify_employee_id' => $details['notify_employee_id'] ?? null,
            'notification_notes' => $details['notification_notes'] ?? null,
            'description' => $data->description,
            'executed_by' => $manager->employee?->id,
            'financial_approval_request_id' => $locked->id,
            'treasury_transaction_id' => $treasuryTx->id,
            'status' => InstallmentStatus::OPEN,
            'metadata' => [
                'origin' => 'approved_advance_disbursement',
                'financial_approval_request_id' => $locked->id,
                'request_number' => $locked->request_number,
                'payment_method' => $data->paymentMethod,
                'reference_number' => $details['reference_number'] ?? null,
                'destination_reference' => $details['destination_reference'] ?? null,
                'proof_path' => $details['proof_path'] ?? null,
            ],
        ]);

        foreach ($scheduleAmounts as $index => $installmentHalalas) {
            $amountDecimal = InstallmentApprovalData::fromHalalas($installmentHalalas);
            InstallmentSchedule::create([
                'installment_id' => $installment->id,
                'company_id' => $data->companyId,
                'employee_id' => $data->employeeId,
                'installment_order' => $index + 1,
                'due_date' => $scheduleDueDates[$index],
                'amount' => $amountDecimal,
                'paid_amount' => 0,
                'remaining_amount' => $amountDecimal,
                'status' => 'pending',
            ]);
        }

        // Link the created installment back to the request in the same transaction.
        $locked->update([
            'installment_id' => $installment->id,
        ]);

        return [
            'operation_type' => $data->operationType,
            'installment_id' => $installment->id,
            'installment_number' => $installment->installment_number,
            'treasury_transaction_id' => $treasuryTx->id,
            'months_count' => $monthsCount,
            'total_amount' => $data->amountDecimal(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function executeRepayment(
        FinancialApprovalRequest $locked,
        InstallmentApprovalData $data,
        User $manager,
    ): array {
        $installment = Installment::query()
            ->whereKey($data->installmentId)
            ->lockForUpdate()
            ->first();

        if (! $installment || (int) $installment->company_id !== $data->companyId
            || ($data->isDirectCash() && ((int) $installment->employee_id !== (int) $data->employeeId
                || $installment->beneficiary_name !== $data->beneficiaryName))) {
            throw ValidationException::withMessages([
                'installment_id' => __('finance.installments.approval.errors.snapshot_changed'),
            ]);
        }

        $schedule = null;
        if ($data->installmentScheduleId !== null) {
            $schedule = InstallmentSchedule::query()
                ->whereKey($data->installmentScheduleId)
                ->lockForUpdate()
                ->first();

            if (! $schedule || (int) $schedule->installment_id !== (int) $installment->id) {
                throw ValidationException::withMessages([
                    'installment_schedule_id' => __('finance.installments.approval.errors.snapshot_changed'),
                ]);
            }
        }

        // Re-verify availability excluding this request itself.
        InstallmentApprovalReservationService::assertAmountWithinAvailability(
            amountHalalas: $data->amountHalalas,
            installment: $installment,
            schedule: $schedule,
            excludeRequestId: (int) $locked->id,
        );

        if ($data->isDirectCash()) {
            $receipt = null;
            $treasuryTxId = InstallmentDirectCashService::post($locked, $data, $manager);
        } else {
            [$receipt, $treasuryTxId] = static::resolveReceipt($locked, $data, $manager);
        }

        $payment = InstallmentPayment::create([
            'company_id' => $data->companyId,
            'employee_id' => $installment->employee_id,
            'installment_id' => $installment->id,
            'installment_schedule_id' => $schedule?->id,
            'payment_type' => $installment->transaction_type ?? 'installment',
            'payment_date' => $data->transactionDate,
            'amount' => $data->amountDecimal(),
            'payment_source' => $data->isCash() ? InstallmentPaymentSource::CASH : InstallmentPaymentSource::BANK,
            'treasury_transaction_id' => $treasuryTxId,
            'payroll_record_id' => null,
            'description' => $data->description,
            'executed_by' => $manager->employee?->id,
            'financial_approval_request_id' => $locked->id,
            'financial_receipt_id' => $receipt?->id,
            'status' => ApprovalStatus::APPROVED->value,
            'metadata' => [
                'status' => ApprovalStatus::APPROVED->value,
                'approved_by' => $manager->id,
                'approved_at' => now()->toDateTimeString(),
                'financial_approval_request_id' => $locked->id,
                'request_number' => $locked->request_number,
                'financial_receipt_id' => $receipt?->id,
                'receipt_number' => $receipt?->receipt_number,
                'payment_method' => $data->paymentMethod,
            ],
        ]);

        return [
            'operation_type' => $data->operationType,
            'installment_id' => $installment->id,
            'installment_number' => $installment->installment_number,
            'installment_schedule_id' => $schedule?->id,
            'installment_payment_id' => $payment->id,
            'voucher_number' => $payment->voucher_number,
            'financial_receipt_id' => $receipt?->id,
            'receipt_number' => $receipt?->receipt_number,
            'treasury_transaction_id' => $treasuryTxId,
            'total_amount' => $data->amountDecimal(),
        ];
    }

    private static function resolveReceipt(FinancialApprovalRequest $locked, InstallmentApprovalData $data, User $manager): array
    {
        // Lock receipt last per unified lock order: companies -> request -> installment -> schedule -> receipt.
        $receipt = FinancialReceipt::query()
            ->forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, (int) $locked->id)
            ->lockForUpdate()
            ->first();

        if (! $receipt) {
            throw ValidationException::withMessages([
                'receipt' => __('finance.installments.approval.errors.receipt_missing'),
            ]);
        }

        if ((int) $receipt->company_id !== $data->companyId
            || InstallmentApprovalData::toHalalas($receipt->amount) !== $data->amountHalalas) {
            throw ValidationException::withMessages([
                'receipt' => __('finance.installments.approval.errors.receipt_amount_mismatch'),
            ]);
        }

        $treasuryTxId = null;

        if ($data->isCash()) {
            if (! $receipt->isCash() || $receipt->status !== FinancialReceiptStatus::CONFIRMED) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.cash_custody_not_confirmed'),
                ]);
            }
        } else {
            if ($receipt->isCash() || $receipt->status === FinancialReceiptStatus::REVERSED) {
                throw ValidationException::withMessages([
                    'receipt' => __('finance.installments.approval.errors.bank_receipt_invalid'),
                ]);
            }

            if ($receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION) {
                $receipt = FinancialReceiptService::confirm($receipt, [
                    'reference_number' => $data->details['reference_number'] ?? $receipt->reference_number,
                    'proof_path' => $data->details['proof_path'] ?? $receipt->proof_path,
                    'destination_type' => $data->details['destination_type'] ?? $receipt->destination_type,
                    'destination_reference' => $data->details['destination_reference'] ?? $receipt->destination_reference,
                ], $manager);
            }

            $treasuryTxId = ! empty($receipt->metadata['treasury_transaction_id'])
                ? (int) $receipt->metadata['treasury_transaction_id']
                : null;
        }

        return [$receipt, $treasuryTxId];
    }

    protected static function handleAlreadyExecuted(
        FinancialApprovalRequest $locked,
        User $manager,
        bool &$alreadyExecuted,
    ): FinancialApprovalRequest {
        if (! InstallmentApprovalScopeService::isAssignedManager($manager, $locked)
            && ! InstallmentApprovalScopeService::canViewRequest($manager, $locked)) {
            throw new AuthorizationException(__('financial.errors.unauthorized_manager_approval'));
        }

        $alreadyExecuted = true;

        return $locked->load([
            'companies',
            'submitter',
            'treasuryReviewer',
            'installment',
            'installmentSchedule',
            'disbursedInstallment',
            'installmentPayment',
        ]);
    }

    protected static function assertManagerCanExecute(FinancialApprovalRequest $locked, User $manager): void
    {
        if ($locked->status !== FinancialApprovalStatus::PENDING_MANAGER) {
            throw ValidationException::withMessages([
                'status' => __('financial.errors.request_not_pending_manager'),
            ]);
        }

        if (! InstallmentApprovalScopeService::isAssignedManager($manager, $locked)) {
            throw new AuthorizationException(__('financial.errors.unauthorized_manager_approval'));
        }
    }

    protected static function lockCompanyRow(int $companyId): void
    {
        if (! DB::table('companies')->where('id', $companyId)->lockForUpdate()->first()) {
            throw ValidationException::withMessages([
                'company_id' => __('finance.installments.approval.errors.company_required'),
            ]);
        }
    }

    protected static function notifyExecuted(FinancialApprovalRequest $executed, User $manager): void
    {
        $recipients = collect([$executed->submitter, $executed->treasuryReviewer])
            ->merge(InstallmentApprovalScopeService::findActiveSuperAdmins((int) $manager->id))
            ->filter(fn ($u) => $u instanceof User && DepartmentManagerResolverService::isActiveStatus($u->status))
            ->unique('id')
            ->values();

        if ($recipients->isNotEmpty()) {
            FinancialApprovalNotificationService::dispatch(
                $recipients,
                $executed,
                'InstallmentApprovalExecuted',
                InstallmentApprovalData::isDirectRequest($executed) ? 'direct_cash.done_title' : 'finance.installments.approval.notifications.executed_title',
                InstallmentApprovalData::isDirectRequest($executed) ? 'direct_cash.done_body' : 'finance.installments.approval.notifications.executed_body',
                'executed',
                'success',
            );
        }
    }

    protected static function recordExecutionFailure(FinancialApprovalRequest $request, User $manager, string $message): void
    {
        FinancialApprovalRequest::query()
            ->whereKey($request->id)
            ->where('status', FinancialApprovalStatus::PENDING_MANAGER->value)
            ->update(['last_error' => $message]);

        InstallmentApprovalService::recordLog(
            request: $request,
            action: 'execution_failed',
            actor: $manager,
            actorRole: 'department_manager',
            fromStatus: FinancialApprovalStatus::PENDING_MANAGER->value,
            toStatus: FinancialApprovalStatus::PENDING_MANAGER->value,
            reason: $message,
        );
    }
}
