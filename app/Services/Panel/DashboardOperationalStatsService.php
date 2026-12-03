<?php

namespace App\Services\Panel;

use App\Enums\AssetFundStatus;
use App\Enums\AssetFundVoucherType;
use App\Enums\GeneralStatus;
use App\Enums\TaskStatus;
use App\Models\AssetFund;
use App\Models\AssetFundVoucher;
use App\Models\ServiceTransaction;
use App\Models\Task;
use App\Models\TaskAssignmentItem;
use App\Models\User;
use App\Services\Tasks\TaskAssignmentSummaryService;
use Illuminate\Database\Eloquent\Builder;

class DashboardOperationalStatsService
{
    public function __construct(
        protected DashboardAccessService $accessService,
    ) {}

    /**
     * Gather requested operational stats (tasks & asset funds) using SQL aggregates only.
     *
     * @param  ?list<string>  $onlyKeys
     * @return array<string, mixed>
     */
    public function getStats(?User $user, ?array $onlyKeys = null): array
    {
        $wants = static fn (string $key): bool => $onlyKeys === null || in_array($key, $onlyKeys, true);
        $data = [];

        if ($wants('my_tasks') && ($myTasks = $this->resolveMyTasks($user))) {
            $data['my_tasks'] = $myTasks;
        }

        if ($wants('task_assignments') && ($taskAssignments = $this->resolveTaskAssignments($user))) {
            $data['task_assignments'] = $taskAssignments;
        }

        if ($wants('task_bank') && ($taskBank = $this->resolveTaskBank($user))) {
            $data['task_bank'] = $taskBank;
        }

        if ($wants('asset_funds') && ($assetFunds = $this->resolveAssetFunds($user))) {
            $data['asset_funds'] = $assetFunds;
        }

        if ($wants('asset_fund_movement') && ($movement = $this->resolveAssetFundMovement($user))) {
            $data['asset_fund_movement'] = $movement;
        }

        return $data;
    }

    /**
     * @return ?array{mode: string, open: int, overdue: int}
     */
    protected function resolveMyTasks(?User $user): ?array
    {
        $mode = $this->accessService->resolveMyTasksMode($user);
        if ($mode === null || ! $user?->employee) {
            return null;
        }

        $employeeId = (int) $user->employee->getKey();
        $today = today()->toDateString();

        if ($mode === 'tasks') {
            $row = TaskAssignmentItem::query()
                ->whereHas('taskAssignment', fn (Builder $q) => $q->where('employee_id', $employeeId))
                ->whereIn('status', TaskStatus::employeeOpenValues())
                ->selectRaw('COUNT(*) as open_count')
                ->selectRaw(
                    'SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END) as overdue_count',
                    [$today]
                )
                ->first();

            return [
                'mode' => 'tasks',
                'open' => (int) ($row->open_count ?? 0),
                'overdue' => (int) ($row->overdue_count ?? 0),
            ];
        }

        $scope = $this->accessService->resolveSourceScope($user, 'view_any_service_transaction', true);
        if (! $scope['allowed']) {
            return null;
        }

        $query = $this->accessService->applyCompanyAndDirectBranchScope(
            ServiceTransaction::query(),
            $scope
        )
            ->where('executed_by', $employeeId)
            ->where('service_status', 'active')
            ->where(function (Builder $q): void {
                $q->whereNull('metadata->status')
                    ->orWhere('metadata->status', '!=', 'cancelled');
            });

        $row = $query
            ->selectRaw('COUNT(*) as open_count')
            ->selectRaw(
                'SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END) as overdue_count',
                [$today]
            )
            ->first();

        return [
            'mode' => 'services',
            'open' => (int) ($row->open_count ?? 0),
            'overdue' => (int) ($row->overdue_count ?? 0),
        ];
    }

    /**
     * @return ?array{open: int, overdue: int}
     */
    protected function resolveTaskAssignments(?User $user): ?array
    {
        $scope = $this->accessService->resolveTaskAssignmentsScope($user);
        if (! $scope['allowed']) {
            return null;
        }

        $today = today()->toDateString();

        $query = TaskAssignmentSummaryService::authorizedItemsQuery()
            ->whereIn('task_assignment_items.status', TaskStatus::employeeOpenValues());

        if ($scope['branch_id'] !== null) {
            $query->whereHas('taskAssignment.employee', fn (Builder $emp) => $emp->where('branch_id', $scope['branch_id']));
        }

        $row = $query
            ->selectRaw('COUNT(*) as open_count')
            ->selectRaw(
                'SUM(CASE WHEN task_assignment_items.due_date IS NOT NULL AND task_assignment_items.due_date < ? THEN 1 ELSE 0 END) as overdue_count',
                [$today]
            )
            ->first();

        return [
            'open' => (int) ($row->open_count ?? 0),
            'overdue' => (int) ($row->overdue_count ?? 0),
        ];
    }

    /**
     * @return ?array{count: int}
     */
    protected function resolveTaskBank(?User $user): ?array
    {
        if (! $this->accessService->canViewTaskBankStat($user)) {
            return null;
        }

        return [
            'count' => Task::query()
                ->where('status', GeneralStatus::ACTIVE->value)
                ->count(),
        ];
    }

    /**
     * @return ?array{count: int}
     */
    protected function resolveAssetFunds(?User $user): ?array
    {
        if (! $this->accessService->canViewAssetFundsStat($user)) {
            return null;
        }

        return [
            'count' => AssetFund::query()
                ->accessibleBy($user)
                ->where('status', AssetFundStatus::ACTIVE->value)
                ->count(),
        ];
    }

    /**
     * @return ?array{deposits: int, withdrawals: int, total: int}
     */
    protected function resolveAssetFundMovement(?User $user): ?array
    {
        if (! $this->accessService->canViewAssetFundMovementStat($user)) {
            return null;
        }

        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();

        $row = AssetFundVoucher::query()
            ->whereHas('fund', fn (Builder $q) => $q->accessibleBy($user))
            ->whereBetween('voucher_date', [$monthStart, $monthEnd])
            ->selectRaw(
                'SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) as deposits_count',
                [AssetFundVoucherType::DEPOSIT->value]
            )
            ->selectRaw(
                'SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) as withdrawals_count',
                [AssetFundVoucherType::WITHDRAWAL->value]
            )
            ->first();

        $deposits = (int) ($row->deposits_count ?? 0);
        $withdrawals = (int) ($row->withdrawals_count ?? 0);

        return [
            'deposits' => $deposits,
            'withdrawals' => $withdrawals,
            'total' => $deposits + $withdrawals,
        ];
    }

    public function getMyPermissionsCount(?User $user): int
    {
        return $user ? $user->getAllPermissions()->count() : 0;
    }
}
