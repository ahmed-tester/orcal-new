<?php

namespace App\Services\Leaves;

use App\Enums\AnnualLeaveType;
use App\Enums\GeneralStatus;
use App\Enums\LeaveStatus;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Carbon\Carbon;

class LeaveBalanceService
{
    public const DEFAULT_ANNUAL_RATE = 21;

    public const DEFAULT_OTHER_QUOTA = 30;

    /**
     * Per-request cache of calculated balances.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $balanceCache = [];

    public static function clearBalanceCache(): void
    {
        static::$balanceCache = [];
    }

    /**
     * Check if the current or given user has manager authority to override leave balances.
     */
    public static function canUserOverrideLeaveBalance(
        ?User $user = null,
        ?int $companyId = null,
        ?int $branchId = null,
        bool $fresh = false,
    ): bool {
        $user = $user ?? auth()->user();

        if (! $user) {
            return false;
        }

        $auth = app(CompanyAuthorizationService::class);

        if ($companyId !== null) {
            return $auth->can($user, 'override_leave_balance', $companyId, $fresh, branchId: $branchId);
        }

        return $auth->canAccessAnyCompanyFor($user, 'override_leave_balance', $fresh);
    }

    /**
     * Get or resolve the dedicated Annual Leave Type ID using AnnualLeaveType enum.
     */
    public static function getDedicatedAnnualLeaveTypeId(): ?int
    {
        return AnnualLeaveType::DEDICATED_ANNUAL->getLeaveTypeId();
    }

    /**
     * Get options list for leave types select field:
     * - The fixed dedicated annual leave is always at the very top.
     * - Plus other leave types from the database (active only by default, optionally preserving an existing record's type).
     */
    public static function getLeaveTypeOptions(bool $onlyActive = true, ?int $includeId = null): array
    {
        $dedicatedId = static::getDedicatedAnnualLeaveTypeId();
        $options = [];

        if ($dedicatedId) {
            $options[$dedicatedId] = AnnualLeaveType::DEDICATED_ANNUAL->getLabel();
        }

        $allOthers = LeaveType::query()
            ->when($dedicatedId, fn ($q) => $q->where('id', '!=', $dedicatedId))
            ->when($onlyActive, function ($q) use ($includeId) {
                $q->where(function ($sub) use ($includeId) {
                    $sub->where('status', GeneralStatus::ACTIVE->value);

                    if ($includeId !== null) {
                        $sub->orWhere('id', $includeId);
                    }
                });
            })
            ->get();

        foreach ($allOthers as $lt) {
            $options[$lt->id] = $lt->name;
        }

        return $options;
    }

    /**
     * Check if the given leave type is the dedicated Annual Leave Type using AnnualLeaveType enum.
     */
    public static function isAnnualLeaveType(?int $leaveTypeId): bool
    {
        return AnnualLeaveType::DEDICATED_ANNUAL->matches($leaveTypeId);
    }

    /**
     * Calculate accrued, used, and available leave balance for an employee.
     *
     * @return array{
     *     is_annual: bool,
     *     annual_rate: int,
     *     hire_date: ?string,
     *     service_months: float,
     *     accrued_days: float,
     *     used_days: float,
     *     available_days: float,
     *     summary_text: string,
     * }
     */
    public static function calculateBalance(
        Employee|int|null $employee,
        ?int $leaveTypeId = null,
        ?int $ignoreLeaveId = null,
        Carbon|string|null $asOfDate = null
    ): array {
        if (is_numeric($employee)) {
            $employee = Employee::find($employee);
        }

        if (! $employee) {
            return [
                'is_annual' => false,
                'annual_rate' => static::DEFAULT_ANNUAL_RATE,
                'hire_date' => null,
                'service_months' => 0,
                'accrued_days' => 0,
                'used_days' => 0,
                'available_days' => 0,
                'summary_text' => __('leaves.summary.not_available'),
            ];
        }

        $targetDate = $asOfDate ? Carbon::parse($asOfDate) : now();
        $cacheKey = implode(':', [
            $employee->id,
            $leaveTypeId ?? 'none',
            $ignoreLeaveId ?? 'none',
            $targetDate->format('Y-m-d'),
            $employee->annual_leave_days ?? 'default',
            $employee->hire_date ?? 'none',
        ]);

        if (isset(static::$balanceCache[$cacheKey])) {
            return static::$balanceCache[$cacheKey];
        }

        $isAnnual = static::isAnnualLeaveType($leaveTypeId);

        // Service duration calculation based on hire_date
        $hireDate = $employee->hire_date
            ? Carbon::parse($employee->hire_date)
            : ($employee->created_at ? Carbon::parse($employee->created_at) : now());

        if ($targetDate->lessThan($hireDate)) {
            $targetDate = $hireDate;
        }

        $daysWorked = max(0, $hireDate->diffInDays($targetDate));
        $yearsWorked = $daysWorked / 365.25;
        $serviceMonths = round($daysWorked / 30.4375, 1);

        if ($isAnnual) {
            // Relies DIRECTLY on the annual rate given to the employee in the employee screen!
            $annualRate = (int) ($employee->annual_leave_days ?? static::DEFAULT_ANNUAL_RATE);
            if ($annualRate <= 0) {
                $annualRate = static::DEFAULT_ANNUAL_RATE;
            }

            // Accrued based on service duration from hire date, rounded down to integer (floor)
            $accruedDays = (int) floor($yearsWorked * $annualRate);

            // Sum all historical approved annual leaves for this employee
            $usedQuery = Leave::query()
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveTypeId)
                ->where('status', LeaveStatus::APPROVED);

            if ($ignoreLeaveId) {
                $usedQuery->where('id', '!=', $ignoreLeaveId);
            }

            $usedDays = (float) $usedQuery->sum('days');
            $availableDays = (int) max(0, floor($accruedDays - $usedDays));

            $summary = __('leaves.summary.annual_available', [
                'available' => $availableDays,
                'accrued' => $accruedDays,
                'months' => $serviceMonths,
                'rate' => $annualRate,
                'used' => $usedDays,
            ]);
        } else {
            // Other leave types (e.g. sick leave) rely on LeaveType->annual_balance
            $leaveType = $leaveTypeId ? LeaveType::find($leaveTypeId) : null;
            $annualRate = (int) ($leaveType?->annual_balance ?? static::DEFAULT_OTHER_QUOTA);
            $totalQuota = (float) $annualRate;

            $usedQuery = Leave::query()
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveTypeId)
                ->where('status', LeaveStatus::APPROVED)
                ->whereYear('start_date', $targetDate->year);

            if ($ignoreLeaveId) {
                $usedQuery->where('id', '!=', $ignoreLeaveId);
            }

            $usedDays = (float) $usedQuery->sum('days');
            $availableDays = max(0, $totalQuota - $usedDays);
            $accruedDays = $totalQuota;

            $typeName = $leaveType?->name ?? __('leaves.fields.leave_type');
            $summary = __('leaves.summary.other_available', [
                'name' => $typeName,
                'available' => $availableDays,
                'quota' => $totalQuota,
                'used' => $usedDays,
            ]);
        }

        return static::$balanceCache[$cacheKey] = [
            'is_annual' => $isAnnual,
            'annual_rate' => $annualRate,
            'hire_date' => $hireDate->format('Y-m-d'),
            'service_months' => $serviceMonths,
            'accrued_days' => $accruedDays,
            'used_days' => $usedDays,
            'available_days' => $availableDays,
            'summary_text' => $summary,
        ];
    }

    /**
     * Calculate leave end date given start date and duration in days (inclusive).
     */
    public static function calculateEndDate(Carbon|string|null $startDate, int|float|null $days): ?string
    {
        if (! $startDate || ! $days || (int) $days < 1) {
            return null;
        }

        try {
            return Carbon::parse($startDate)->addDays((int) $days - 1)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Calculate duration in days between start and end date (inclusive).
     */
    public static function calculateDays(Carbon|string|null $startDate, Carbon|string|null $endDate): ?int
    {
        if (! $startDate || ! $endDate) {
            return null;
        }

        try {
            $start = Carbon::parse($startDate);
            $end = Carbon::parse($endDate);

            return $end->greaterThanOrEqualTo($start)
                ? (int) ($start->diffInDays($end) + 1)
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Format the return-date comparison message (early, on time, late, overdue, or pending).
     */
    public static function formatReturnDifferenceInfo(
        Carbon|string|null $endDate,
        Carbon|string|null $actualReturnDate
    ): string {
        if (! $endDate) {
            return __('leaves.fields.return_diff_pending');
        }

        try {
            $end = Carbon::parse($endDate)->startOfDay();

            if ($actualReturnDate) {
                $actual = Carbon::parse($actualReturnDate)->startOfDay();
                $diff = (int) $end->diffInDays($actual, false);
                $unit = abs($diff) === 1 ? __('leaves.units.day') : __('leaves.units.days');

                if ($diff < 0) {
                    return __('leaves.return_statuses.early', ['days' => abs($diff), 'unit' => $unit]).' ✓';
                }

                if ($diff === 0) {
                    return __('leaves.return_statuses.on_time').' ✓';
                }

                return __('leaves.return_statuses.late', ['days' => $diff, 'unit' => $unit]).' ⚠️';
            }

            if (now()->startOfDay()->greaterThan($end)) {
                $overdueDays = (int) $end->diffInDays(now()->startOfDay());
                $unit = $overdueDays === 1 ? __('leaves.units.day') : __('leaves.units.days');

                return __('leaves.return_statuses.overdue', ['days' => $overdueDays, 'unit' => $unit]).' ⚠️';
            }
        } catch (\Throwable) {
        }

        return __('leaves.fields.return_diff_pending');
    }
}
