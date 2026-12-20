<?php

namespace App\Services\Performance;

use App\Enums\InstallmentStatus;
use App\Filament\Resources\Violations\Pages\ViolationsSummary;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\InstallmentSchedule;
use App\Models\Payroll\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Models\TaskAssignment;
use App\Models\ViolationTransaction;
use App\Services\Panel\FilterBarService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class CompanySummaryOverviewService
{
    /**
     * Build the simplified executive summary payload for either the general scope
     * or a specific selected department.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<int>  $authorizedCompanies
     * @return array<string, mixed>
     */
    public static function build(
        array $filters,
        array $authorizedCompanies,
        int|string|null $departmentId = null
    ): array {
        $isSupervisor = CompanyDepartmentPerformanceService::isSupervisorViewer();
        $isDepartmentScoped = $departmentId !== null || $isSupervisor;

        $canTasks = Gate::allows('viewAny', TaskAssignment::class);
        $canServices = Gate::allows('viewAny', ServiceTransaction::class);
        $canDeficiencies = $canServices;
        $canOperationalScore = $canTasks && $canDeficiencies;

        $stats = ($canTasks || $canServices)
            ? CompanyDepartmentPerformanceService::getOverallStats($filters, null, $departmentId)
            : (object) ['employees_count' => 0, 'task_completion_rate' => null, 'on_time_rate' => null];
        $scope = ViolationScoreScope::load($filters, is_numeric($departmentId));
        $score = ($canTasks || $canDeficiencies)
            ? PerformanceScoreService::getScore($filters, null, $departmentId, $canTasks, $canDeficiencies, $scope)
            : (object) ['available' => false, 'score' => null, 'total_deduction' => 0, 'violations_included' => false, 'violations_excluded_reason' => null, 'deductions' => collect()];
        $hasViolationsInScope = $scope->hasViolations(null, $departmentId);
        $hasOperationalActivity = $canOperationalScore && self::hasOperationalActivity($stats, $score, $hasViolationsInScope);

        $canPayroll = Gate::allows('viewAny', PayrollRecord::class);
        $canDebts = ! $isSupervisor && Gate::allows('viewAny', Debt::class);
        $canViolations = ! $isSupervisor && ViolationsSummary::canAccess();
        $canEmployeeCompliance = Gate::allows('viewAny', Employee::class);
        $canCompanyCompliance = ! $isSupervisor && Gate::allows('viewAny', Company::class);

        $financial = ($canPayroll || (! $isDepartmentScoped && $canDebts))
            ? CompanyFinancialPerformanceService::overview($filters, $authorizedCompanies, null, $departmentId, false)
            : ['treasury' => null, 'groups' => []];

        $companyDebts = null;
        if ($isDepartmentScoped && $departmentId !== null && $canDebts) {
            $companyDebts = CompanyFinancialPerformanceService::debtsOverview($filters, $authorizedCompanies);
        }

        $companyFilters = $filters;
        if (is_numeric($departmentId)) {
            $companyFilters['company_id'] = ($scope->companies[(int) $departmentId] ?? []) ?: [0];
        }
        $violations = $canViolations ? self::violationsCard($companyFilters) : null;
        $installments = self::canViewInstallments()
            ? self::installmentsCard($companyFilters, $authorizedCompanies)
            : null;
        $compliance = ($canEmployeeCompliance || $canCompanyCompliance)
            ? CompanyCompliancePerformanceService::getStats($filters, null, $departmentId)
            : null;

        $companyCompliance = null;
        if ($departmentId !== null && $canCompanyCompliance) {
            $companyComplianceStats = CompanyCompliancePerformanceService::getStats($filters);
            $companyCompliance = [
                'licenses' => $companyComplianceStats['licenses'] ?? null,
                'subscriptions' => $companyComplianceStats['subscriptions'] ?? null,
            ];
        }

        return [
            'is_supervisor' => $isSupervisor,
            'is_department_view' => $departmentId !== null,
            'stats' => $stats,
            'score' => $score,
            'has_operational_activity' => $hasOperationalActivity,
            'cards' => [
                'tasks_deficiencies' => ($canTasks || $canDeficiencies)
                    ? self::tasksDeficienciesCard($stats, $score, $departmentId, $canTasks, $canDeficiencies)
                    : null,
                'collection_debts' => self::collectionDebtsCard(
                    $financial['groups']['collection'] ?? null,
                    ! $isDepartmentScoped ? ($financial['groups']['debts'] ?? null) : null,
                    $canPayroll,
                    ! $isDepartmentScoped && $canDebts,
                    $departmentId,
                ),
                'violations' => $isDepartmentScoped ? null : $violations,
                'installments' => $isDepartmentScoped ? null : $installments,
                'payroll' => $canPayroll
                    ? self::payrollCard($financial['groups']['payroll'] ?? null, $departmentId)
                    : null,
                'compliance' => $compliance !== null
                    ? self::complianceCard($compliance, $canEmployeeCompliance, ! $isDepartmentScoped && $canCompanyCompliance, $departmentId)
                    : null,
                'on_time' => $canServices
                    ? self::onTimeCard($stats, $departmentId)
                    : null,
            ],
            'company_level' => $departmentId !== null ? [
                'debts' => $canDebts && $companyDebts !== null ? self::debtsBlock($companyDebts) : null,
                'violations' => $violations,
                'installments' => $installments,
                'compliance' => $companyCompliance !== null ? self::companyComplianceBlock($companyCompliance) : null,
            ] : null,
        ];
    }

    private static function hasOperationalActivity(object $stats, object $score, bool $hasViolations = false): bool
    {
        return ($stats->active_services ?? 0) > 0
            || ($stats->completed_services ?? 0) > 0
            || ($stats->overdue_services ?? 0) > 0
            || ($stats->open_deficiencies ?? 0) > 0
            || ($stats->task_due_in_period ?? 0) > 0
            || ($stats->task_completed_in_period ?? 0) > 0
            || $hasViolations
            || ($score->total_deduction ?? 0) > 0;
    }

    private static function tasksDeficienciesCard(
        object $stats,
        object $score,
        int|string|null $departmentId,
        bool $canTasks = true,
        bool $canDeficiencies = true
    ): array {
        $overdueDeficiencies = (int) ($score->deductions?->firstWhere('key', 'overdue_deficiencies')?->count ?? 0);
        $overdueTasks = (int) ($score->deductions?->firstWhere('key', 'overdue_tasks')?->count ?? 0);
        $deptArg = self::jsArg($departmentId);

        return [
            'can_tasks' => $canTasks,
            'can_deficiencies' => $canDeficiencies,
            'rate' => $canTasks ? $stats->task_completion_rate : null,
            'action' => $canTasks ? "openStatement('tasks', 'completed', null, {$deptArg})" : null,
            'task_due' => (int) ($stats->task_due_in_period ?? 0),
            'task_completed' => (int) ($stats->task_completed_in_period ?? 0),
            'task_overdue' => $overdueTasks,
            'open_deficiencies' => (int) ($stats->open_deficiencies ?? 0),
            'overdue_deficiencies' => $overdueDeficiencies,
            'actions' => [
                'due' => "openStatement('tasks', 'due', null, {$deptArg})",
                'completed' => "openStatement('tasks', 'completed', null, {$deptArg})",
                'tasks_overdue' => "openStatement('tasks', 'score_overdue', null, {$deptArg})",
                'deficiencies_open' => "openStatement('deficiencies', 'all', null, {$deptArg})",
                'deficiencies_overdue' => "openStatement('deficiencies', 'score_overdue', null, {$deptArg})",
            ],
        ];
    }

    private static function collectionDebtsCard(
        ?array $collection,
        ?array $debts,
        bool $canCollection,
        bool $canDebts,
        int|string|null $departmentId
    ): ?array {
        if (! $canCollection && ! $canDebts) {
            return null;
        }

        $deptArg = self::jsArg($departmentId);
        $collectionBlock = null;
        if ($canCollection && $collection !== null) {
            $rates = CompanyFinancialPerformanceService::indicatorRates('collection', $collection);
            $collectionBlock = [
                'rate' => $rates['collection_paid'] ?? null,
                'net' => (float) ($collection['collection_net'] ?? 0),
                'paid' => (float) ($collection['collection_paid'] ?? 0),
                'remaining' => (float) ($collection['collection_remaining'] ?? 0),
                'action' => "openStatement('financial', 'collection_remaining', null, {$deptArg})",
            ];
        }

        return [
            'collection' => $collectionBlock,
            'debts' => $canDebts && $debts !== null ? self::debtsBlock($debts) : null,
        ];
    }

    private static function debtsBlock(array $debts): array
    {
        $rates = CompanyFinancialPerformanceService::indicatorRates('debts', $debts);

        return [
            'rate' => $rates['debt_paid'] ?? null,
            'total' => (float) ($debts['debt_total'] ?? 0),
            'paid' => (float) ($debts['debt_paid'] ?? 0),
            'remaining' => (float) ($debts['debt_remaining'] ?? 0),
            'overdue' => (float) ($debts['debt_overdue'] ?? 0),
            'action' => "openStatement('financial', 'debt_remaining')",
            'overdue_action' => "openStatement('financial', 'debt_overdue')",
        ];
    }

    private static function installmentsCard(array $filters, array $authorizedCompanies): array
    {
        [$contracts, $payments] = self::installmentQueries($filters, $authorizedCompanies);
        $collected = (float) $payments->sum('amount');
        $totals = self::withOverdueBalance($contracts)
            ->selectRaw('COALESCE(SUM(total_amount), 0) AS amount, COALESCE(SUM(down_payment), 0) AS down,
                COALESCE(SUM(remaining_amount), 0) AS unpaid, COALESCE(SUM(overdue_balance), 0) AS overdue')
            ->toBase()->first();
        $net = max(0.0, round($totals->amount - $totals->down, 2));

        return [
            'amount' => (float) $totals->amount,
            'down' => (float) $totals->down,
            'collected' => $collected,
            'remaining' => (float) $totals->unpaid,
            'overdue' => (float) $totals->overdue,
            'rate' => $net > 0 ? min(100.0, round(100 * $collected / $net, 2)) : null,
        ];
    }

    /**
     * Net installment amount and collected payments per company, or null when the viewer may not see installments.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<int>  $authorizedCompanies
     * @return array<int, array{net: float, collected: float}>|null
     */
    public static function installmentTotalsByCompany(array $filters, array $authorizedCompanies): ?array
    {
        if (! self::canViewInstallments()) {
            return null;
        }

        [$contracts, $payments] = self::installmentQueries($filters, $authorizedCompanies);
        $totals = [];

        foreach ($contracts->toBase()->reorder()
            ->selectRaw('installments.company_id, COALESCE(SUM(total_amount), 0) as amount, COALESCE(SUM(down_payment), 0) as down')
            ->groupBy('installments.company_id')->get() as $row) {
            $totals[(int) $row->company_id] = [
                'net' => max(0.0, round((float) $row->amount - (float) $row->down, 2)),
                'collected' => 0.0,
            ];
        }

        foreach ($payments->toBase()->reorder()
            ->selectRaw('installment_payments.company_id, COALESCE(SUM(amount), 0) as collected')
            ->groupBy('installment_payments.company_id')->get() as $row) {
            $totals[(int) $row->company_id]['net'] ??= 0.0;
            $totals[(int) $row->company_id]['collected'] = (float) $row->collected;
        }

        return $totals;
    }

    private static function canViewInstallments(): bool
    {
        return ! CompanyDepartmentPerformanceService::isSupervisorViewer()
            && Gate::allows('viewAny', Installment::class)
            && Gate::allows('viewAny', InstallmentPayment::class);
    }

    public static function authorizeInstallmentStatement(string $type): void
    {
        abort_unless(self::canViewInstallments(), 403);
        abort_unless(in_array($type, ['amount', 'down', 'collected', 'remaining', 'overdue'], true), 404);
    }

    public static function installmentStatement(array $filters, array $authorizedCompanies, string $type): Builder
    {
        self::authorizeInstallmentStatement($type);
        [$contracts, $payments] = self::installmentQueries($filters, $authorizedCompanies);
        if ($type === 'collected') {
            return $payments->with(['company', 'installment.employee.user'])->orderByDesc('payment_date')->orderByDesc('id');
        }

        $query = match ($type) {
            'down' => $contracts->where('down_payment', '>', 0),
            'remaining' => $contracts->where('remaining_amount', '>', 0),
            'overdue' => self::withOverdueBalance($contracts)->where('overdue_balance', '>', 0),
            default => $contracts,
        };

        return $query->with(['company', 'employee.user'])->orderByDesc('installment_date')->orderByDesc('id');
    }

    private static function installmentQueries(array $filters, array $authorizedCompanies): array
    {
        $companies = array_intersect($authorizedCompanies, CompanyDepartmentPerformanceService::getAuthorizedCompanyIds());
        if (filled($filters['company_id'] ?? null)) {
            $companies = array_intersect($companies, (array) $filters['company_id']);
        }
        $branch = CompanyDepartmentPerformanceService::resolveBranchId($filters);
        $dates = array_intersect_key($filters, array_flip(['date_from', 'date_to']));
        $contracts = Installment::query()
            ->whereIn('installments.company_id', $companies)
            ->where('installments.status', '<>', InstallmentStatus::CANCELLED->value)
            ->when($branch, fn (Builder $q) => $q->whereHas('employee', fn (Builder $employee) => $employee->where('branch_id', $branch)));
        $payments = InstallmentPayment::query()
            ->whereIn('company_id', $companies)
            ->whereHas('installment', fn (Builder $q) => $q->mergeConstraintsFrom($contracts)
                ->whereColumn('installments.company_id', 'installment_payments.company_id'))
            ->when($branch, fn (Builder $q) => $q->whereHas('employee', fn (Builder $employee) => $employee->where('branch_id', $branch)));

        return [
            FilterBarService::applyFilters($contracts, $dates, ['date_column' => 'installment_date']),
            FilterBarService::applyFilters($payments, $dates, ['date_column' => 'payment_date']),
        ];
    }

    private static function withOverdueBalance(Builder $contracts): Builder
    {
        $today = today()->toDateString();
        $schedule = InstallmentSchedule::query()
            ->whereIn('installment_id', (clone $contracts)->select('installments.id'))
            ->selectRaw('installment_id, SUM(CASE WHEN due_date < ? AND remaining_amount > 0 THEN remaining_amount ELSE 0 END) AS due_balance', [$today])
            ->groupBy('installment_id');

        $rows = $contracts->leftJoinSub($schedule, 'scheduled', 'scheduled.installment_id', '=', 'installments.id')
            ->selectRaw('installments.*, CASE
                    WHEN remaining_amount <= 0 THEN 0
                    WHEN scheduled.due_balance < remaining_amount THEN scheduled.due_balance
                    WHEN scheduled.installment_id IS NOT NULL OR final_due_date < ? OR status = ? THEN remaining_amount
                    ELSE 0 END AS overdue_balance', [$today, InstallmentStatus::OVERDUE->value]);

        return Installment::query()->fromSub($rows, 'installments');
    }

    private static function violationsCard(array $filters): array
    {
        $violations = CompanyViolationsPerformanceService::getStats($filters);
        $totals = $violations['totals'] ?? [];
        $count = (int) ($totals['count'] ?? 0);
        $fullyPaid = (int) ($totals['fully_paid_count'] ?? 0);
        $amount = (float) ($totals['amount'] ?? 0);
        $collected = Gate::allows('viewAny', ViolationTransaction::class) ? (float) CompanyViolationsPerformanceService::incomingReceipts($filters)->sum('amount') : null;

        return [
            'rate' => $collected !== null && $amount > 0 ? min(100.0, round(100 * $collected / $amount, 2)) : null,
            'count' => $count,
            'fully_paid_count' => $fullyPaid,
            'amount' => $amount,
            'collected' => $collected,
            'remaining' => (float) ($totals['remaining'] ?? 0),
            'action' => "openStatement('violations', 'all')",
            'paid_action' => "openStatement('violations', 'paid')",
            'collected_action' => "openStatement('violations', 'receipts')",
            'remaining_action' => "openStatement('violations', 'outstanding')",
        ];
    }

    private static function payrollCard(?array $payroll, int|string|null $departmentId): ?array
    {
        if ($payroll === null) {
            return null;
        }

        $rates = CompanyFinancialPerformanceService::indicatorRates('payroll', $payroll);
        $deptArg = self::jsArg($departmentId);

        return [
            'rate' => $rates['payroll_paid'] ?? null,
            'net' => (float) ($payroll['payroll_net'] ?? 0),
            'paid' => (float) ($payroll['payroll_paid'] ?? 0),
            'remaining' => (float) ($payroll['payroll_remaining'] ?? 0),
            'action' => "openStatement('financial', 'payroll_remaining', null, {$deptArg})",
            'paid_action' => "openStatement('financial', 'payroll_paid', null, {$deptArg})",
        ];
    }

    private static function complianceCard(
        array $compliance,
        bool $canEmployee,
        bool $canCompany,
        int|string|null $departmentId
    ): ?array {
        if (! $canEmployee && ! $canCompany) {
            return null;
        }

        $deptArg = self::jsArg($departmentId);
        $documents = [];

        if ($canEmployee) {
            if (is_array($compliance['iqama'] ?? null)) {
                $total = (int) ($compliance['iqama']['total_tracked'] ?? 0);
                $expired = (int) ($compliance['iqama']['expired'] ?? 0);
                $soon = (int) ($compliance['iqama']['within_3m'] ?? 0);
                $documents['iqama'] = [
                    'rate' => $total > 0 ? round((($total - $expired) / $total) * 100, 1) : null,
                    'tracked' => $total,
                    'expired' => $expired,
                    'expiring_soon' => $soon,
                    'action' => "openStatement('compliance', 'iqama_expired', null, {$deptArg})",
                    'soon_action' => "openStatement('compliance', 'iqama_within_3m', null, {$deptArg})",
                ];
            }

            foreach (['work_permits' => 'work_permit', 'insurance' => 'insurance'] as $key => $prefix) {
                $bucket = $compliance[$key] ?? null;
                if (! is_array($bucket)) {
                    continue;
                }
                $expired = (int) ($bucket['expired'] ?? 0);
                $soon = (int) ($bucket['expiring_soon'] ?? 0);
                $valid = (int) ($bucket['valid'] ?? 0);
                $total = $expired + $soon + $valid;
                $documents[$key] = [
                    'rate' => $total > 0 ? round((($total - $expired) / $total) * 100, 1) : null,
                    'tracked' => $total,
                    'expired' => $expired,
                    'expiring_soon' => $soon,
                    'action' => "openStatement('compliance', '{$prefix}_expired', null, {$deptArg})",
                    'soon_action' => "openStatement('compliance', '{$prefix}_expiring_soon', null, {$deptArg})",
                ];
            }
        }

        $companyBlock = $canCompany ? self::companyComplianceBlock($compliance) : null;

        if ($documents === [] && $companyBlock === null) {
            return null;
        }

        return [
            'documents' => $documents,
            'company' => $companyBlock,
        ];
    }

    private static function companyComplianceBlock(array $compliance): ?array
    {
        $licenses = $compliance['licenses'] ?? null;
        $subscriptions = $compliance['subscriptions'] ?? null;

        if ($licenses === null && $subscriptions === null) {
            return null;
        }

        $licenseRows = [];
        foreach (['municipality', 'civil_defense', 'commercial_reg'] as $license) {
            $row = $licenses[$license] ?? null;
            if (! is_array($row)) {
                continue;
            }
            $expired = (int) ($row['expired'] ?? 0);
            $soon = (int) ($row['expiring_soon'] ?? 0);
            $valid = (int) ($row['valid'] ?? 0);
            $tracked = $expired + $soon + $valid;
            $licenseRows[$license] = [
                'rate' => $tracked > 0 ? round((($tracked - $expired) / $tracked) * 100, 1) : null,
                'tracked' => $tracked,
                'expired' => $expired,
                'expiring_soon' => $soon,
                'action' => "openStatement('compliance', '{$license}_expired')",
                'soon_action' => "openStatement('compliance', '{$license}_expiring_soon')",
            ];
        }

        return [
            'licenses' => $licenseRows,
            'subscriptions' => $subscriptions,
        ];
    }

    private static function onTimeCard(object $stats, int|string|null $departmentId): array
    {
        $deptArg = self::jsArg($departmentId);

        return [
            'rate' => $stats->on_time_rate,
            'active_services' => (int) ($stats->active_services ?? 0),
            'completed_services' => (int) ($stats->completed_services ?? 0),
            'overdue_services' => (int) ($stats->overdue_services ?? 0),
            'action' => "openStatement('services', 'on_time', null, {$deptArg})",
            'all_action' => "openStatement('services', 'all', null, {$deptArg})",
            'active_action' => "openStatement('services', 'active', null, {$deptArg})",
            'completed_action' => "openStatement('services', 'completed', null, {$deptArg})",
            'overdue_action' => "openStatement('services', 'overdue', null, {$deptArg})",
        ];
    }

    private static function jsArg(int|string|null $departmentId): string
    {
        if ($departmentId === null) {
            return 'null';
        }

        return is_int($departmentId) ? (string) $departmentId : "'".addslashes((string) $departmentId)."'";
    }
}
