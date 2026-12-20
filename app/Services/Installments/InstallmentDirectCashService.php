<?php

namespace App\Services\Installments;

use App\Enums\FinancialCashDirection;
use App\Enums\PaymentItemCategory;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\FinancialReceipt;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Services\Financial\FinancialTreasuryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class InstallmentDirectCashService
{
    private static function ensure(bool $valid): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['cash' => __('direct_cash.invalid')]);
        }
    }

    private static function verify(FinancialApprovalRequest $request, InstallmentApprovalData $data): void
    {
        self::ensure($data->isDirectCash()
            && $request->isInstallment()
            && (int) $request->installment_id === $data->installmentId
            && (int) $request->installment_schedule_id === (int) $data->installmentScheduleId
            && InstallmentApprovalData::toHalalas($request->total_amount) === $data->amountHalalas
            && InstallmentApprovalScopeService::resolveRequestCompanyId($request) === $data->companyId
            && ! FinancialReceipt::forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $request->id)->exists()
            && ! $request->installmentPayment()->exists());
    }

    private static function held(FinancialApprovalRequest $request, InstallmentApprovalData $data): array
    {
        self::verify($request, $data);
        $cash = $request->metadata['direct_cash'] ?? [];
        self::ensure(($cash['state'] ?? null) === 'held'
            && ($cash['company_id'] ?? null) === $data->companyId
            && ($cash['amount_halalas'] ?? null) === $data->amountHalalas
            && ! empty($cash['received_by']) && ! empty($cash['received_at']));

        return $cash;
    }

    private static function saveState(FinancialApprovalRequest $request, array $cash): void
    {
        $request->update(['metadata' => array_replace($request->metadata, ['direct_cash' => $cash])]);
    }

    // Called inside the approval transaction with the company and request already locked.
    public static function acknowledge(FinancialApprovalRequest $request, InstallmentApprovalData $data, User $reviewer, bool $confirmed): void
    {
        if (! $confirmed) {
            throw ValidationException::withMessages(['cash_received' => __('direct_cash.confirm_required')]);
        }

        if (isset($request->metadata['direct_cash'])) {
            self::held($request, $data);

            return;
        }

        self::verify($request, $data);
        self::saveState($request, [
            'state' => 'held',
            'company_id' => $data->companyId,
            'amount_halalas' => $data->amountHalalas,
            'origin_request_id' => $request->id,
            'origin_version' => $request->version,
            'received_at' => now()->toDateTimeString(),
            'received_by' => $reviewer->id,
            'receiver_name' => $reviewer->name,
        ]);
    }

    public static function transfer(FinancialApprovalRequest $parent, FinancialApprovalRequest $child, InstallmentApprovalData $data, User $actor): void
    {
        $previous = InstallmentApprovalData::fromRequest($parent);
        self::ensure($previous->isDirectCash() && $previous->companyId === $data->companyId
            && $previous->installmentId === $data->installmentId
            && $previous->installmentScheduleId === $data->installmentScheduleId);

        if (! isset($parent->metadata['direct_cash'])) {
            return;
        }

        $cash = self::held($parent, $previous);
        self::ensure($previous->amountHalalas === $data->amountHalalas
            && $previous->details['payer_name'] === $data->details['payer_name']);
        self::saveState($parent, array_replace($cash, ['state' => 'transferred', 'to_request_id' => $child->id]));
        self::saveState($child, array_replace($cash, ['from_request_id' => $parent->id]));
        foreach ([$parent, $child] as $request) {
            InstallmentApprovalService::recordLog($request, 'cash_transferred', $actor, 'submitter',
                $request->status->value, $request->status->value, null, [
                    'from_request_id' => $parent->id, 'to_request_id' => $child->id,
                    'received_by' => $cash['received_by'], 'amount_halalas' => $cash['amount_halalas'],
                ]);
        }
    }

    public static function post(FinancialApprovalRequest $request, InstallmentApprovalData $data, User $manager): int
    {
        self::ensure(InstallmentApprovalExecutionService::isExecutingRequest($request->id, $request->version));
        $cash = self::held($request, $data);
        $transaction = FinancialTreasuryService::post(
            companyId: $data->companyId,
            direction: FinancialCashDirection::INCOMING,
            amount: $data->amountDecimal(),
            description: __('direct_cash.description', ['request' => $request->request_number, 'contract' => $data->details['installment_number']]),
            metadata: [
                'source' => 'installment_direct_cash', 'payment_method' => 'cash',
                'financial_approval_request_id' => $request->id, 'version' => $request->version,
                'installment_id' => $data->installmentId, 'installment_schedule_id' => $data->installmentScheduleId,
                'received_by' => $cash['received_by'], 'received_at' => $cash['received_at'],
                'approved_by' => $manager->id, 'payer_name' => $data->details['payer_name'],
            ],
            executedByEmployeeId: $manager->employee?->id,
            counterparty: $data->details['payer_name'],
            category: PaymentItemCategory::INSTALLMENTS,
        );
        self::saveState($request, array_replace($cash, ['state' => 'posted', 'treasury_transaction_id' => $transaction->id]));

        return $transaction->id;
    }

    public static function canRefund(User $user, FinancialApprovalRequest $request): bool
    {
        return InstallmentApprovalData::isDirectRequest($request)
            && ($request->metadata['direct_cash']['state'] ?? null) === 'held'
            && in_array($request->status, [FinancialApprovalStatus::REJECTED, FinancialApprovalStatus::RETURNED], true)
            && InstallmentApprovalScopeService::canViewRequest($user, $request)
            && InstallmentApprovalScopeService::canSettleRejectedReceipt($user, $request, allowReturnedDirect: true)
            && ($user->isSuperAdmin() || ! $user->branch_id || $user->canAccessAllBranches()
                || (int) $request->installment?->employee?->branch_id === (int) $user->branch_id);
    }

    public static function refund(FinancialApprovalRequest $request, User $actor, string $reason, string $recipientName, string $proofPath): void
    {
        self::ensure(trim($reason) !== '' && trim($recipientName) !== ''
            && preg_match('~^private/installment-refund-proofs/[\w-]+\.[a-z0-9]+$~iD', $proofPath) === 1
            && Storage::disk('local')->exists($proofPath));
        $companyId = InstallmentApprovalData::fromRequest($request)->companyId;

        DB::transaction(function () use ($companyId, $request, $actor, $reason, $recipientName, $proofPath) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->firstOrFail();
            $locked = FinancialApprovalRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! self::canRefund($actor, $locked)) {
                throw new AuthorizationException(__('finance.installments.approval.errors.unauthorized_receipt_settlement'));
            }

            $data = InstallmentApprovalData::fromRequest($locked);
            self::ensure($companyId === $data->companyId && ! $locked->childRequests()->exists());
            $cash = self::held($locked, $data);
            $refund = ['recipient_name' => trim($recipientName), 'proof_path' => $proofPath,
                'refunded_at' => now()->toDateTimeString(), 'refunded_by' => $actor->id, 'reason' => trim($reason)];
            self::saveState($locked, array_replace($cash, ['state' => 'refunded', 'refund' => $refund]));
            InstallmentApprovalService::recordLog($locked, 'cash_refunded', $actor, 'treasury_reviewer',
                $locked->status->value, $locked->status->value, trim($reason), $refund);
        });
    }
}
