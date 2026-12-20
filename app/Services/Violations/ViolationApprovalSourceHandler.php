<?php

namespace App\Services\Violations;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Resources\ViolationTransactions\ViolationTransactionResource;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Services\Financial\Approvals\Contracts\FinancialApprovalSourceHandler;
use Illuminate\Database\Eloquent\Builder;

class ViolationApprovalSourceHandler implements FinancialApprovalSourceHandler
{
    public function sourceType(): string
    {
        return FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION;
    }

    public function sourceLabel(): string
    {
        return __('financial.approval.sources.violation_transaction');
    }

    public function sourceColor(): string
    {
        return 'warning';
    }

    public function detailsHeading(FinancialApprovalRequest $request): string
    {
        return __('violations.transactions.approval.details_heading', ['number' => $request->request_number]);
    }

    public function resubmitUrl(FinancialApprovalRequest $request): ?string
    {
        return ViolationTransactionResource::getUrl('create', ['resubmit_request_id' => $request->id]);
    }

    public function entryPermissions(): array
    {
        return [
            'create_violation_transaction',
            'view_any_violation_transaction',
            ViolationApprovalScopeService::REVIEWER_PERMISSION,
        ];
    }

    public function canViewRequest(User $user, FinancialApprovalRequest $request): bool
    {
        return ViolationApprovalScopeService::canViewRequest($user, $request);
    }

    public function applyVisibleScope(Builder $query, User $user): void
    {
        ViolationApprovalScopeService::applyVisibleConditions($query, $user);
    }

    public function canReviewFirstStage(User $user, FinancialApprovalRequest $request): bool
    {
        return ViolationApprovalScopeService::canReviewFirstStage($user, $request);
    }

    public function canApproveManager(User $user, FinancialApprovalRequest $request): bool
    {
        return $request->status === FinancialApprovalStatus::PENDING_MANAGER
            && ViolationApprovalScopeService::isAssignedManager($user, $request);
    }

    public function canReroute(User $user, FinancialApprovalRequest $request): bool
    {
        return ViolationApprovalScopeService::canReroute($user, $request);
    }

    public function approveFirstStage(FinancialApprovalRequest $request, User $reviewer, ?string $notes = null, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return ViolationApprovalService::approveFirstStage($request, $reviewer, $notes, $expectedVersion);
    }

    public function approveManager(FinancialApprovalRequest $request, User $manager, ?string $notes = null, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return ViolationApprovalService::approveManager($request, $manager, $notes, $expectedVersion);
    }

    public function reroute(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return ViolationApprovalService::reroute($request, $actor, $reason, $expectedVersion);
    }

    public function returnRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return ViolationApprovalService::returnRequest($request, $actor, $reason, $expectedVersion);
    }

    public function rejectRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest
    {
        return ViolationApprovalService::rejectRequest($request, $actor, $reason, $expectedVersion);
    }

    public function statusLabel(FinancialApprovalRequest $request): string
    {
        if ($request->status === FinancialApprovalStatus::PENDING_TREASURY) {
            return __('violations.transactions.approval.status_pending_review');
        }

        return $request->status?->getLabel() ?? (string) $request->status;
    }

    public function firstStageActionLabel(): string
    {
        return __('violations.transactions.approval.actions.approve_review');
    }

    public function approveManagerDescription(): string
    {
        return __('violations.transactions.approval.modals.approve_manager_desc');
    }

    public function rerouteDescription(): string
    {
        return __('violations.transactions.approval.modals.reroute_desc');
    }

    public function firstStageReviewerColumnLabel(): string
    {
        return __('violations.transactions.approval.columns.reviewer');
    }
}
