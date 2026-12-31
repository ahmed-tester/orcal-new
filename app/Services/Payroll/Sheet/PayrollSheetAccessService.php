<?php

namespace App\Services\Payroll\Sheet;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\CompanyAccessScopeService;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\PayrollCollectionReceiptConnector;
use App\Services\Payroll\PayrollBeneficiaryCategoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class PayrollSheetAccessService
{
    public static function scopedPayrollCompaniesQuery(?User $user): Builder
    {
        $query = Company::query()->orderBy('trade_name');

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        return app(CompanyAuthorizationService::class)->scopeForAbility($query, $user, 'view_any_payroll_record');
    }

    public static function companyEmployees(
        string $filterMode,
        string $nationalityScope,
        int|string|null $selectedCompanyId,
        array $selectedCompanyIds,
    ): Collection {
        $query = Employee::query()->where('status', 'active')->with(['user', 'details']);
        CompanyAccessScopeService::apply($query, 'view_any_payroll_record');
        PayrollBeneficiaryCategoryService::applyScope($query, $nationalityScope);

        if ($filterMode === 'single_company') {
            $query->where('company_id', $selectedCompanyId ?: 0);
        } elseif ($filterMode === 'multiple_companies') {
            $query->whereIn('company_id', $selectedCompanyIds);
        }

        return $query->get();
    }

    public static function canPersistSheet(?User $user, string $operationType, string $mode): bool
    {
        if (! $user) {
            return false;
        }

        if ($operationType === 'collection') {
            $auth = app(CompanyAuthorizationService::class);

            if ($auth->canAccessAnyCompanyFor($user, 'create_payroll_record', fresh: true, delegatedByPolicy: true)
                || $auth->canAccessAnyCompanyFor($user, 'update_payroll_record', fresh: true, delegatedByPolicy: true)) {
                return true;
            }

            if ($mode === 'submit') {
                return self::canExecuteCollection($user, $operationType);
            }

            return false;
        }

        return $user->isSuperAdmin()
            || $user->can('create_payroll_record')
            || $user->can('update_payroll_record')
            || ($mode !== 'draft' && $user->can('submit_financial_request'));
    }

    public static function canExecuteCashCollection(?User $user, string $operationType): bool
    {
        if ($operationType !== 'collection' || ! $user) {
            return false;
        }

        return app(CompanyAuthorizationService::class)->canAccessAnyCompanyFor($user, 'record_service_receipt', fresh: true);
    }

    public static function canExecuteSalaryDeduction(?User $user, string $operationType): bool
    {
        if ($operationType !== 'collection' || ! $user) {
            return false;
        }

        return app(CompanyAuthorizationService::class)->canAccessAnyCompanyFor($user, 'disburse_payroll_salary', fresh: true);
    }

    public static function canExecuteCollection(?User $user, string $operationType): bool
    {
        return self::canExecuteCashCollection($user, $operationType)
            || self::canExecuteSalaryDeduction($user, $operationType);
    }

    public static function canPreviewTreasury(?User $user, string $operationType): bool
    {
        return $operationType === 'payroll'
            && $user !== null
            && ($user->isSuperAdmin() || $user->can('submit_financial_request'));
    }

    /**
     * @return array{linked: bool, name: string}|null
     */
    public static function currentCollectorDisplay(?User $user, string $operationType): ?array
    {
        if ($operationType !== 'collection' || ! $user) {
            return null;
        }

        $employee = PayrollCollectionReceiptConnector::resolveActiveCollectorEmployee($user);
        if (! $employee) {
            return [
                'linked' => false,
                'name' => __('financial.fields.payroll_collector_unlinked'),
            ];
        }

        return [
            'linked' => true,
            'name' => $employee->user?->name ?? $user->name ?? ('#'.$employee->id),
        ];
    }
}
