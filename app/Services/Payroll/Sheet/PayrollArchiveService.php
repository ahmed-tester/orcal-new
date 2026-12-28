<?php

namespace App\Services\Payroll\Sheet;

use App\Enums\PaymentStatus;
use App\Models\Payroll\PayrollRecord;
use App\Services\Panel\FilterBarService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PayrollArchiveService
{
    public static function savedRecordsInPeriod(array $filters, array $companyIds): Builder
    {
        $query = PayrollSheetScope::apply(PayrollRecord::query())->whereIn('company_id', $companyIds);
        $dates = $filters;
        if (filled($dates['date_from'] ?? null)) {
            $dates['date_from'] = Carbon::parse($dates['date_from'])->startOfMonth()->toDateString();
        }
        if (filled($dates['date_to'] ?? null)) {
            $dates['date_to'] = Carbon::parse($dates['date_to'])->endOfMonth()->toDateString();
        }

        return FilterBarService::applyFilters($query, $dates, [
            'branch' => true,
            'branch_column' => 'employee.branch_id',
            'date_column' => 'payroll_month',
        ]);
    }

    public static function selectSavedAmounts(Builder $query): Builder
    {
        return $query->selectRaw('SUM(net_amount) as total_net, SUM(paid_amount) as total_paid, SUM(remaining_amount) as total_remaining');
    }

    /**
     * Retrieve all available fiscal years present in payroll records.
     */
    public static function getAvailablePayrollYears(?int $companyId = null, ?array $companyIds = null): array
    {
        $query = PayrollRecord::query();

        PayrollSheetScope::apply($query);

        if ($companyId) {
            $query->where('company_id', $companyId);
        } elseif (! empty($companyIds)) {
            $query->whereIn('company_id', $companyIds);
        }

        $dbYears = $query->selectRaw('DISTINCT YEAR(payroll_month) as yr')
            ->whereNotNull('payroll_month')
            ->pluck('yr')
            ->map(fn ($y) => (int) $y)
            ->filter(fn ($y) => $y > 2000)
            ->values()
            ->toArray();

        $currentYear = (int) now()->format('Y');

        // Always include a continuous range of years around the current year (e.g. 3 years back, 2 years forward) + all DB years
        $rangeYears = range($currentYear - 3, $currentYear + 2);
        $allYears = array_unique(array_merge($dbYears, $rangeYears));
        rsort($allYears);

        return array_values($allYears);
    }

    /**
     * Retrieve aggregated monthly folder files for a given fiscal year and operation type.
     */
    public static function getArchivedMonthsSummary(
        int $year,
        string $operationType = 'payroll',
        ?int $companyId = null,
        ?array $companyIds = null
    ): array {
        $query = PayrollRecord::query()
            ->where('operation_type', $operationType)
            ->whereYear('payroll_month', $year);

        PayrollSheetScope::apply($query);

        if ($companyId) {
            $query->where('company_id', $companyId);
        } elseif (! empty($companyIds)) {
            $query->whereIn('company_id', $companyIds);
        }

        $records = self::selectSavedAmounts($query)->selectRaw('
            MONTH(payroll_month) as m,
            DATE_FORMAT(payroll_month, "%Y-%m") as month_key,
            COUNT(id) as total_employees,
            SUM(CASE WHEN operation_type = ? AND JSON_SEARCH(metadata, \'one\', \'confirmed\', NULL, \'$.linked_collection_deductions.*.status\') IS NOT NULL
                THEN GREATEST(paid_amount, net_amount - remaining_amount) ELSE paid_amount END) as total_settled,
            SUM(CASE WHEN remaining_amount <= 0 AND (
                paid_amount > 0 OR (operation_type = ? AND payment_status = ? AND (
                    JSON_SEARCH(metadata, \'one\', \'confirmed\', NULL, \'$.linked_collection_deductions.*.status\') IS NOT NULL
                    OR CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, \'$.collected_deduction\')) AS DECIMAL(15,2)) > 0
                ))
            ) THEN 1 ELSE 0 END) as paid_count
        ', ['payroll', 'payroll', PaymentStatus::PAID->value])
            ->groupBy('m', 'month_key')
            ->orderBy('m', 'asc')
            ->get();

        $result = [];
        foreach ($records as $rec) {
            $m = (int) $rec->m;
            $monthKey = $rec->month_key;
            $monthName = self::getMonthName($m);
            $totalEmployees = (int) $rec->total_employees;
            $totalNet = (float) $rec->total_net;
            $totalPaid = (float) $rec->total_paid;
            $totalRemaining = (float) $rec->total_remaining;
            $paidCount = (int) $rec->paid_count;
            $unpaidCount = max(0, $totalEmployees - $paidCount);

            $settledAmount = max(0.0, min($totalNet, (float) $rec->total_settled));
            $completionRate = $totalNet > 0 ? round(($settledAmount / $totalNet) * 100, 1) : ($paidCount > 0 ? 100 : 0);
            $isFullyPaid = $totalRemaining <= 0 && $paidCount > 0;

            $opLabel = $operationType === 'payroll'
                ? __('finance.payroll_records.sheet.op_payroll')
                : __('finance.payroll_records.sheet.op_collection');
            $title = "{$opLabel} {$monthName} {$year}";

            $result[] = [
                'month_num' => $m,
                'month_key' => $monthKey,
                'month_name' => $monthName,
                'year' => $year,
                'title' => $title,
                'operation_type' => $operationType,
                'total_employees' => $totalEmployees,
                'total_net' => $totalNet,
                'total_paid' => $totalPaid,
                'total_remaining' => $totalRemaining,
                'paid_count' => $paidCount,
                'unpaid_count' => $unpaidCount,
                'completion_rate' => $completionRate,
                'is_fully_paid' => $isFullyPaid,
            ];
        }

        return $result;
    }

    /**
     * Map integer month (1..12) to the localized month name.
     */
    public static function getMonthName(int $month): string
    {
        if ($month < 1 || $month > 12) {
            return (string) $month;
        }

        return __('months.'.$month);
    }
}
