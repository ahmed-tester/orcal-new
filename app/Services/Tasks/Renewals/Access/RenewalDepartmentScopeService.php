<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class RenewalDepartmentScopeService
{
    public static function isUserActive(User $user): bool
    {
        $status = $user->status instanceof GeneralStatus ? $user->status->value : (string) $user->status;

        return $status === GeneralStatus::ACTIVE->value;
    }

    public static function isEmployeeEligibleForRenewalTask(User $user, Employee $employee): bool
    {
        if (! EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee)) {
            return false;
        }

        if ($user->user_type === UserType::EMPLOYEE) {
            $nationality = $employee->relationLoaded('details')
                ? $employee->details?->nationality
                : $employee->details()->value('nationality');

            return Layer3CompanySupervisionService::isSaudiNationality($nationality);
        }

        return true;
    }

    public static function isPreloadedClaimantEligible(?User $user, ?string $nationality): bool
    {
        if (! $user instanceof User || ! self::isUserActive($user)) {
            return false;
        }

        if ($user->user_type === UserType::EMPLOYEE
            && ! Layer3CompanySupervisionService::isSaudiNationality($nationality)) {
            return false;
        }

        return true;
    }

    /**
     * Resolve all company IDs covered by active Layer 3 subdepartments under
     * a given active Layer 1 administration. Never treats is_global as all companies.
     *
     * @return array<int, int>
     */
    public static function companyIdsCoveredByAdministration(Department $administration): array
    {
        if ($administration->parent_id !== null || ! self::isDepartmentActive($administration)) {
            return [];
        }

        $allActive = Department::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->with('companies:id')
            ->get(['id', 'parent_id', 'company_id', 'is_global', 'status']);

        $childrenByParent = $allActive->groupBy('parent_id');
        $visited = [(int) $administration->id => true];
        $companyIds = [];

        foreach ($childrenByParent->get($administration->id, collect()) as $layer2) {
            if (isset($visited[(int) $layer2->id])) {
                continue;
            }
            $visited[(int) $layer2->id] = true;

            foreach ($childrenByParent->get($layer2->id, collect()) as $layer3) {
                if (isset($visited[(int) $layer3->id])) {
                    continue;
                }
                $visited[(int) $layer3->id] = true;

                foreach (self::assignedCompanyIdsForLayer3($layer3) as $cid) {
                    $companyIds[$cid] = $cid;
                }
            }
        }

        return array_values($companyIds);
    }

    /**
     * Resolve all company IDs covered by all active Layer 1 administrations
     * currently managed by the given employee.
     *
     * @return array<int, int>
     */
    public static function coveredCompanyIdsForManager(Employee $employee): array
    {
        if (! EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee)) {
            return [];
        }

        $administrations = Department::query()
            ->whereNull('parent_id')
            ->where('status', GeneralStatus::ACTIVE->value)
            ->where('manager_id', $employee->id)
            ->get();

        if ($administrations->isEmpty()) {
            return [];
        }

        $companyIds = [];
        foreach ($administrations as $administration) {
            foreach (self::companyIdsCoveredByAdministration($administration) as $cid) {
                $companyIds[$cid] = $cid;
            }
        }

        return array_values($companyIds);
    }

    /**
     * Resolve active owned company IDs for a user, strictly requiring
     * both users.status = active and owners.status = active.
     *
     * @return list<int>
     */
    public static function activeOwnedCompanyIdsForUser(User $user): array
    {
        if (! self::isUserActive($user)) {
            return [];
        }

        $ids = Owner::query()
            ->where('user_id', $user->getKey())
            ->where('status', GeneralStatus::ACTIVE->value)
            ->pluck('company_id')
            ->all();

        return Layer3CompanySupervisionService::normalizeIds($ids);
    }

    public static function isActiveOwnerOfCompany(User $user, int $companyId): bool
    {
        if ($companyId <= 0 || ! self::isUserActive($user)) {
            return false;
        }

        return in_array($companyId, self::activeOwnedCompanyIdsForUser($user), true);
    }

    /**
     * Active owner user IDs for a company (owners.status = active AND users.status = active).
     *
     * @return list<int>
     */
    public static function activeOwnerUserIdsForCompany(int $companyId): array
    {
        if ($companyId <= 0) {
            return [];
        }

        $ids = Owner::query()
            ->where('company_id', $companyId)
            ->where('status', GeneralStatus::ACTIVE->value)
            ->whereHas('user', fn (Builder $q) => $q->where('status', GeneralStatus::ACTIVE->value))
            ->pluck('user_id')
            ->all();

        return Layer3CompanySupervisionService::normalizeIds($ids);
    }

    /**
     * Companies where the user holds v2 renewal responsibility
     * (active actual ownership UNION eligible Layer 3 supervision).
     *
     * @return list<int>
     */
    public static function v2ResponsibleCompanyIdsForUser(User $user, bool $fresh = false): array
    {
        if (! self::isUserActive($user)) {
            return [];
        }

        $owned = self::activeOwnedCompanyIdsForUser($user);
        $supervised = Layer3CompanySupervisionService::getSupervisedCompanyIds($user, $fresh);

        return Layer3CompanySupervisionService::normalizeIds(array_merge($owned, $supervised));
    }

    public static function isActiveOwnerOrLayer3Supervisor(User $user, int $companyId, bool $fresh = false): bool
    {
        if ($companyId <= 0 || ! self::isUserActive($user)) {
            return false;
        }

        return self::isActiveOwnerOfCompany($user, $companyId)
            || Layer3CompanySupervisionService::supervisesCompany($user, $companyId, $fresh);
    }

    public static function userRestrictedBranchId(User $user, ?int $companyId = null): ?int
    {
        if ($user->isSuperAdmin() || (method_exists($user, 'canAccessAllBranches') && $user->canAccessAllBranches())) {
            return null;
        }

        if ($companyId !== null && app(CompanyAuthorizationService::class)->canAccessAllBranchesForCompany($user, $companyId)) {
            return null;
        }

        $branchId = $user->employee?->branch_id ?? $user->branch_id;

        return $branchId !== null ? (int) $branchId : null;
    }

    public static function isDepartmentActive(Department $department): bool
    {
        $status = $department->status instanceof GeneralStatus ? $department->status->value : (string) $department->status;

        return $status === GeneralStatus::ACTIVE->value && ! $department->trashed();
    }

    /**
     * @return array<int, int>
     */
    public static function assignedCompanyIdsForLayer3(Department $layer3): array
    {
        $pivotIds = $layer3->relationLoaded('companies')
            ? $layer3->companies->pluck('id')->map(fn ($id) => (int) $id)->all()
            : $layer3->companies()->pluck('companies.id')->map(fn ($id) => (int) $id)->all();

        if ($pivotIds !== []) {
            return array_values(array_unique($pivotIds));
        }

        if ($layer3->is_global) {
            return [];
        }

        return $layer3->company_id ? [(int) $layer3->company_id] : [];
    }

    /**
     * @param  Collection<int|string, Collection<int, Department>>  $childrenByParent
     */
    public static function administrationCoversCompany(Department $root, int $companyId, Collection $childrenByParent): bool
    {
        $visited = [(int) $root->id => true];

        foreach ($childrenByParent->get($root->id, collect()) as $layer2) {
            if (isset($visited[(int) $layer2->id])) {
                continue;
            }
            $visited[(int) $layer2->id] = true;

            foreach ($childrenByParent->get($layer2->id, collect()) as $layer3) {
                if (isset($visited[(int) $layer3->id])) {
                    continue;
                }
                $visited[(int) $layer3->id] = true;

                if (in_array($companyId, self::assignedCompanyIdsForLayer3($layer3), true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
