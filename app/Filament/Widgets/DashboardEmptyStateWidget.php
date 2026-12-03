<?php

namespace App\Filament\Widgets;

use App\Services\Panel\DashboardAccessService;
use Filament\Widgets\Widget;

class DashboardEmptyStateWidget extends Widget
{
    protected string $view = 'filament.widgets.dashboard-empty-state-widget';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        return ! app(DashboardAccessService::class)->hasAnyDashboardStat($user)
            && $user->getAllPermissions()->isEmpty();
    }
}
