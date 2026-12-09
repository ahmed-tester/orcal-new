<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\BuildsDashboardStatCards;
use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\DashboardManagementStatsService;
use App\Services\Panel\DashboardOperationalStatsService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;

class OverviewOperationalStatsWidget extends BaseWidget
{
    use BuildsDashboardStatCards;

    protected static ?int $sort = 3;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /** @var list<string> */
    public array $onlyKeys = [];

    public static function canView(): bool
    {
        return app(DashboardAccessService::class)->hasAnyDashboardStat(auth()->user());
    }

    protected function getStats(): array
    {
        $user = auth()->user();
        $keys = $this->onlyKeys !== []
            ? $this->onlyKeys
            : app(DashboardAccessService::class)->getOverviewCardKeys($user);

        $managementKeys = array_values(array_intersect($keys, [
            'companies',
            'saudi',
            'foreign',
            'workforce',
            'temporary_employees',
            'branches',
            'owners',
        ]));

        $operationalKeys = array_values(array_intersect($keys, [
            'my_tasks',
            'task_assignments',
            'task_bank',
            'asset_funds',
            'asset_fund_movement',
        ]));

        $stats = [];

        if ($managementKeys !== []) {
            $managementData = app(DashboardManagementStatsService::class)->getStats($user, $managementKeys);
            $stats = array_merge($stats, $this->buildManagementStats($managementData));
        }

        if ($operationalKeys !== []) {
            $operationalData = app(DashboardOperationalStatsService::class)->getStats($user, $operationalKeys);
            $stats = array_merge($stats, $this->buildOperationalStats($operationalData));
        }

        return $stats;
    }
}
