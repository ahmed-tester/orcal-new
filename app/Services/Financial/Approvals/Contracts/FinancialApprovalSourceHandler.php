<?php

namespace App\Services\Financial\Approvals\Contracts;

use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

interface FinancialApprovalSourceHandler
{
    public function sourceType(): string;

    public function sourceLabel(): string;

    public function sourceColor(): string;

    public function detailsHeading(FinancialApprovalRequest $request): string;

    public function resubmitUrl(FinancialApprovalRequest $request): ?string;

    /**
     * Permissions that allow a user to enter the shared approvals screen for this source.
     *
     * @return list<string>
     */
    public function entryPermissions(): array;

    public function canViewRequest(User $user, FinancialApprovalRequest $request): bool;

    /**
     * Apply visibility constraints for this source inside an already-grouped source_type scope.
     */
    public function applyVisibleScope(Builder $query, User $user): void;

    public function canReviewFirstStage(User $user, FinancialApprovalRequest $request): bool;

    public function canApproveManager(User $user, FinancialApprovalRequest $request): bool;

    public function canReroute(User $user, FinancialApprovalRequest $request): bool;

    public function approveFirstStage(FinancialApprovalRequest $request, User $reviewer, ?string $notes = null, ?int $expectedVersion = null): FinancialApprovalRequest;

    public function approveManager(FinancialApprovalRequest $request, User $manager, ?string $notes = null, ?int $expectedVersion = null): FinancialApprovalRequest;

    public function reroute(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest;

    public function returnRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest;

    public function rejectRequest(FinancialApprovalRequest $request, User $actor, string $reason, ?int $expectedVersion = null): FinancialApprovalRequest;

    public function statusLabel(FinancialApprovalRequest $request): string;

    public function firstStageActionLabel(): string;

    public function approveManagerDescription(): string;

    public function rerouteDescription(): string;

    public function firstStageReviewerColumnLabel(): string;
}
