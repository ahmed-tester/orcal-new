<?php

namespace App\Services\Payroll;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Services\Financial\Approvals\Contracts\FinancialApprovalSourceHandler;
use Illuminate\Database\Eloquent\Builder;

class PayrollApprovalSourceHandler implements FinancialApprovalSourceHandler
{
    public function sourceType(): string
    {
        return FinancialApprovalRequest::SOURCE_PAYROLL;
    }

    public function sourceLabel(): string
    {
        return __('financial.approval.sources.payroll');
    }

    public function sourceColor(): string
    {
        return 'info';
    }

    public function detailsHeading(FinancialApprovalRequest $request): string
    {
        return __('financial.approval.modals.details_heading', ['number' => $request->request_number]);
    }

    public function resubmitUrl(FinancialApprovalRequest $request): ?string
    {
        return null;
    }

    public function entryPermissions(): array
    {
        return [
            'view_financial_request',
            'update_treasury_transaction',
        ];
    }

    public function canViewRequest(User $user, FinancialApprovalRequest $request): bool
    {
        return PayrollApprovalScopeService::canViewRequest($user, $request);
    }

    public function applyVisibleScope(Builder $query, User $user): void
    {
        PayrollApprovalScopeService::applyVisibleConditions($query, $user);
    }

    public function canReviewFirstStage(User $user, FinancialApprovalRequest $request): bool
    {
        if ($request->status !== FinancialApprovalStatus::PENDING_TREASURY) {
            return false;
        }

        $companyIds = $request->relationLoaded('companies')
            ? $request->companies->modelKeys()
            : $request->companies()->pluck('companies.id')->all();

        return PayrollApprovalScopeService::coversAllCompanies($user, $companyIds);
    }

    public function canApproveManager(User $user, FinancialApprovalRequest $request): bool
    {
        return $request->status === FinancialApprovalStatus::PENDING_MANAGER
            && PayrollApprovalScopeService::isAssignedManager($user, $request);
    }

    public function canReroute(User $user, FinancialApprovalRequest $request): bool
    {
        return PayrollApprovalScopeService::canRerouteRequest($user, $request);
    }

    public function approveFirstStage(FinancialApprovalRequest $request, User $reviewer, ?string $notes = null, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return FinancialApprovalService::approveByTreasury($request, $reviewer, $notes);
    }

    public function approveManager(FinancialApprovalRequest $request, User $manager, ?string $notes = null, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return FinancialApprovalService::approveByManager($request, $manager, $notes);
    }

    public function reroute(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return FinancialApprovalService::rerouteRequest($request, $actor, $reason);
    }

    public function returnRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return FinancialApprovalService::returnRequest($request, $actor, $reason);
    }

    public function rejectRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return FinancialApprovalService::rejectRequest($request, $actor, $reason);
    }

    public function statusLabel(FinancialApprovalRequest $request): string
    {
        return $request->status?->getLabel() ?? (string) $request->status;
    }

    public function firstStageActionLabel(): string
    {
        return __('financial.approval.actions.approve_treasury');
    }

    public function approveManagerDescription(): string
    {
        return __('financial.approval.modals.approve_manager_desc');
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
