<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class CompanyAccessScopeService
{
    protected static array $columnsCache = [];

    /**
     * Scope the resource query based on user role and company/branch permissions.
     */
    public static function apply(Builder $query): Builder
    {
        $user = auth()->user();

        // 1. Super Admin: full access without restrictions
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $instance = $query->getModel();
        $modelClass = get_class($instance);
        $tableName = $instance->getTable();

        // 2. Handling the Company resource directly
        if ($modelClass === Company::class) {
            return static::scopeCompanyModel($query, $user, $tableName);
        }

        // 3. Company Owner: scope by owned companies plus any active employee department companies
        if ($user->isOwner()) {
            return static::scopeForOwner($query, $user, $instance, $tableName);
        }

        // 4. Branch Staff: scope by assigned branch only if restricted
        if ($user->branch_id && ! $user->canAccessAllBranches()) {
            return static::scopeForBranchUser($query, $user, $instance, $tableName, $modelClass);
        }

        // 5. Staff with general company assignment (including managers and staff with multi-company access)
        $accessibleIds = CompanyFormService::getAuthorizedCompanyIds($user);
        if (! empty($accessibleIds)) {
            return static::scopeForCompanyStaff($query, $user, $tableName);
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * Scope query specifically for the Company model.
     */
    protected static function scopeCompanyModel(Builder $query, User $user, string $tableName): Builder
    {
        $accessibleIds = CompanyFormService::getAuthorizedCompanyIds($user);
        if (! empty($accessibleIds)) {
            return $query->whereIn("{$tableName}.id", $accessibleIds);
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * Scope records for Company Owners (owned companies merged with active employee department companies).
     */
    protected static function scopeForOwner(Builder $query, User $user, Model $instance, string $tableName): Builder
    {
        $authorizedCompanyIds = CompanyFormService::getAuthorizedCompanyIds($user);

        if ($authorizedCompanyIds === []) {
            return $query->whereRaw('1 = 0');
        }

        if (static::modelHasColumn($tableName, 'company_id')) {
            if ($tableName === 'departments') {
                return static::scopeDepartmentsForCompanies($query, $tableName, $authorizedCompanyIds);
            }

            return $query->whereIn("{$tableName}.company_id", $authorizedCompanyIds);
        }

        if (method_exists($instance, 'employee')) {
            return $query->whereHas('employee', fn ($q) => $q->whereIn('company_id', $authorizedCompanyIds));
        }

        return $query;
    }

    /**
     * Scope records for users assigned to a specific branch.
     */
    protected static function scopeForBranchUser(Builder $query, User $user, Model $instance, string $tableName, string $modelClass): Builder
    {
        if ($modelClass === Branch::class) {
            return $query->where("{$tableName}.id", $user->branch_id);
        }

        if ($tableName === 'departments') {
            return static::scopeDepartmentsForCompanies($query, $tableName, CompanyFormService::getAuthorizedCompanyIds($user));
        }

        if (static::modelHasColumn($tableName, 'branch_id')) {
            return $query->where("{$tableName}.branch_id", $user->branch_id);
        }

        if (method_exists($instance, 'employee')) {
            return $query->whereHas('employee', fn ($q) => $q->where('branch_id', $user->branch_id));
        }

        return $query;
    }

    /**
     * Scope records for general staff by company IDs.
     */
    protected static function scopeForCompanyStaff(Builder $query, User $user, string $tableName): Builder
    {
        $allowedIds = CompanyFormService::getAuthorizedCompanyIds($user);

        if (static::modelHasColumn($tableName, 'company_id')) {
            if ($tableName === 'departments') {
                return static::scopeDepartmentsForCompanies($query, $tableName, $allowedIds);
            }

            return $query->whereIn("{$tableName}.company_id", $allowedIds);
        }

        if (method_exists($query->getModel(), 'employee')) {
            return $query->whereHas('employee', fn ($q) => $q->whereIn('company_id', $allowedIds));
        }

        return $query;
    }

    /**
     * @param  array<int, int|string>  $companyIds
     */
    protected static function scopeDepartmentsForCompanies(Builder $query, string $tableName, array $companyIds): Builder
    {
        if ($companyIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($q) use ($tableName, $companyIds) {
            $q->whereIn("{$tableName}.company_id", $companyIds)
                ->orWhereHas('companies', fn ($sub) => $sub->whereIn('companies.id', $companyIds))
                ->orWhere(fn ($org) => $org->where("{$tableName}.is_global", true)
                    ->whereNull("{$tableName}.company_id")
                    ->whereDoesntHave('companies'));
        });
    }

    /**
     * Check if a table has a specific column (with in-memory caching).
     */
    protected static function modelHasColumn(string $table, string $column): bool
    {
        $cacheKey = "{$table}_{$column}";

        if (! isset(static::$columnsCache[$cacheKey])) {
            static::$columnsCache[$cacheKey] = Schema::hasColumn($table, $column);
        }

        return static::$columnsCache[$cacheKey];
    }
}
