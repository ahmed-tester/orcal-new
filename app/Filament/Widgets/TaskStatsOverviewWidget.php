<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\BuildsDashboardStatCards;
use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\DashboardOperationalStatsService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;

class TaskStatsOverviewWidget extends BaseWidget
{
    use BuildsDashboardStatCards;

    protected static ?int $sort = 3;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /** @var ?list<string> */
    public ?array $onlyKeys = null;

    public static function canView(): bool
    {
        $access = app(DashboardAccessService::class);
        $user = auth()->user();

        return $access->canViewMyTasksStat($user)
            || $access->resolveTaskAssignmentsScope($user)['allowed']
            || $access->canViewTaskBankStat($user);
    }

    protected function getStats(): array
    {
        $keys = $this->onlyKeys ?? ['my_tasks', 'task_assignments', 'task_bank'];
        $data = app(DashboardOperationalStatsService::class)->getStats(auth()->user(), $keys);

        return $data === [] ? [] : $this->buildOperationalStats($data);
    }
}
