<?php

namespace App\Services\Installments;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Resources\InstallmentPayments\InstallmentPaymentResource;
use App\Filament\Resources\Installments\InstallmentResource;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Services\Financial\Approvals\Contracts\FinancialApprovalSourceHandler;
use Illuminate\Database\Eloquent\Builder;

class InstallmentApprovalSourceHandler implements FinancialApprovalSourceHandler
{
    public function sourceType(): string
    {
        return FinancialApprovalRequest::SOURCE_INSTALLMENT;
    }

    public function sourceLabel(): string
    {
        return __('financial.approval.sources.installment');
    }

    public function sourceColor(): string
    {
        return 'success';
    }

    public function detailsHeading(FinancialApprovalRequest $request): string
    {
        return __('finance.installments.approval.details_heading', ['number' => $request->request_number]);
    }

    public function resubmitUrl(FinancialApprovalRequest $request): ?string
    {
        try {
            $payload = InstallmentApprovalData::fromRequest($request);
        } catch (\Throwable) {
            return null;
        }

        if ($payload->isAdvanceDisbursement()) {
            return InstallmentResource::getUrl('create', ['resubmit_request_id' => $request->id]);
        }

        return InstallmentPaymentResource::getUrl('create', ['resubmit_request_id' => $request->id]);
    }

    public function entryPermissions(): array
    {
        return [
            'create_installment',
            'view_any_installment',
            'create_installment_payment',
            'view_any_installment_payment',
            InstallmentApprovalScopeService::REVIEWER_PERMISSION,
        ];
    }

    public function canViewRequest(User $user, FinancialApprovalRequest $request): bool
    {
        return InstallmentApprovalScopeService::canViewRequest($user, $request);
    }

    public function applyVisibleScope(Builder $query, User $user): void
    {
        InstallmentApprovalScopeService::applyVisibleConditions($query, $user);
    }

    public function canReviewFirstStage(User $user, FinancialApprovalRequest $request): bool
    {
        return InstallmentApprovalScopeService::canReviewFirstStage($user, $request);
    }

    public function canApproveManager(User $user, FinancialApprovalRequest $request): bool
    {
        return $request->status === FinancialApprovalStatus::PENDING_MANAGER
            && InstallmentApprovalScopeService::isAssignedManager($user, $request);
    }

    public function canReroute(User $user, FinancialApprovalRequest $request): bool
    {
        return InstallmentApprovalScopeService::canReroute($user, $request);
    }

    public function approveFirstStage(FinancialApprovalRequest $request, User $reviewer, ?string $notes = null, ?int $expectedVersion = null, bool $cashReceived = false): FinancialApprovalRequest
    {
        return InstallmentApprovalService::approveFirstStage($request, $reviewer, $notes, $expectedVersion, $cashReceived);
    }

    public function approveManager(FinancialApprovalRequest $request, User $manager, ?string $notes = null, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return InstallmentApprovalService::approveManager($request, $manager, $notes, $expectedVersion);
    }

    public function reroute(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return InstallmentApprovalService::reroute($request, $actor, $reason, $expectedVersion);
    }

    public function returnRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return InstallmentApprovalService::returnRequest($request, $actor, $reason, $expectedVersion);
    }

    public function rejectRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return InstallmentApprovalService::rejectRequest($request, $actor, $reason, $expectedVersion);
    }

    public function statusLabel(FinancialApprovalRequest $request): string
    {
        if ($request->status === FinancialApprovalStatus::EXECUTED
            && ($request->metadata['installment']['operation_type'] ?? null) === InstallmentApprovalData::OPERATION_REPAYMENT) {
            return __('direct_cash.paid');
        }

        return $request->status?->getLabel() ?? (string) $request->status;
    }

    public function firstStageActionLabel(): string
    {
        return __('financial.approval.actions.approve_treasury');
    }

    public function approveManagerDescription(): string
    {
        return __('finance.installments.approval.modals.approve_manager_desc');
    }

    public function rerouteDescription(): string
    {
        return __('financial.approval.modals.reroute_desc');
    }

    public function firstStageReviewerColumnLabel(): string
    {
        return __('financial.approval.columns.treasury_reviewer');
    }
}
