<?php

namespace App\Services\Installments;

use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\PaymentItemCategory;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\FinancialReceipt;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Services\Financial\Contracts\FinancialReceiptSourceConnector;
use App\Services\Operations\OperationsAuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class InstallmentReceiptConnector implements FinancialReceiptSourceConnector
{
    public function sourceType(): string
    {
        return FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL;
    }

    public function find(int $sourceId): Model
    {
        return FinancialApprovalRequest::query()
            ->where('source_type', FinancialApprovalRequest::SOURCE_INSTALLMENT)
            ->findOrFail($sourceId);
    }

    public function findLocked(int $sourceId): Model
    {
        return FinancialApprovalRequest::query()
            ->where('source_type', FinancialApprovalRequest::SOURCE_INSTALLMENT)
            ->whereKey($sourceId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function assertManaged(Model $source): void
    {
        if (! $source instanceof FinancialApprovalRequest || ! $source->isInstallment()) {
            throw ValidationException::withMessages([
                'source_type' => __('financial.errors.unsupported_source'),
            ]);
        }

        $data = InstallmentApprovalData::fromRequest($source);
        if (! $data->isRepayment() || $data->isDirectCash()) {
            throw ValidationException::withMessages([
                'source_type' => __('finance.installments.approval.errors.receipt_only_for_repayment'),
            ]);
        }
    }

    public function authorize(Model $source, string $action, ?User $user = null): User
    {
        $user ??= auth()->user();
        if (! $user) {
            throw new AuthorizationException(__('financial.errors.unauthenticated'));
        }

        /** @var FinancialApprovalRequest $source */
        $this->assertManaged($source);

        if ($action === 'record') {
            if (! InstallmentApprovalSubmissionService::isRecordingReceiptForRequest((int) $source->id)) {
                throw new AuthorizationException(__('finance.installments.approval.errors.direct_receipt_record_blocked'));
            }

            return $user;
        }

        if ($action === 'confirm') {
            // Non-cash bank receipts can ONLY be confirmed inside the manager's atomic final execution.
            if (! InstallmentApprovalExecutionService::isExecutingRequest((int) $source->id)
                || ! InstallmentApprovalScopeService::isAssignedManager($user, $source)) {
                throw new AuthorizationException(__('finance.installments.approval.errors.early_bank_confirm_blocked'));
            }

            return $user;
        }

        if ($action === 'reverse') {
            if (! InstallmentApprovalService::isSettlingRejectedReceipt((int) $source->id)
                || ! InstallmentApprovalScopeService::canSettleRejectedReceipt($user, $source)) {
                throw new AuthorizationException(__('finance.installments.approval.errors.unauthorized_receipt_settlement'));
            }

            return $user;
        }

        throw new AuthorizationException(__('financial.errors.missing_permission'));
    }

    public function companyId(Model $source): int
    {
        /** @var FinancialApprovalRequest $source */
        return (int) (InstallmentApprovalScopeService::resolveRequestCompanyId($source) ?? 0);
    }

    public function branchId(Model $source): ?int
    {
        /** @var FinancialApprovalRequest $source */
        $branchId = $source->installment?->employee?->branch_id;

        return $branchId ? (int) $branchId : null;
    }

    public function defaultCollectorEmployeeId(Model $source, User $user, array $data): ?int
    {
        /** @var FinancialApprovalRequest $source */
        $rawCollectorId = ! empty($data['collector_employee_id'])
            ? (int) $data['collector_employee_id']
            : (is_numeric($source->metadata['installment']['details']['collector_employee_id'] ?? null)
                ? (int) $source->metadata['installment']['details']['collector_employee_id']
                : ($user->employee?->id ? (int) $user->employee->id : null));

        $method = $data['payment_method'] ?? null;
        $isCash = $method instanceof FinancialPaymentMethod
            ? $method->isCash()
            : strtolower((string) $method) === 'cash';

        if (! $isCash) {
            return $rawCollectorId ?: null;
        }

        return InstallmentApprovalScopeService::validateCollectorForRepayment(
            submitter: $user,
            companyId: $this->companyId($source),
            collectorEmployeeId: $rawCollectorId,
            targetBranchId: $this->branchId($source),
        );
    }

    public function defaultPayerName(Model $source, array $data): ?string
    {
        if (! empty($data['payer_name'])) {
            return (string) $data['payer_name'];
        }

        /** @var FinancialApprovalRequest $source */
        return $source->metadata['installment']['details']['payer_name']
            ?? $source->metadata['installment']['beneficiary_name']
            ?? null;
    }

    public function handoverCategory(): PaymentItemCategory
    {
        return PaymentItemCategory::INSTALLMENTS;
    }

    public function isHandoverAllowed(Model $source, FinancialReceipt $receipt): bool
    {
        if (! $source instanceof FinancialApprovalRequest || ! $source->isInstallment()) {
            return false;
        }

        if ($source->status !== FinancialApprovalStatus::EXECUTED || InstallmentApprovalData::isDirectRequest($source)) {
            return false;
        }

        return $receipt->status === FinancialReceiptStatus::CONFIRMED && $receipt->isCash();
    }

    public function validateRecordAmount(Model $source, float $amount): void
    {
        /** @var FinancialApprovalRequest $source */
        $expectedHalalas = InstallmentApprovalData::toHalalas($source->total_amount);
        $givenHalalas = InstallmentApprovalData::toHalalas($amount);

        if ($givenHalalas <= 0 || $givenHalalas !== $expectedHalalas) {
            throw ValidationException::withMessages([
                'amount' => __('finance.installments.approval.errors.receipt_amount_mismatch'),
            ]);
        }
    }

    public function validateConfirmAmount(Model $source, FinancialReceipt $receipt): void
    {
        /** @var FinancialApprovalRequest $source */
        $expectedHalalas = InstallmentApprovalData::toHalalas($source->total_amount);
        $givenHalalas = InstallmentApprovalData::toHalalas($receipt->amount);

        if ($givenHalalas <= 0 || $givenHalalas !== $expectedHalalas) {
            throw ValidationException::withMessages([
                'amount' => __('finance.installments.approval.errors.receipt_amount_mismatch'),
            ]);
        }
    }

    public function onReceiptRecorded(Model $source, FinancialReceipt $receipt, User $user): void
    {
        /** @var FinancialApprovalRequest $source */
        OperationsAuditService::recordFor(
            model: $source,
            actionType: 'installment_receipt_recorded',
            payload: [
                'request_number' => $source->request_number,
                'receipt_number' => $receipt->receipt_number,
                'amount' => (float) $receipt->amount,
                'payment_method' => $receipt->payment_method?->value,
            ],
            userId: $user->id,
            companyId: (int) $receipt->company_id,
        );
    }

    public function onReceiptConfirmed(Model $source, FinancialReceipt $receipt, User $user): void
    {
        // Cash confirmation establishes employee custody ONLY — it never updates contract balances or executes approval.
        // Bank confirmation occurs strictly inside manager final execution.
        /** @var FinancialApprovalRequest $source */
        OperationsAuditService::recordFor(
            model: $source,
            actionType: 'installment_receipt_confirmed',
            payload: [
                'request_number' => $source->request_number,
                'receipt_number' => $receipt->receipt_number,
                'amount' => (float) $receipt->amount,
                'payment_method' => $receipt->payment_method?->value,
                'cash_custody_only' => $receipt->isCash(),
            ],
            userId: $user->id,
            companyId: (int) $receipt->company_id,
        );
    }

    public function onReceiptReversed(Model $source, FinancialReceipt $receipt, string $reason, ?User $user = null): void
    {
        /** @var FinancialApprovalRequest $source */
        OperationsAuditService::recordFor(
            model: $source,
            actionType: 'installment_receipt_reversed',
            payload: [
                'request_number' => $source->request_number,
                'receipt_number' => $receipt->receipt_number,
                'amount' => (float) $receipt->amount,
                'reason' => $reason,
            ],
            userId: $user?->id ?? auth()->id(),
            companyId: (int) $receipt->company_id,
        );
    }

    public function onHandoverChanged(Model $source): void
    {
        // Handover state is tracked directly via FinancialReceipt::handoverItems() and CashHandover records.
    }
}
