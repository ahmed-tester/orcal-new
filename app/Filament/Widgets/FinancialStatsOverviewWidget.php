<?php

namespace App\Filament\Widgets;

use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\DashboardFinancialStatsService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FinancialStatsOverviewWidget extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 2;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = '10s';

    /** @var ?list<string> */
    public ?array $onlyKeys = null;

    public static function canView(): bool
    {
        return app(DashboardAccessService::class)->canViewFinancialStats(auth()->user());
    }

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

    protected function getStats(): array
    {
        $user = auth()->user();
        $startDate = $this->pageFilters['startDate'] ?? null;
        $endDate = $this->pageFilters['endDate'] ?? null;

        $data = app(DashboardFinancialStatsService::class)->getStats($user, $startDate, $endDate, $this->onlyKeys);

        if ($data === []) {
            return [];
        }

        $currency = __('dashboard.stats.currency');
        $stats = [];

        if (isset($data['treasury'])) {
            $stats[] = $this->buildTreasuryStat($data['treasury'], $currency);
        }

        if (isset($data['revenue'])) {
            $stats[] = $this->buildRevenueStat($data['revenue'], $currency);
        }

        if (isset($data['payroll'])) {
            $stats[] = $this->buildPayrollStat($data['payroll'], $currency);
        }

        if (isset($data['installments'])) {
            $stats[] = $this->buildInstallmentsStat($data['installments'], $currency);
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $treasury
     */
    protected function buildTreasuryStat(array $treasury, string $currency): Stat
    {
        $totalTreasuryBalance = $treasury['balance'];

        if ($treasury['has_period'] && $treasury['net_flow'] !== null) {
            $netFlow = $treasury['net_flow'];
            $flowSign = $netFlow > 0 ? '+' : '';
            $title = __('dashboard.stats.period_treasury_flow');
            $value = $flowSign.number_format($netFlow, 2).' '.$currency;
            $description = __('dashboard.stats.cumulative_balance_desc', [
                'balance' => number_format($totalTreasuryBalance, 2),
                'currency' => $currency,
            ]);
            $color = $netFlow >= 0 ? 'success' : 'danger';
        } else {
            $title = __('dashboard.stats.treasury_balance');
            $value = number_format($totalTreasuryBalance, 2).' '.$currency;
            $color = $totalTreasuryBalance >= 0 ? 'success' : 'danger';
            $description = __('dashboard.stats.treasury_balance_desc');

            if (! empty($treasury['single_company_name'])) {
                $description = $treasury['single_company_name'];
            } elseif ($treasury['company_count'] > 1) {
                $description = __('dashboard.stats.treasury_balance_scoped', [
                    'count' => $treasury['company_count'],
                ]);
            }
        }

        return Stat::make($title, $value)
            ->description($description)
            ->descriptionIcon('heroicon-m-banknotes')
            ->color($color)
            ->chart([
                max(0, $totalTreasuryBalance * 0.7),
                max(0, $totalTreasuryBalance * 0.85),
                max(0, $totalTreasuryBalance * 0.9),
                $totalTreasuryBalance,
            ]);
    }

    /**
     * @param  array<string, mixed>  $revenue
     */
    protected function buildRevenueStat(array $revenue, string $currency): Stat
    {
        $totalRevenue = $revenue['total'];

        if ($revenue['has_invoices'] && $revenue['has_journals']) {
            $title = $revenue['has_period']
                ? __('dashboard.stats.period_revenue')
                : __('dashboard.stats.total_revenue');
            $description = $revenue['has_period']
                ? __('dashboard.stats.period_revenue_desc', [
                    'inv' => number_format($revenue['invoices_paid'], 2),
                    'sales' => number_format($revenue['daily_sales'], 2),
                ])
                : __('dashboard.stats.total_revenue_desc');
        } elseif ($revenue['has_invoices']) {
            $title = $revenue['has_period']
                ? __('dashboard.stats.period_invoices_revenue')
                : __('dashboard.stats.invoices_revenue');
            $description = __('dashboard.stats.invoices_revenue_desc');
        } else {
            $title = $revenue['has_period']
                ? __('dashboard.stats.period_daily_sales')
                : __('dashboard.stats.daily_sales');
            $description = __('dashboard.stats.daily_sales_desc');
        }

        return Stat::make($title, number_format($totalRevenue, 2).' '.$currency)
            ->description($description)
            ->descriptionIcon('heroicon-m-arrow-trending-up')
            ->color('primary')
            ->chart([
                max(0, $totalRevenue * 0.5),
                max(0, $totalRevenue * 0.75),
                max(0, $totalRevenue * 0.9),
                $totalRevenue,
            ]);
    }

    /**
     * @param  array<string, mixed>  $payroll
     */
    protected function buildPayrollStat(array $payroll, string $currency): Stat
    {
        $paid = $payroll['paid'];
        $remaining = $payroll['remaining'];
        $label = $payroll['has_period']
            ? __('dashboard.stats.payroll_period')
            : __('dashboard.stats.monthly_payroll');

        return Stat::make($label, number_format($paid, 2).' '.$currency)
            ->description(__('dashboard.stats.monthly_payroll_desc', [
                'paid' => number_format($paid, 2),
                'remaining' => number_format($remaining, 2),
            ]))
            ->descriptionIcon('heroicon-m-calculator')
            ->color($remaining > 0 ? 'warning' : 'success')
            ->chart([
                max(0, $paid * 0.6),
                max(0, $paid * 0.8),
                $paid,
            ]);
    }

    /**
     * @param  array<string, mixed>  $inst
     */
    protected function buildInstallmentsStat(array $inst, string $currency): Stat
    {
        if ($inst['mode'] === 'period') {
            if ($inst['has_payments'] && $inst['has_installments']) {
                $title = __('dashboard.stats.period_installments_collected');
                $value = number_format($inst['collected'], 2).' '.$currency;
                $description = __('dashboard.stats.period_installments_desc', [
                    'new' => number_format($inst['new_contracts'], 2),
                    'currency' => $currency,
                ]);
            } elseif ($inst['has_payments']) {
                $title = __('dashboard.stats.period_installments_collected');
                $value = number_format($inst['collected'], 2).' '.$currency;
                $description = __('dashboard.stats.period_payments_only_desc');
            } else {
                $title = __('dashboard.stats.period_new_installments');
                $value = number_format($inst['new_contracts'], 2).' '.$currency;
                $description = __('dashboard.stats.period_new_installments_desc');
            }
        } elseif ($inst['mode'] === 'portfolio') {
            $title = __('dashboard.stats.installments_portfolio');
            $value = number_format($inst['total_amount'], 2).' '.$currency;
            $description = __('dashboard.stats.installments_portfolio_desc', [
                'paid' => number_format($inst['paid'], 2),
                'remaining' => number_format($inst['remaining'], 2),
            ]);
        } else {
            $title = __('dashboard.stats.installment_payments_total');
            $value = number_format($inst['collected'], 2).' '.$currency;
            $description = __('dashboard.stats.installment_payments_only_desc');
        }

        return Stat::make($title, $value)
            ->description($description)
            ->descriptionIcon('heroicon-m-clock')
            ->color('info');
    }
}
