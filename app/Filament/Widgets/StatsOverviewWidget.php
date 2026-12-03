<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\BuildsDashboardStatCards;
use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\DashboardManagementStatsService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;

class StatsOverviewWidget extends BaseWidget
{
    use BuildsDashboardStatCards;

    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /** @var ?list<string> */
    public ?array $onlyKeys = null;

    public static function canView(): bool
    {
        return app(DashboardAccessService::class)->canViewManagementStats(auth()->user());
    }

    protected function getStats(): array
    {
        $data = app(DashboardManagementStatsService::class)->getStats(auth()->user(), $this->onlyKeys);

        return $data === [] ? [] : $this->buildManagementStats($data);
    }
}
