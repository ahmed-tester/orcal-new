<?php

namespace App\Filament\Widgets;

use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\DashboardManagementStatsService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverviewWidget extends BaseWidget
{
    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return app(DashboardAccessService::class)->canViewManagementStats(auth()->user());
    }

    protected function getStats(): array
    {
        $user = auth()->user();
        $data = app(DashboardManagementStatsService::class)->getStats($user);

        if ($data === []) {
            return [];
        }

        $stats = [];

        if (isset($data['companies'])) {
            $totalCompanies = $data['companies']['count'];
            $companiesDesc = $data['companies']['all']
                ? __('dashboard.stats.companies_desc')
                : __('dashboard.stats.companies_scoped_desc');

            $stats[] = Stat::make(__('dashboard.stats.total_companies'), $totalCompanies)
                ->description($companiesDesc)
                ->descriptionIcon('heroicon-m-building-office-2')
                ->color('primary')
                ->chart([1, 2, 1, 2, 3, 2, 3, max($totalCompanies, 3)]);
        }

        if (isset($data['saudi'])) {
            $totalSaudi = $data['saudi']['count'];
            $saudiDesc = isset($data['workforce'])
                ? __('dashboard.stats.saudization_rate', ['rate' => $data['workforce']['saudization_rate']])
                : __('dashboard.stats.saudi_employees_desc');

            $stats[] = Stat::make(__('dashboard.stats.saudi_employees'), $totalSaudi)
                ->description($saudiDesc)
                ->descriptionIcon('heroicon-m-user-group')
                ->color('success')
                ->chart([2, 3, 4, 3, 5, 4, 6, max($totalSaudi, 6)]);
        }

        if (isset($data['foreign'])) {
            $totalForeign = $data['foreign']['count'];

            $stats[] = Stat::make(__('dashboard.stats.foreign_employees'), $totalForeign)
                ->description(__('dashboard.stats.foreign_employees_desc'))
                ->descriptionIcon('heroicon-m-globe-alt')
                ->color('warning')
                ->chart([3, 4, 3, 5, 4, 4, 5, max($totalForeign, 5)]);
        }

        if (isset($data['workforce'])) {
            $totalWorkforce = $data['workforce']['total'];

            $stats[] = Stat::make(__('dashboard.stats.total_workforce'), $totalWorkforce)
                ->description(__('dashboard.stats.workforce_breakdown', [
                    'saudi' => $data['workforce']['saudi'],
                    'foreign' => $data['workforce']['foreign'],
                ]))
                ->descriptionIcon('heroicon-m-briefcase')
                ->color('info')
                ->chart([4, 6, 7, 6, 8, 9, 10, max($totalWorkforce, 11)]);
        }

        if (isset($data['branches'])) {
            $totalBranches = $data['branches']['count'];
            $branchesDesc = $data['branches']['branch_restricted']
                ? __('dashboard.stats.branches_scoped_desc')
                : __('dashboard.stats.branches_desc');

            $stats[] = Stat::make(__('dashboard.stats.branches'), $totalBranches)
                ->description($branchesDesc)
                ->descriptionIcon('heroicon-m-map-pin')
                ->color('info')
                ->chart([1, 2, 2, 3, 2, 3, 4, max($totalBranches, 4)]);
        }

        if (isset($data['owners'])) {
            $totalOwners = $data['owners']['count'];

            $stats[] = Stat::make(__('dashboard.stats.owners'), $totalOwners)
                ->description(__('dashboard.stats.owners_desc'))
                ->descriptionIcon('heroicon-m-users')
                ->color('primary')
                ->chart([1, 1, 2, 2, 3, 2, 3, max($totalOwners, 3)]);
        }

        return $stats;
    }
}
