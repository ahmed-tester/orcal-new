<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\AssetStatsOverviewWidget;
use App\Filament\Widgets\DashboardEmptyStateWidget;
use App\Filament\Widgets\DashboardPermissionsStatWidget;
use App\Filament\Widgets\FinancialStatsOverviewWidget;
use App\Filament\Widgets\OverviewOperationalStatsWidget;
use App\Filament\Widgets\StatsOverviewWidget;
use App\Filament\Widgets\TaskStatsOverviewWidget;
use App\Services\Panel\DashboardAccessService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;

class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected const FINANCIAL_CARD_KEYS = ['treasury', 'revenue', 'daily_journals', 'payroll', 'installments'];

    protected const ASSET_CARD_KEYS = ['asset_funds', 'asset_fund_movement'];

    public string $activeTab = 'overview';

    public function mount(): void
    {
        $resolved = $this->resolveActiveTab();
        if ($resolved !== '') {
            $this->activeTab = $resolved;
        }
    }

    public function setActiveTab(string $tab): void
    {
        if (in_array($tab, $this->getAvailableTabs(), true)) {
            $this->activeTab = $tab;
        }
    }

    /**
     * @return list<string>
     */
    public function getAvailableTabs(): array
    {
        return app(DashboardAccessService::class)->getAvailableTabs(auth()->user());
    }

    public function resolveActiveTab(): string
    {
        $tabs = $this->getAvailableTabs();
        if ($tabs === []) {
            return '';
        }

        return in_array($this->activeTab, $tabs, true) ? $this->activeTab : $tabs[0];
    }

    public function shouldShowDateFilter(): bool
    {
        $user = auth()->user();
        $access = app(DashboardAccessService::class);
        $tabs = $this->getAvailableTabs();

        if ($tabs === []) {
            return $access->canViewFinancialStats($user);
        }

        return match ($this->resolveActiveTab()) {
            'finance_assets' => $access->canViewFinancialStats($user),
            'overview' => array_intersect($access->getOverviewCardKeys($user), self::FINANCIAL_CARD_KEYS) !== [],
            default => false,
        };
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                View::make('filament.pages.partials.dashboard-tabs')
                    ->viewData(fn (): array => [
                        'tabs' => $this->getAvailableTabs(),
                        'activeTab' => $this->resolveActiveTab(),
                    ])
                    ->visible(fn (): bool => $this->getAvailableTabs() !== []),
                $this->getFiltersFormContentComponent()
                    ->key('dashboard-filters-form')
                    ->visible(fn (): bool => $this->shouldShowDateFilter()),
                $this->getWidgetsContentComponent(),
            ]);
    }

    public function getWidgets(): array
    {
        $user = auth()->user();
        $access = app(DashboardAccessService::class);

        if (! $access->hasAnyDashboardStat($user)) {
            return [
                DashboardPermissionsStatWidget::class,
                DashboardEmptyStateWidget::class,
            ];
        }

        $byDomain = $access->getAvailableCardKeysByDomain($user);

        if ($this->getAvailableTabs() === []) {
            return $this->resolveDirectWidgets($byDomain);
        }

        return match ($this->resolveActiveTab()) {
            'overview' => $this->resolveOverviewWidgets($access->getOverviewCardKeys($user)),
            'employees' => $byDomain['employees'] !== [] ? [StatsOverviewWidget::class] : [],
            'tasks' => $byDomain['tasks'] !== [] ? [TaskStatsOverviewWidget::class] : [],
            'finance_assets' => $this->resolveFinanceAssetWidgets($byDomain['finance_assets']),
            default => [],
        };
    }

    /**
     * Include the active tab in each widget's Livewire key so switching tabs
     * (e.g. overview <-> finance_assets) remounts shared widgets with fresh properties.
     *
     * @param  array<WidgetConfiguration | class-string<Widget>>  $widgets
     * @param  array<string, mixed>  $data
     * @return array<Component>
     */
    public function getWidgetsSchemaComponents(array $widgets, array $data = []): array
    {
        $tab = $this->resolveActiveTab();
        $suffix = $tab !== '' ? $tab : 'direct';

        return collect(parent::getWidgetsSchemaComponents($widgets, $data))
            ->map(fn ($component) => $component->key($component->getKey(isAbsolute: false).'-'.$suffix))
            ->all();
    }

    /**
     * @param  array{employees: list<string>, tasks: list<string>, finance_assets: list<string>}  $byDomain
     * @return list<class-string|WidgetConfiguration>
     */
    protected function resolveDirectWidgets(array $byDomain): array
    {
        $financialKeys = array_values(array_intersect($byDomain['finance_assets'], self::FINANCIAL_CARD_KEYS));
        $operationalKeys = array_values(array_merge(
            $byDomain['employees'],
            $byDomain['tasks'],
            array_intersect($byDomain['finance_assets'], self::ASSET_CARD_KEYS),
        ));

        return array_values(array_filter([
            $financialKeys !== [] ? FinancialStatsOverviewWidget::class : null,
            $operationalKeys !== [] ? OverviewOperationalStatsWidget::make(['onlyKeys' => $operationalKeys]) : null,
        ]));
    }

    /**
     * @param  list<string>  $overviewKeys
     * @return list<class-string|WidgetConfiguration>
     */
    protected function resolveOverviewWidgets(array $overviewKeys): array
    {
        $financialKeys = array_values(array_intersect($overviewKeys, self::FINANCIAL_CARD_KEYS));
        $operationalKeys = array_values(array_diff($overviewKeys, $financialKeys));

        return array_values(array_filter([
            $financialKeys !== [] ? FinancialStatsOverviewWidget::make(['onlyKeys' => $financialKeys]) : null,
            $operationalKeys !== [] ? OverviewOperationalStatsWidget::make(['onlyKeys' => $operationalKeys]) : null,
        ]));
    }

    /**
     * @param  list<string>  $financeAssetKeys
     * @return list<class-string>
     */
    protected function resolveFinanceAssetWidgets(array $financeAssetKeys): array
    {
        return array_values(array_filter([
            array_intersect($financeAssetKeys, self::FINANCIAL_CARD_KEYS) !== [] ? FinancialStatsOverviewWidget::class : null,
            array_intersect($financeAssetKeys, self::ASSET_CARD_KEYS) !== [] ? AssetStatsOverviewWidget::class : null,
        ]));
    }

    public function filtersForm(Schema $schema): Schema
    {
        if (! $this->shouldShowDateFilter()) {
            return $schema->components([]);
        }

        return $schema
            ->components([
                Section::make(__('dashboard.filters.date_filter'))
                    ->description(__('dashboard.filters.date_filter_desc'))
                    ->icon('heroicon-o-funnel')
                    ->columnSpanFull()
                    ->collapsible()
                    ->columns([
                        'default' => 1,
                        'sm' => 3,
                    ])
                    ->schema([
                        Select::make('quick_range')
                            ->label(__('dashboard.filters.quick_range'))
                            ->placeholder(__('dashboard.filters.choose_range'))
                            ->options([
                                'today' => __('dashboard.filters.today'),
                                'this_week' => __('dashboard.filters.this_week'),
                                'this_month' => __('dashboard.filters.this_month'),
                                'last_month' => __('dashboard.filters.last_month'),
                                'this_quarter' => __('dashboard.filters.this_quarter'),
                                'this_year' => __('dashboard.filters.this_year'),
                                'clear' => __('dashboard.filters.all_time'),
                            ])
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set) {
                                match ($state) {
                                    'today' => [
                                        $set('startDate', now()->toDateString()),
                                        $set('endDate', now()->toDateString()),
                                    ],
                                    'this_week' => [
                                        $set('startDate', now()->startOfWeek()->toDateString()),
                                        $set('endDate', now()->endOfWeek()->toDateString()),
                                    ],
                                    'this_month' => [
                                        $set('startDate', now()->startOfMonth()->toDateString()),
                                        $set('endDate', now()->endOfMonth()->toDateString()),
                                    ],
                                    'last_month' => [
                                        $set('startDate', now()->subMonth()->startOfMonth()->toDateString()),
                                        $set('endDate', now()->subMonth()->endOfMonth()->toDateString()),
                                    ],
                                    'this_quarter' => [
                                        $set('startDate', now()->startOfQuarter()->toDateString()),
                                        $set('endDate', now()->endOfQuarter()->toDateString()),
                                    ],
                                    'this_year' => [
                                        $set('startDate', now()->startOfYear()->toDateString()),
                                        $set('endDate', now()->endOfYear()->toDateString()),
                                    ],
                                    'clear' => [
                                        $set('startDate', null),
                                        $set('endDate', null),
                                        $set('quick_range', null),
                                    ],
                                    default => null,
                                };
                            }),

                        DatePicker::make('startDate')
                            ->label(__('dashboard.filters.start_date'))
                            ->prefixIcon('heroicon-m-calendar')
                            ->native(false)
                            ->closeOnDateSelection()
                            ->maxDate(fn ($get) => $get('endDate') ?: now())
                            ->afterStateUpdated(fn (callable $set) => $set('quick_range', null)),

                        DatePicker::make('endDate')
                            ->label(__('dashboard.filters.end_date'))
                            ->prefixIcon('heroicon-m-calendar')
                            ->native(false)
                            ->closeOnDateSelection()
                            ->minDate(fn ($get) => $get('startDate'))
                            ->afterStateUpdated(fn (callable $set) => $set('quick_range', null)),
                    ]),
            ]);
    }
}
