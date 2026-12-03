<?php

namespace App\Filament\Widgets;

use App\Services\Panel\DashboardModulesService;
use Filament\Widgets\Widget;

class DashboardModulesWidget extends Widget
{
    protected string $view = 'filament.widgets.dashboard-modules-widget';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    public static function getSort(): int
    {
        if (StatsOverviewWidget::canView() || FinancialStatsOverviewWidget::canView()) {
            return 3;
        }

        return 1;
    }

    public static function canView(): bool
    {
        return auth()->check();
    }

    protected function getViewData(): array
    {
        $user = auth()->user();
        $resolved = app(DashboardModulesService::class)->getModuleCardsAndPermissionsFallback($user);

        return [
            'modules' => $resolved['modules'],
            'permissionsFallback' => $resolved['permissions_fallback'],
            'hasStats' => StatsOverviewWidget::canView() || FinancialStatsOverviewWidget::canView(),
        ];
    }
}
