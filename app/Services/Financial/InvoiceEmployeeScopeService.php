<?php

namespace App\Services\Financial;

use App\Models\Employee;
use App\Models\Invoice;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves company/branch-scoped employee and creator select options for invoices,
 * and re-verifies employee scope before invoice creation or update.
 */
class InvoiceEmployeeScopeService
{
    /**
     * Resolve authorized employee options for the selected company and branch.
     * Returns an empty list until an authorized company is selected.
     *
     * @return array<int, string>
     */
    public static function getEmployeeOptions(?int $companyId, ?int $branchId = null, ?Invoice $record = null): array
    {
        $query = static::scopedEmployeesQuery($companyId, $branchId, $record);
        if (! $query) {
            return [];
        }

        return $query
            ->get()
            ->mapWithKeys(fn (Employee $emp) => [
                $emp->id => $emp->user?->name ?? __('invoices.placeholders.employee_fallback', ['id' => $emp->id]),
            ])
            ->all();
    }

    /**
     * Resolve authorized creator user options for the selected company and branch.
     *
     * @return array<int, string>
     */
    public static function getCreatorOptions(?int $companyId, ?int $branchId = null, ?Invoice $record = null): array
    {
        $query = static::scopedEmployeesQuery($companyId, $branchId, $record);
        if (! $query) {
            return [];
        }

        $options = $query
            ->whereNotNull('user_id')
            ->get()
            ->mapWithKeys(fn (Employee $emp) => [$emp->user_id => $emp->user?->name ?? ('#'.$emp->user_id)])
            ->all();

        if ($record?->created_by && ! array_key_exists($record->created_by, $options) && $record->creator) {
            $options[$record->created_by] = $record->creator->name;
        }

        return $options;
    }

    /**
     * Re-verify upon save that the selected employee belongs to the authorized
     * destination company and effective branch scope.
     *
     * @throws AuthorizationException
     */
    public static function assertEmployeeBelongsToScope(
        ?int $employeeId,
        ?int $companyId,
        ?int $branchId,
        User $user,
    ): void {
        if ($employeeId === null || $employeeId <= 0) {
            return;
        }

        if ($companyId === null || $companyId <= 0) {
            throw new AuthorizationException;
        }

        $employee = Employee::query()->find($employeeId);
        if (! $employee || (int) $employee->company_id !== $companyId) {
            throw new AuthorizationException;
        }

        $auth = app(CompanyAuthorizationService::class);
        if (! $auth->canAccessAllBranchesForCompany($user, $companyId, fresh: true)) {
            $restrictedBranchId = $auth->restrictedBranchId($user, fresh: true);
            if ($restrictedBranchId !== null && (int) ($employee->branch_id ?? 0) !== $restrictedBranchId) {
                throw new AuthorizationException;
            }
        }

        if ($branchId !== null && $branchId > 0 && (int) ($employee->branch_id ?? 0) !== $branchId) {
            throw new AuthorizationException;
        }
    }

    private static function scopedEmployeesQuery(?int $companyId, ?int $branchId, ?Invoice $record): ?Builder
    {
        if ($companyId === null || $companyId <= 0) {
            return null;
        }

        $user = auth()->user();
        if (! $user) {
            return null;
        }

        $ability = $record !== null ? 'update_invoice' : 'create_invoice';
        $auth = app(CompanyAuthorizationService::class);
        $effectiveBranchId = $branchId !== null && $branchId > 0 ? $branchId : null;

        if (! $auth->canAccessAllBranchesForCompany($user, $companyId)) {
            $restrictedBranchId = $auth->restrictedBranchId($user);
            if ($restrictedBranchId !== null) {
                if ($effectiveBranchId !== null && $effectiveBranchId !== $restrictedBranchId) {
                    return null;
                }

                $effectiveBranchId = $restrictedBranchId;
            }
        }

        if (! $auth->can($user, $ability, $companyId, branchId: $effectiveBranchId, delegatedByPolicy: true)) {
            return null;
        }

        return Employee::query()
            ->with('user')
            ->where('company_id', $companyId)
            ->when($effectiveBranchId !== null, fn (Builder $q) => $q->where('branch_id', $effectiveBranchId));
    }
}
