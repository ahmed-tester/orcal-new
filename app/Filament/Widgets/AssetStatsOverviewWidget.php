<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\BuildsDashboardStatCards;
use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\DashboardOperationalStatsService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;

class AssetStatsOverviewWidget extends BaseWidget
{
    use BuildsDashboardStatCards;

    protected static ?int $sort = 4;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /** @var ?list<string> */
    public ?array $onlyKeys = null;

    public static function canView(): bool
    {
        $access = app(DashboardAccessService::class);
        $user = auth()->user();

        return $access->canViewAssetFundsStat($user) || $access->canViewAssetFundMovementStat($user);
    }

    protected function getStats(): array
    {
        $keys = $this->onlyKeys ?? ['asset_funds', 'asset_fund_movement'];
        $data = app(DashboardOperationalStatsService::class)->getStats(auth()->user(), $keys);

        return $data === [] ? [] : $this->buildOperationalStats($data);
    }
}
