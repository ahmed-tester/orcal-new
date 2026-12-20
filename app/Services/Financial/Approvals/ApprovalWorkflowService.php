<?php

namespace App\Services\Financial\Approvals;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Installments\InstallmentApprovalSourceHandler;
use Illuminate\Database\Eloquent\Builder;

class ApprovalWorkflowService
{
    public static function canAccessResource(?User $user): bool
    {
        if (! $user || ! DepartmentManagerResolverService::isActiveStatus($user->status)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $permissions = [];
        foreach (ApprovalHandlerRegistry::all() as $handler) {
            foreach ($handler->entryPermissions() as $permission) {
                $permissions[$permission] = $permission;
            }
        }

        foreach ($permissions as $permission) {
            if ($user->checkPermissionTo($permission)) {
                return true;
            }
        }

        // Indexed O(1) lookup via far_manager_status_idx for assigned Layer 1 managers
        // without separate financial permissions.
        return FinancialApprovalRequest::query()
            ->whereIn('source_type', ApprovalHandlerRegistry::sourceTypes())
            ->where('manager_user_id', $user->id)
            ->exists();
    }

    public static function scopeVisibleRequests(Builder $query, User $user): Builder
    {
        if (! DepartmentManagerResolverService::isActiveStatus($user->status)) {
            return $query->whereRaw('1 = 0');
        }

        $handlers = ApprovalHandlerRegistry::all();
        if ($handlers === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $outer) use ($handlers, $user): void {
            $first = true;
            foreach ($handlers as $sourceType => $handler) {
                $method = $first ? 'where' : 'orWhere';
                $outer->{$method}(function (Builder $sourceScope) use ($sourceType, $handler, $user): void {
                    $sourceScope->where('source_type', $sourceType)
                        ->where(function (Builder $inner) use ($handler, $user): void {
                            $handler->applyVisibleScope($inner, $user);
                        });
                });
                $first = false;
            }
        });
    }

    public static function canViewRequest(User $user, FinancialApprovalRequest $request): bool
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return false;
        }

        return ApprovalHandlerRegistry::for($request->source_type)->canViewRequest($user, $request);
    }

    public static function canReviewFirstStage(User $user, FinancialApprovalRequest $request): bool
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return false;
        }

        return ApprovalHandlerRegistry::for($request->source_type)->canReviewFirstStage($user, $request);
    }

    public static function canApproveManager(User $user, FinancialApprovalRequest $request): bool
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return false;
        }

        return ApprovalHandlerRegistry::for($request->source_type)->canApproveManager($user, $request);
    }

    public static function canDecide(User $user, FinancialApprovalRequest $request): bool
    {
        if ($request->status === FinancialApprovalStatus::PENDING_TREASURY) {
            return static::canReviewFirstStage($user, $request);
        }

        if ($request->status === FinancialApprovalStatus::PENDING_MANAGER) {
            return static::canApproveManager($user, $request);
        }

        return false;
    }

    public static function canReroute(User $user, FinancialApprovalRequest $request): bool
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return false;
        }

        return ApprovalHandlerRegistry::for($request->source_type)->canReroute($user, $request);
    }

    public static function approveFirstStage(
        FinancialApprovalRequest $request,
        User $reviewer,
        ?string $notes = null,
        ?int $expectedVersion = null,
        bool $cashReceived = false,
    ): FinancialApprovalRequest {
        $handler = ApprovalHandlerRegistry::for($request->source_type);
        if ($handler instanceof InstallmentApprovalSourceHandler) {
            return $handler->approveFirstStage($request, $reviewer, $notes, $expectedVersion, $cashReceived);
        }

        return $handler->approveFirstStage($request, $reviewer, $notes, $expectedVersion);
    }

    public static function approveManager(
        FinancialApprovalRequest $request,
        User $manager,
        ?string $notes = null,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        return ApprovalHandlerRegistry::for($request->source_type)->approveManager($request, $manager, $notes, $expectedVersion);
    }

    public static function reroute(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        return ApprovalHandlerRegistry::for($request->source_type)->reroute($request, $actor, $reason, $expectedVersion);
    }

    public static function returnRequest(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        return ApprovalHandlerRegistry::for($request->source_type)->returnRequest($request, $actor, $reason, $expectedVersion);
    }

    public static function rejectRequest(
        FinancialApprovalRequest $request,
        User $actor,
        string $reason,
        ?int $expectedVersion = null,
    ): FinancialApprovalRequest {
        return ApprovalHandlerRegistry::for($request->source_type)->rejectRequest($request, $actor, $reason, $expectedVersion);
    }

    public static function sourceLabel(FinancialApprovalRequest $request): string
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return (string) $request->source_type;
        }

        return ApprovalHandlerRegistry::for($request->source_type)->sourceLabel();
    }

    public static function sourceColor(FinancialApprovalRequest $request): string
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return 'gray';
        }

        return ApprovalHandlerRegistry::for($request->source_type)->sourceColor();
    }

    public static function detailsHeading(FinancialApprovalRequest $request): string
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return __('financial.approval.modals.details_heading', ['number' => $request->request_number]);
        }

        return ApprovalHandlerRegistry::for($request->source_type)->detailsHeading($request);
    }

    public static function resubmitUrl(FinancialApprovalRequest $request): ?string
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return null;
        }

        return ApprovalHandlerRegistry::for($request->source_type)->resubmitUrl($request);
    }

    public static function firstStageReviewerColumnLabel(FinancialApprovalRequest $request): string
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return __('financial.approval.columns.treasury_reviewer');
        }

        return ApprovalHandlerRegistry::for($request->source_type)->firstStageReviewerColumnLabel();
    }

    public static function statusLabel(FinancialApprovalRequest $request): string
    {
        if (! ApprovalHandlerRegistry::has((string) $request->source_type)) {
            return $request->status?->getLabel() ?? (string) $request->status;
        }

        return ApprovalHandlerRegistry::for($request->source_type)->statusLabel($request);
    }

    public static function defaultActiveTab(?User $user): string
    {
        if (! $user || $user->isSuperAdminOrOwner()) {
            return 'all';
        }

        $baseQuery = static::scopeVisibleRequests(FinancialApprovalRequest::query(), $user);

        if ((clone $baseQuery)->where('status', FinancialApprovalStatus::PENDING_TREASURY->value)->exists()) {
            return 'pending_treasury';
        }

        if ((clone $baseQuery)->where('status', FinancialApprovalStatus::PENDING_MANAGER->value)->exists()) {
            return 'pending_manager';
        }

        return 'all';
    }
}
