<?php

namespace App\Services;

use App\Contracts\HasAuthorizationCompany;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DebtCollection;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\TaskAssignmentItem;
use App\Models\Ticket;
use App\Models\User;
use App\Models\ViolationTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class CompanyAccessScopeService
{
    protected static array $columnsCache = [];

    /**
     * Scope the resource query based on user role and company/branch permissions.
     *
     * @param  string|array<int, string>|null  $viewPermission
     */
    public static function apply(Builder $query, string|array|null $viewPermission = null): Builder
    {
        $user = auth()->user();

        // 1. Super Admin: full access without restrictions
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        if ($viewPermission !== null) {
            return static::applyManagedOrBranchScope($query, $user, $viewPermission);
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

        // 4. Branch Staff: scope by assigned branch, combined with all-branches access on supervised Layer 3 companies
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
     * Scope a query by a specific operation permission:
     * (company IN managed_companies) OR (company IN accessible_companies AND branch = user_branch when restricted).
     *
     * @param  string|array<int, string>  $ability
     */
    public static function applyManagedOrBranchScope(
        Builder $query,
        User $user,
        string|array $ability,
        ?string $companyColumn = null,
        ?string $branchColumn = null,
        ?string $employeeRelation = null,
        bool $delegatedByPolicy = false,
    ): Builder {
        if (! Layer3CompanySupervisionService::isActiveStatus($user->status)) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $abilities = array_values(array_unique(array_filter(
            array_map(static fn ($a): string => is_string($a) ? trim($a) : '', (array) $ability)
        )));

        if ($abilities === []) {
            return $query->whereRaw('1 = 0');
        }

        $auth = app(CompanyAuthorizationService::class);

        $hasManagedOp = false;
        $hasExplicit = false;
        foreach ($abilities as $perm) {
            if ($auth->isCompanyManagementOperation($perm, $delegatedByPolicy)) {
                $hasManagedOp = true;
            }
            if ($auth->hasExplicitPermission($user, $perm)) {
                $hasExplicit = true;
            }
        }

        $managedIds = $hasManagedOp ? $auth->managedCompanyIds($user) : [];
        $accessibleIds = $hasExplicit ? $auth->accessibleCompanyIds($user) : [];
        $restrictedBranchId = $hasExplicit ? $auth->restrictedBranchId($user) : null;

        $instance = $query->getModel();
        $modelClass = get_class($instance);
        $tableName = $instance->getTable();
        $includeGlobalCatalog = static::isOptionalCatalogVisibleGlobally($auth, $modelClass, $hasExplicit);

        if ($managedIds === [] && ! $includeGlobalCatalog && (! $hasExplicit || $accessibleIds === [])) {
            return $query->whereRaw('1 = 0');
        }

        // Indirect HasAuthorizationCompany models use dedicated SQL matching authorizationCompanyId()
        // and extractBranchIdFromSource() when no explicit $companyColumn override is supplied.
        if ($companyColumn === null && $instance instanceof HasAuthorizationCompany) {
            $canBuildManaged = $managedIds !== [];
            $canBuildNormal = $hasExplicit && $accessibleIds !== [];

            return $query->where(function (Builder $outer) use ($canBuildManaged, $canBuildNormal, $instance, $tableName, $managedIds, $accessibleIds, $restrictedBranchId): void {
                $addedAny = false;

                if ($canBuildManaged) {
                    $outer->where(function (Builder $managed) use ($instance, $tableName, $managedIds, &$addedAny): void {
                        if (static::applyIndirectCompanyConstraint($managed, $instance, $tableName, $managedIds, null)) {
                            $addedAny = true;
                        } else {
                            $managed->whereRaw('1 = 0');
                        }
                    });
                }

                if ($canBuildNormal) {
                    $method = $canBuildManaged ? 'orWhere' : 'where';
                    $outer->{$method}(function (Builder $normal) use ($instance, $tableName, $accessibleIds, $restrictedBranchId, &$addedAny): void {
                        if (static::applyIndirectCompanyConstraint($normal, $instance, $tableName, $accessibleIds, $restrictedBranchId)) {
                            $addedAny = true;
                        } else {
                            $normal->whereRaw('1 = 0');
                        }
                    });
                }

                if (! $addedAny) {
                    $outer->whereRaw('1 = 0');
                }
            });
        }

        $resolvedCompanyColumn = $companyColumn
            ?? ($employeeRelation !== null && $companyColumn === null
                ? null
                : ($modelClass === Company::class ? "{$tableName}.id" : (static::modelHasColumn($tableName, 'company_id') ? "{$tableName}.company_id" : null)));

        $resolvedBranchColumn = $branchColumn
            ?? ($modelClass === Branch::class ? "{$tableName}.id" : (static::modelHasColumn($tableName, 'branch_id') ? "{$tableName}.branch_id" : null));

        $resolvedEmployeeRelation = $employeeRelation
            ?? (method_exists($instance, 'employee') ? 'employee' : null);

        if ($resolvedCompanyColumn === null && $resolvedEmployeeRelation === null) {
            return $query->whereRaw('1 = 0');
        }

        $applyManaged = static function (Builder $q) use ($managedIds, $resolvedCompanyColumn, $resolvedEmployeeRelation): bool {
            if ($managedIds === []) {
                return false;
            }

            if ($resolvedCompanyColumn !== null) {
                $q->whereIn($resolvedCompanyColumn, $managedIds);

                return true;
            }

            if ($resolvedEmployeeRelation !== null) {
                $q->whereHas($resolvedEmployeeRelation, fn (Builder $e) => $e->whereIn('company_id', $managedIds));

                return true;
            }

            return false;
        };

        $applyNormal = static function (Builder $q) use ($hasExplicit, $accessibleIds, $includeGlobalCatalog, $restrictedBranchId, $modelClass, $resolvedCompanyColumn, $resolvedBranchColumn, $resolvedEmployeeRelation): bool {
            if (! $hasExplicit || ($accessibleIds === [] && ! $includeGlobalCatalog)) {
                return false;
            }

            if ($resolvedCompanyColumn !== null && $includeGlobalCatalog) {
                $q->where(function (Builder $c) use ($resolvedCompanyColumn, $accessibleIds): void {
                    $c->whereNull($resolvedCompanyColumn);
                    if ($accessibleIds !== []) {
                        $c->orWhereIn($resolvedCompanyColumn, $accessibleIds);
                    }
                });
            } elseif ($resolvedCompanyColumn !== null) {
                $q->whereIn($resolvedCompanyColumn, $accessibleIds);
            } elseif ($resolvedEmployeeRelation !== null) {
                $q->whereHas($resolvedEmployeeRelation, function (Builder $e) use ($accessibleIds, $restrictedBranchId): void {
                    $e->whereIn('company_id', $accessibleIds);
                    if ($restrictedBranchId !== null) {
                        $e->where('branch_id', $restrictedBranchId);
                    }
                });

                return true;
            }

            if ($restrictedBranchId !== null && $modelClass !== Company::class && ! $includeGlobalCatalog) {
                if ($resolvedBranchColumn !== null) {
                    $q->where($resolvedBranchColumn, $restrictedBranchId);
                } elseif ($resolvedEmployeeRelation !== null) {
                    $q->whereHas($resolvedEmployeeRelation, fn (Builder $e) => $e->where('branch_id', $restrictedBranchId));
                }
            }

            return true;
        };

        $canBuildManaged = $managedIds !== [];
        $canBuildNormal = $hasExplicit && ($accessibleIds !== [] || $includeGlobalCatalog);

        $query->where(function (Builder $outer) use ($canBuildManaged, $canBuildNormal, $applyManaged, $applyNormal): void {
            $addedAny = false;

            if ($canBuildManaged) {
                $outer->where(function (Builder $managed) use ($applyManaged, &$addedAny): void {
                    if ($applyManaged($managed)) {
                        $addedAny = true;
                    } else {
                        $managed->whereRaw('1 = 0');
                    }
                });
            }

            if ($canBuildNormal) {
                $method = $canBuildManaged ? 'orWhere' : 'where';
                $outer->{$method}(function (Builder $normal) use ($applyNormal, &$addedAny): void {
                    if ($applyNormal($normal)) {
                        $addedAny = true;
                    } else {
                        $normal->whereRaw('1 = 0');
                    }
                });
            }

            if (! $addedAny) {
                $outer->whereRaw('1 = 0');
            }
        });

        if ($modelClass !== Company::class
            && $modelClass !== Branch::class
            && $resolvedCompanyColumn !== null
            && $resolvedBranchColumn !== null) {
            $qualifiedCompanyColumn = str_contains($resolvedCompanyColumn, '.')
                ? $resolvedCompanyColumn
                : "{$tableName}.{$resolvedCompanyColumn}";
            $qualifiedBranchColumn = str_contains($resolvedBranchColumn, '.')
                ? $resolvedBranchColumn
                : "{$tableName}.{$resolvedBranchColumn}";
            $branchTable = (new Branch)->getTable();

            $query->where(function (Builder $branchCheck) use ($branchTable, $qualifiedCompanyColumn, $qualifiedBranchColumn): void {
                $branchCheck->whereNull($qualifiedBranchColumn)
                    ->orWhereExists(
                        Branch::query()
                            ->selectRaw('1')
                            ->whereColumn("{$branchTable}.id", $qualifiedBranchColumn)
                            ->whereColumn("{$branchTable}.company_id", $qualifiedCompanyColumn)
                            ->toBase()
                    );
            });
        }

        return $query;
    }

    /**
     * SQL constraints mirroring HasAuthorizationCompany::authorizationCompanyId()
     * and CompanyAuthorizationService::extractBranchIdFromSource().
     *
     * @param  list<int>  $companyIds
     */
    protected static function applyIndirectCompanyConstraint(
        Builder $q,
        Model $instance,
        string $tableName,
        array $companyIds,
        ?int $restrictedBranchId,
    ): bool {
        if ($companyIds === []) {
            return false;
        }

        if ($instance instanceof DebtCollection) {
            $q->where(function (Builder $c) use ($tableName, $companyIds): void {
                $c->where(function (Builder $withParent) use ($tableName, $companyIds): void {
                    $withParent->whereNotNull("{$tableName}.debt_id")
                        ->whereHas('debt', function (Builder $d) use ($tableName, $companyIds): void {
                            $d->where(function (Builder $match) use ($tableName, $companyIds): void {
                                $match->where(function (Builder $parentSet) use ($tableName, $companyIds): void {
                                    $parentSet->whereIn('debts.company_id', $companyIds)
                                        ->where(function (Builder $sameOrNull) use ($tableName): void {
                                            $sameOrNull->whereNull("{$tableName}.company_id")
                                                ->orWhereColumn("{$tableName}.company_id", 'debts.company_id');
                                        });
                                })->orWhere(function (Builder $parentNull) use ($tableName, $companyIds): void {
                                    $parentNull->whereNull('debts.company_id')
                                        ->whereIn("{$tableName}.company_id", $companyIds);
                                });
                            });
                        });
                })->orWhere(function (Builder $noParent) use ($tableName, $companyIds): void {
                    $noParent->whereNull("{$tableName}.debt_id")
                        ->whereIn("{$tableName}.company_id", $companyIds);
                });
            });

            if ($restrictedBranchId !== null) {
                $q->where(function (Builder $b) use ($tableName, $restrictedBranchId): void {
                    $b->where(function (Builder $own) use ($tableName, $restrictedBranchId): void {
                        $own->whereNotNull("{$tableName}.employee_id")
                            ->whereHas('employee', fn (Builder $e) => $e->where('branch_id', $restrictedBranchId));
                    })->orWhere(function (Builder $parent) use ($tableName, $restrictedBranchId): void {
                        $parent->whereNull("{$tableName}.employee_id")
                            ->whereHas('debt.employee', fn (Builder $e) => $e->where('branch_id', $restrictedBranchId));
                    });
                });
            }

            return true;
        }

        if ($instance instanceof Installment) {
            $q->where(function (Builder $c) use ($tableName, $companyIds): void {
                $c->whereIn("{$tableName}.company_id", $companyIds)
                    ->orWhere(function (Builder $fallback) use ($tableName, $companyIds): void {
                        $fallback->whereNull("{$tableName}.company_id")
                            ->whereNotNull("{$tableName}.employee_id")
                            ->whereHas('employee', fn (Builder $e) => $e->whereIn('employees.company_id', $companyIds));
                    });
            });

            if ($restrictedBranchId !== null) {
                $q->whereNotNull("{$tableName}.employee_id")
                    ->whereHas('employee', fn (Builder $e) => $e->where('branch_id', $restrictedBranchId));
            }

            return true;
        }

        if ($instance instanceof InstallmentPayment) {
            $q->where(function (Builder $c) use ($tableName, $companyIds): void {
                $c->where(function (Builder $withParent) use ($tableName, $companyIds): void {
                    $withParent->whereNotNull("{$tableName}.installment_id")
                        ->whereHas('installment', function (Builder $i) use ($tableName, $companyIds): void {
                            $i->where(function (Builder $match) use ($tableName, $companyIds): void {
                                $match->where(function (Builder $parentSet) use ($tableName, $companyIds): void {
                                    $parentSet->whereIn('installments.company_id', $companyIds)
                                        ->where(function (Builder $sameOrNull) use ($tableName): void {
                                            $sameOrNull->whereNull("{$tableName}.company_id")
                                                ->orWhereColumn("{$tableName}.company_id", 'installments.company_id');
                                        });
                                })->orWhere(function (Builder $parentNull) use ($tableName, $companyIds): void {
                                    $parentNull->whereNull('installments.company_id')
                                        ->whereIn("{$tableName}.company_id", $companyIds);
                                });
                            });
                        });
                })->orWhere(function (Builder $noParent) use ($tableName, $companyIds): void {
                    $noParent->whereNull("{$tableName}.installment_id")
                        ->whereIn("{$tableName}.company_id", $companyIds);
                });
            });

            if ($restrictedBranchId !== null) {
                $q->where(function (Builder $b) use ($tableName, $restrictedBranchId): void {
                    $b->where(function (Builder $own) use ($tableName, $restrictedBranchId): void {
                        $own->whereNotNull("{$tableName}.employee_id")
                            ->whereHas('employee', fn (Builder $e) => $e->where('branch_id', $restrictedBranchId));
                    })->orWhere(function (Builder $parent) use ($tableName, $restrictedBranchId): void {
                        $parent->whereNull("{$tableName}.employee_id")
                            ->whereHas('installment.employee', fn (Builder $e) => $e->where('branch_id', $restrictedBranchId));
                    });
                });
            }

            return true;
        }

        if ($instance instanceof ViolationTransaction) {
            $q->where(function (Builder $c) use ($tableName, $companyIds): void {
                $c->where(function (Builder $withParent) use ($tableName, $companyIds): void {
                    $withParent->whereNotNull("{$tableName}.violation_id")
                        ->whereHas('violation', function (Builder $v) use ($tableName, $companyIds): void {
                            $v->where(function (Builder $match) use ($tableName, $companyIds): void {
                                $match->where(function (Builder $parentSet) use ($tableName, $companyIds): void {
                                    $parentSet->whereIn('violations.company_id', $companyIds)
                                        ->where(function (Builder $sameOrNull) use ($tableName): void {
                                            $sameOrNull->whereNull("{$tableName}.company_id")
                                                ->orWhereColumn("{$tableName}.company_id", 'violations.company_id');
                                        });
                                })->orWhere(function (Builder $parentNull) use ($tableName, $companyIds): void {
                                    $parentNull->whereNull('violations.company_id')
                                        ->whereIn("{$tableName}.company_id", $companyIds);
                                });
                            });
                        });
                })->orWhere(function (Builder $noParent) use ($tableName, $companyIds): void {
                    $noParent->whereNull("{$tableName}.violation_id")
                        ->whereIn("{$tableName}.company_id", $companyIds);
                });
            });

            return true;
        }

        if ($instance instanceof TaskAssignmentItem) {
            $q->where(function (Builder $c) use ($tableName, $companyIds): void {
                $c->where(function (Builder $withParent) use ($tableName, $companyIds): void {
                    $withParent->whereNotNull("{$tableName}.task_assignment_id")
                        ->whereHas('taskAssignment', function (Builder $ta) use ($tableName, $companyIds): void {
                            $ta->where(function (Builder $branch) use ($tableName, $companyIds): void {
                                $branch->whereHas('employee', function (Builder $e) use ($tableName, $companyIds): void {
                                    $e->whereIn('employees.company_id', $companyIds)
                                        ->where(function (Builder $match) use ($tableName): void {
                                            $match->whereNull("{$tableName}.company_id")
                                                ->orWhereColumn("{$tableName}.company_id", 'employees.company_id');
                                        });
                                })->orWhere(function (Builder $noParentCompany) use ($tableName, $companyIds): void {
                                    $noParentCompany->whereDoesntHave('employee', fn (Builder $e) => $e->whereNotNull('employees.company_id'))
                                        ->whereIn("{$tableName}.company_id", $companyIds);
                                });
                            });
                        });
                })->orWhere(function (Builder $noParent) use ($tableName, $companyIds): void {
                    $noParent->whereNull("{$tableName}.task_assignment_id")
                        ->whereIn("{$tableName}.company_id", $companyIds);
                });
            });

            if ($restrictedBranchId !== null) {
                $q->whereHas('taskAssignment.employee', fn (Builder $e) => $e->where('branch_id', $restrictedBranchId));
            }

            return true;
        }

        if ($instance instanceof Ticket) {
            $q->where(function (Builder $c) use ($tableName, $companyIds): void {
                $c->whereIn("{$tableName}.company_id", $companyIds)
                    ->orWhere(function (Builder $fallback) use ($tableName, $companyIds): void {
                        $fallback->whereNull("{$tableName}.company_id")
                            ->whereNotNull("{$tableName}.user_id")
                            ->whereHas('user.employee', fn (Builder $e) => $e->whereIn('employees.company_id', $companyIds));
                    });
            });

            return true;
        }

        return false;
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
     * Scope records for users assigned to a specific branch, allowing all branches
     * inside companies supervised via Layer 3 while preserving branch restrictions elsewhere.
     */
    protected static function scopeForBranchUser(Builder $query, User $user, Model $instance, string $tableName, string $modelClass): Builder
    {
        $supervisedIds = Layer3CompanySupervisionService::getSupervisedCompanyIds($user);
        $accessibleIds = CompanyFormService::getAuthorizedCompanyIds($user);

        if ($modelClass === Branch::class) {
            if ($supervisedIds !== []) {
                return $query->where(function (Builder $q) use ($tableName, $supervisedIds, $user): void {
                    $q->whereIn("{$tableName}.company_id", $supervisedIds)
                        ->orWhere("{$tableName}.id", $user->branch_id);
                });
            }

            return $query->where("{$tableName}.id", $user->branch_id);
        }

        if ($tableName === 'departments') {
            return static::scopeDepartmentsForCompanies($query, $tableName, $accessibleIds);
        }

        $hasCompanyColumn = static::modelHasColumn($tableName, 'company_id');
        $hasBranchColumn = static::modelHasColumn($tableName, 'branch_id');
        $hasEmployeeRelation = method_exists($instance, 'employee');

        if ($supervisedIds !== []) {
            if ($hasCompanyColumn && $hasBranchColumn) {
                return $query->where(function (Builder $q) use ($tableName, $supervisedIds, $accessibleIds, $user): void {
                    $q->whereIn("{$tableName}.company_id", $supervisedIds)
                        ->orWhere(function (Builder $normal) use ($tableName, $accessibleIds, $user): void {
                            $normal->where("{$tableName}.branch_id", $user->branch_id);
                            if ($accessibleIds !== []) {
                                $normal->whereIn("{$tableName}.company_id", $accessibleIds);
                            } else {
                                $normal->whereRaw('1 = 0');
                            }
                        });
                });
            }

            if ($hasCompanyColumn && $hasEmployeeRelation) {
                return $query->where(function (Builder $q) use ($tableName, $supervisedIds, $accessibleIds, $user): void {
                    $q->whereIn("{$tableName}.company_id", $supervisedIds)
                        ->orWhere(function (Builder $normal) use ($tableName, $accessibleIds, $user): void {
                            $normal->whereHas('employee', fn (Builder $e) => $e->where('branch_id', $user->branch_id));
                            if ($accessibleIds !== []) {
                                $normal->whereIn("{$tableName}.company_id", $accessibleIds);
                            } else {
                                $normal->whereRaw('1 = 0');
                            }
                        });
                });
            }

            if ($hasCompanyColumn) {
                return $accessibleIds !== []
                    ? $query->whereIn("{$tableName}.company_id", $accessibleIds)
                    : $query->whereRaw('1 = 0');
            }

            if ($hasEmployeeRelation) {
                return $query->whereHas('employee', function (Builder $q) use ($supervisedIds, $user): void {
                    $q->where(fn (Builder $sub) => $sub->whereIn('company_id', $supervisedIds)->orWhere('branch_id', $user->branch_id));
                });
            }

            if ($hasBranchColumn) {
                return $query->where("{$tableName}.branch_id", $user->branch_id);
            }

            return $query;
        }

        if ($hasBranchColumn) {
            return $query->where("{$tableName}.branch_id", $user->branch_id);
        }

        if ($hasEmployeeRelation) {
            return $query->whereHas('employee', fn ($q) => $q->where('branch_id', $user->branch_id));
        }

        if ($hasCompanyColumn) {
            return $accessibleIds !== []
                ? $query->whereIn("{$tableName}.company_id", $accessibleIds)
                : $query->whereRaw('1 = 0');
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
     * Check whether global (company_id IS NULL) rows of an optional-company catalog
     * should be visible to a user holding an explicit view permission.
     */
    protected static function isOptionalCatalogVisibleGlobally(
        CompanyAuthorizationService $auth,
        string $modelClass,
        bool $hasExplicit,
    ): bool {
        return $hasExplicit && $auth->isOptionalCompanyCatalogModel($modelClass);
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
