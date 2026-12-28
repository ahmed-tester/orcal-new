<?php

namespace App\Services\Payroll\Sheet;

use App\Enums\GeneralStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Employee;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Services\CompanyAccessScopeService;
use App\Services\Payroll\PayrollBeneficiaryCategoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class PayrollSheetScope
{
    public static function apply(Builder $query): Builder
    {
        return CompanyAccessScopeService::apply($query, 'view_any_payroll_record');
    }

    public static function assertOperationType(string $operationType): void
    {
        if (! in_array($operationType, ['payroll', 'collection'], true)) {
            static::invalidContext();
        }
    }

    public static function assertRowContext(
        Employee $employee,
        ?PayrollRecord $record,
        array $row,
        string $operationType,
        string $monthDate,
        ?string $category = null,
    ): void {
        $category ??= $row['beneficiary_category'] ?? null;
        if (($category !== null || array_key_exists('employee_id', $row)) && (int) ($row['employee_id'] ?? 0) !== (int) $employee->id) {
            static::invalidContext();
        }

        if ($category !== null && (! PayrollBeneficiaryCategoryService::isValid($category)
            || PayrollBeneficiaryCategoryService::resolveCategory($employee) !== $category
            || $employee->status !== GeneralStatus::ACTIVE
            || ($row['operation_type'] ?? null) !== $operationType
            || ($row['payroll_month'] ?? null) !== $monthDate
            || ($row['beneficiary_category'] ?? null) !== $category)) {
            static::invalidContext();
        }

        if (($category !== null || array_key_exists('company_id', $row)) && (int) ($row['company_id'] ?? 0) !== (int) $employee->company_id) {
            static::invalidContext();
        }

        if (! empty($row['existing_id']) && (int) $row['existing_id'] !== (int) $record?->id) {
            static::invalidContext();
        }
    }

    public static function invalidContext(): never
    {
        throw ValidationException::withMessages([
            'payroll_record' => __('finance.payroll_records.sheet.stale_row_context'),
        ]);
    }

    public static function pendingApprovalAmounts(array $recordIds, ?int $submitterId = null, ?string $attemptKey = null): array
    {
        if ($recordIds === []) {
            return [];
        }

        return FinancialApprovalRequestItem::query()
            ->whereIn('payroll_record_id', $recordIds)
            ->where('status', FinancialApprovalItemStatus::PENDING->value)
            ->whereHas('request', function ($query) use ($submitterId, $attemptKey) {
                $query->whereIn('status', [
                    FinancialApprovalStatus::PENDING_TREASURY->value,
                    FinancialApprovalStatus::PENDING_MANAGER->value,
                ]);
                if ($submitterId !== null && $attemptKey !== null) {
                    // Do not subtract the current attempt from its own idempotent retry.
                    $query->where(fn ($q) => $q->where('submitted_by', '!=', $submitterId)
                        ->orWhereNull('attempt_key')->orWhere('attempt_key', '!=', $attemptKey));
                }
            })
            ->selectRaw('payroll_record_id, SUM(requested_amount) as total_requested')
            ->groupBy('payroll_record_id')
            ->pluck('total_requested', 'payroll_record_id')
            ->map(fn ($amount): float => round((float) $amount, 2))
            ->all();
    }
}
