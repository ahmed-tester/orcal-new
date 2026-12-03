<?php

namespace App\Filament\Widgets\Concerns;

use Filament\Widgets\StatsOverviewWidget\Stat;

trait BuildsDashboardStatCards
{
    /**
     * @return int | array<string, ?int> | null
     */
    protected function getColumns(): int|array|null
    {
        $count = count($this->getCachedStats());

        if ($count > 0 && $count < 3) {
            return ['@xl' => $count, '!@lg' => $count];
        }

        return parent::getColumns();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<Stat>
     */
    protected function buildManagementStats(array $data): array
    {
        return $this->mapStats($data, [
            'companies' => fn (array $item): Stat => Stat::make(__('dashboard.stats.total_companies'), $item['count'])
                ->description($item['all'] ? __('dashboard.stats.companies_desc') : __('dashboard.stats.companies_scoped_desc'))
                ->descriptionIcon('heroicon-m-building-office-2')
                ->color('primary')
                ->chart([1, 2, 1, 2, 3, 2, 3, max($item['count'], 3)]),

            'saudi' => fn (array $item, array $all): Stat => Stat::make(__('dashboard.stats.saudi_employees'), $item['count'])
                ->description(isset($all['workforce'])
                    ? __('dashboard.stats.saudization_rate', ['rate' => $all['workforce']['saudization_rate']])
                    : __('dashboard.stats.saudi_employees_desc'))
                ->descriptionIcon('heroicon-m-user-group')
                ->color('success')
                ->chart([2, 3, 4, 3, 5, 4, 6, max($item['count'], 6)]),

            'foreign' => fn (array $item): Stat => Stat::make(__('dashboard.stats.foreign_employees'), $item['count'])
                ->description(__('dashboard.stats.foreign_employees_desc'))
                ->descriptionIcon('heroicon-m-globe-alt')
                ->color('warning')
                ->chart([3, 4, 3, 5, 4, 4, 5, max($item['count'], 5)]),

            'workforce' => fn (array $item): Stat => Stat::make(__('dashboard.stats.total_workforce'), $item['total'])
                ->description(__('dashboard.stats.workforce_breakdown', [
                    'saudi' => $item['saudi'],
                    'foreign' => $item['foreign'],
                ]))
                ->descriptionIcon('heroicon-m-briefcase')
                ->color('info')
                ->chart([4, 6, 7, 6, 8, 9, 10, max($item['total'], 11)]),

            'temporary_employees' => fn (array $item): Stat => Stat::make(__('dashboard.stats.temporary_employees'), $item['count'])
                ->description($item['branch_restricted']
                    ? __('dashboard.stats.temporary_employees_scoped_desc')
                    : __('dashboard.stats.temporary_employees_desc'))
                ->descriptionIcon('heroicon-m-clock')
                ->color('info')
                ->chart([1, 1, 2, 2, 3, 2, 3, max($item['count'], 3)]),

            'branches' => fn (array $item): Stat => Stat::make(__('dashboard.stats.branches'), $item['count'])
                ->description($item['branch_restricted']
                    ? __('dashboard.stats.branches_scoped_desc')
                    : __('dashboard.stats.branches_desc'))
                ->descriptionIcon('heroicon-m-map-pin')
                ->color('info')
                ->chart([1, 2, 2, 3, 2, 3, 4, max($item['count'], 4)]),

            'owners' => fn (array $item): Stat => Stat::make(__('dashboard.stats.owners'), $item['count'])
                ->description(__('dashboard.stats.owners_desc'))
                ->descriptionIcon('heroicon-m-users')
                ->color('primary')
                ->chart([1, 1, 2, 2, 3, 2, 3, max($item['count'], 3)]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<Stat>
     */
    protected function buildOperationalStats(array $data): array
    {
        return $this->mapStats($data, [
            'my_tasks' => function (array $item): Stat {
                $isServices = ($item['mode'] ?? 'tasks') === 'services';
                $openCount = (int) $item['open'];
                $overdueCount = (int) $item['overdue'];

                return Stat::make(
                    $isServices ? __('dashboard.stats.my_open_services') : __('dashboard.stats.my_open_tasks'),
                    $openCount
                )
                    ->description($isServices
                        ? __('dashboard.stats.my_open_services_desc', ['overdue' => $overdueCount])
                        : __('dashboard.stats.my_open_tasks_desc', ['overdue' => $overdueCount]))
                    ->descriptionIcon($isServices ? 'heroicon-m-wrench-screwdriver' : 'heroicon-m-clipboard-document-check')
                    ->color($overdueCount > 0 ? 'warning' : 'success')
                    ->chart([1, 2, 2, 3, 2, 3, 4, max($openCount, 4)]);
            },

            'task_assignments' => function (array $item): Stat {
                $openCount = (int) $item['open'];
                $overdueCount = (int) $item['overdue'];

                return Stat::make(__('dashboard.stats.open_task_assignments'), $openCount)
                    ->description(__('dashboard.stats.open_task_assignments_desc', ['overdue' => $overdueCount]))
                    ->descriptionIcon('heroicon-m-clipboard-document-list')
                    ->color($overdueCount > 0 ? 'warning' : 'info')
                    ->chart([1, 2, 2, 3, 2, 3, 4, max($openCount, 4)]);
            },

            'task_bank' => fn (array $item): Stat => Stat::make(__('dashboard.stats.task_bank'), (int) $item['count'])
                ->description(__('dashboard.stats.task_bank_desc'))
                ->descriptionIcon('heroicon-m-rectangle-stack')
                ->color('primary')
                ->chart([1, 2, 3, 3, 4, 4, 5, max((int) $item['count'], 5)]),

            'asset_funds' => fn (array $item): Stat => Stat::make(__('dashboard.stats.asset_funds'), (int) $item['count'])
                ->description(__('dashboard.stats.asset_funds_desc'))
                ->descriptionIcon('heroicon-m-building-library')
                ->color('primary')
                ->chart([1, 1, 2, 2, 2, 3, 3, max((int) $item['count'], 3)]),

            'asset_fund_movement' => fn (array $item): Stat => Stat::make(__('dashboard.stats.asset_fund_movement'), (int) $item['total'])
                ->description(__('dashboard.stats.asset_fund_movement_desc', [
                    'deposits' => (int) $item['deposits'],
                    'withdrawals' => (int) $item['withdrawals'],
                ]))
                ->descriptionIcon('heroicon-m-arrows-right-left')
                ->color('info')
                ->chart([1, 2, 1, 3, 2, 3, 4, max((int) $item['total'], 4)]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, callable(array<string, mixed>, array<string, mixed>): Stat>  $builders
     * @return list<Stat>
     */
    protected function mapStats(array $data, array $builders): array
    {
        $stats = [];
        foreach ($builders as $key => $builder) {
            if (isset($data[$key])) {
                $stats[] = $builder($data[$key], $data);
            }
        }

        return $stats;
    }
}
