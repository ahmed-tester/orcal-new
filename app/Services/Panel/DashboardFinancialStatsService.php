<?php

namespace App\Services\Panel;

use App\Models\Company;
use App\Models\DailyJournal;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\Invoice;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class DashboardFinancialStatsService
{
    public function __construct(
        protected DashboardAccessService $accessService,
    ) {}

    /**
     * Gather authorized financial stats data.
     *
     * @param  ?list<string>  $onlyKeys
     * @return array<string, mixed>
     */
    public function getStats(?User $user, mixed $startDate = null, mixed $endDate = null, ?array $onlyKeys = null): array
    {
        [$startDate, $endDate] = $this->accessService->normalizeDateRange($startDate, $endDate);
        $wants = static fn (string $key): bool => $onlyKeys === null || in_array($key, $onlyKeys, true);

        $data = [];

        if ($wants('treasury') && ($treasury = $this->resolveTreasuryData($user, $startDate, $endDate))) {
            $data['treasury'] = $treasury;
        }

        if ($wants('revenue') && ($revenue = $this->resolveRevenueData($user, $startDate, $endDate))) {
            $data['revenue'] = $revenue;
        }

        if ($wants('payroll') && ($payroll = $this->resolvePayrollData($user, $startDate, $endDate))) {
            $data['payroll'] = $payroll;
        }

        if ($wants('installments') && ($installments = $this->resolveInstallmentsData($user, $startDate, $endDate))) {
            $data['installments'] = $installments;
        }

        return $data;
    }

    /**
     * @return ?array<string, mixed>
     */
    protected function resolveTreasuryData(?User $user, ?string $startDate, ?string $endDate): ?array
    {
        $scope = $this->accessService->resolveSourceScope($user, 'view_any_treasury_transaction', false);
        if (! $scope['allowed']) {
            return null;
        }

        $latestQuery = TreasuryTransaction::query()
            ->whereNotNull('company_id')
            ->when($endDate, fn (Builder $q) => $q->whereDate('transaction_date', '<=', $endDate));

        if (! $scope['all']) {
            $latestQuery->whereIn('company_id', $scope['company_ids']);
        }

        $latestTxIds = $latestQuery
            ->selectRaw('MAX(id) as id')
            ->groupBy('company_id')
            ->pluck('id');

        $totalBalance = $latestTxIds->isNotEmpty()
            ? (float) TreasuryTransaction::query()->whereIn('id', $latestTxIds)->sum('balance_after')
            : 0.0;

        $netFlow = null;
        if ($startDate || $endDate) {
            $periodTxQuery = TreasuryTransaction::query()
                ->whereNotNull('company_id')
                ->when(! $scope['all'], fn (Builder $q) => $q->whereIn('company_id', $scope['company_ids']))
                ->when($startDate, fn (Builder $q) => $q->whereDate('transaction_date', '>=', $startDate))
                ->when($endDate, fn (Builder $q) => $q->whereDate('transaction_date', '<=', $endDate));

            $netFlow = (float) $periodTxQuery
                ->selectRaw("COALESCE(SUM(CASE WHEN transaction_type = 'incoming' THEN amount ELSE -amount END), 0) as net")
                ->value('net');
        }

        $companyCount = $scope['all']
            ? Company::query()->count()
            : count($scope['company_ids']);

        $singleCompanyName = null;
        if (! $scope['all'] && count($scope['company_ids']) === 1) {
            $comp = Company::query()->find($scope['company_ids'][0]);
            $singleCompanyName = $comp?->trade_name ?: $comp?->name;
        }

        return [
            'balance' => $totalBalance,
            'net_flow' => $netFlow,
            'company_count' => $companyCount,
            'single_company_name' => $singleCompanyName,
            'has_period' => (bool) ($startDate || $endDate),
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    protected function resolveRevenueData(?User $user, ?string $startDate, ?string $endDate): ?array
    {
        $invoiceScope = $this->accessService->resolveSourceScope($user, 'view_any_invoice', true);
        $journalScope = $this->accessService->resolveSourceScope($user, 'view_any_daily_journal', true);

        if (! $invoiceScope['allowed'] && ! $journalScope['allowed']) {
            return null;
        }

        $useCombined = false;
        if ($invoiceScope['allowed'] && $journalScope['allowed']) {
            $commonScope = $this->accessService->intersectScopes($invoiceScope, $journalScope);
            if ($commonScope['allowed']) {
                $invoiceScope = $commonScope;
                $journalScope = $commonScope;
                $useCombined = true;
            }
        }

        $invoicesPaid = null;
        if ($invoiceScope['allowed']) {
            $invQuery = $this->accessService->applyCompanyAndDirectBranchScope(Invoice::query(), $invoiceScope)
                ->when($startDate, fn (Builder $q) => $q->whereDate('issue_date', '>=', $startDate))
                ->when($endDate, fn (Builder $q) => $q->whereDate('issue_date', '<=', $endDate));
            $invoicesPaid = (float) $invQuery->sum('paid_amount');
        }

        $dailySales = null;
        if ($useCombined || ! $invoiceScope['allowed']) {
            if ($journalScope['allowed']) {
                $journalQuery = $this->accessService->applyCompanyAndDirectBranchScope(DailyJournal::query(), $journalScope)
                    ->when($startDate, fn (Builder $q) => $q->whereDate('entry_date', '>=', $startDate))
                    ->when($endDate, fn (Builder $q) => $q->whereDate('entry_date', '<=', $endDate));
                $dailySales = (float) $journalQuery->sum('sales');
            }
        }

        return [
            'has_invoices' => $invoicesPaid !== null,
            'has_journals' => $dailySales !== null,
            'invoices_paid' => $invoicesPaid ?? 0.0,
            'daily_sales' => $dailySales ?? 0.0,
            'total' => ($invoicesPaid ?? 0.0) + ($dailySales ?? 0.0),
            'has_period' => (bool) ($startDate || $endDate),
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    protected function resolvePayrollData(?User $user, ?string $startDate, ?string $endDate): ?array
    {
        $scope = $this->accessService->resolveSourceScope($user, 'view_any_payroll_record', true);
        if (! $scope['allowed']) {
            return null;
        }

        $payrollQuery = $this->accessService->applyEmployeeRelatedScope(
            PayrollRecord::query()->where('operation_type', 'payroll'),
            $scope
        );

        if ($startDate && $endDate) {
            $payrollQuery->whereBetween('payroll_month', [$startDate, $endDate]);
        } elseif ($startDate) {
            $payrollQuery->whereDate('payroll_month', '>=', $startDate);
        } elseif ($endDate) {
            $payrollQuery->whereDate('payroll_month', '<=', $endDate);
        } else {
            $payrollQuery->whereBetween('payroll_month', [
                now()->startOfMonth()->toDateString(),
                now()->endOfMonth()->toDateString(),
            ]);
        }

        $payrollAgg = $payrollQuery
            ->selectRaw('COALESCE(SUM(net_amount), 0) as total_net, COALESCE(SUM(paid_amount), 0) as total_paid')
            ->first();

        $totalNet = (float) ($payrollAgg?->total_net ?? 0);
        $paid = (float) ($payrollAgg?->total_paid ?? 0);

        return [
            'paid' => $paid,
            'remaining' => max(0, $totalNet - $paid),
            'has_period' => (bool) ($startDate || $endDate),
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    protected function resolveInstallmentsData(?User $user, ?string $startDate, ?string $endDate): ?array
    {
        $installmentScope = $this->accessService->resolveSourceScope($user, 'view_any_installment', true);
        $paymentScope = $this->accessService->resolveSourceScope($user, 'view_any_installment_payment', true);

        if (! $installmentScope['allowed'] && ! $paymentScope['allowed']) {
            return null;
        }

        if ($startDate || $endDate) {
            $collected = null;
            if ($paymentScope['allowed']) {
                $collected = (float) $this->accessService->applyEmployeeRelatedScope(InstallmentPayment::query(), $paymentScope)
                    ->when($startDate, fn (Builder $q) => $q->whereDate('payment_date', '>=', $startDate))
                    ->when($endDate, fn (Builder $q) => $q->whereDate('payment_date', '<=', $endDate))
                    ->sum('amount');
            }

            $newContracts = null;
            if ($installmentScope['allowed']) {
                $newContracts = (float) $this->accessService->applyEmployeeRelatedScope(Installment::query(), $installmentScope)
                    ->when($startDate, fn (Builder $q) => $q->whereDate('installment_date', '>=', $startDate))
                    ->when($endDate, fn (Builder $q) => $q->whereDate('installment_date', '<=', $endDate))
                    ->sum('total_amount');
            }

            return [
                'mode' => 'period',
                'has_installments' => $newContracts !== null,
                'has_payments' => $collected !== null,
                'collected' => $collected ?? 0.0,
                'new_contracts' => $newContracts ?? 0.0,
            ];
        }

        if ($installmentScope['allowed']) {
            $agg = $this->accessService->applyEmployeeRelatedScope(Installment::query(), $installmentScope)
                ->selectRaw('COALESCE(SUM(total_amount), 0) as total_amount, COALESCE(SUM(paid_amount), 0) as total_paid, COALESCE(SUM(remaining_amount), 0) as total_remaining')
                ->first();

            return [
                'mode' => 'portfolio',
                'has_installments' => true,
                'has_payments' => $paymentScope['allowed'],
                'total_amount' => (float) ($agg?->total_amount ?? 0),
                'paid' => (float) ($agg?->total_paid ?? 0),
                'remaining' => (float) ($agg?->total_remaining ?? 0),
            ];
        }

        $totalCollected = (float) $this->accessService->applyEmployeeRelatedScope(InstallmentPayment::query(), $paymentScope)
            ->sum('amount');

        return [
            'mode' => 'payments_only',
            'has_installments' => false,
            'has_payments' => true,
            'collected' => $totalCollected,
        ];
    }
}
