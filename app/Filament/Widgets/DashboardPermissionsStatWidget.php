<?php

namespace App\Filament\Widgets;

use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\DashboardOperationalStatsService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class DashboardPermissionsStatWidget extends BaseWidget
{
    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        return ! app(DashboardAccessService::class)->hasAnyDashboardStat($user)
            && $user->getAllPermissions()->isNotEmpty();
    }

    protected function getStats(): array
    {
        $count = app(DashboardOperationalStatsService::class)->getMyPermissionsCount(auth()->user());

        return [
            Stat::make(__('dashboard.my_permissions.heading'), $count)
                ->description(__('dashboard.my_permissions.count_desc'))
                ->descriptionIcon('heroicon-m-shield-check')
                ->color('gray'),
        ];
    }
}
