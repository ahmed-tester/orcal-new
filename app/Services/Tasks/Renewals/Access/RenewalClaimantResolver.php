<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class RenewalClaimantResolver
{
    /**
     * Build a request-scoped, zero-N+1 resolver for eligible managers across all
     * companies and document types. Eager-loads active departments, managers,
     * users, and permissions once.
     *
     * @return \Closure(int, string): Collection<int, Employee>
     */
    public static function buildEligibleManagersResolver(): \Closure
    {
        $rootRecords = self::loadEligibleV1RootRecords();
        $memo = [];

        return static function (int $companyId, string $documentType) use (&$memo, $rootRecords): Collection {
            $cacheKey = $companyId.':'.$documentType;
            if (isset($memo[$cacheKey])) {
                return $memo[$cacheKey];
            }

            if ($companyId <= 0 || ! RenewalDocumentRegistry::isValidType($documentType)) {
                return $memo[$cacheKey] = collect();
            }

            $permission = RenewalDocumentRegistry::permissionFor($documentType);
            $matched = [];

            foreach ($rootRecords as $entry) {
                $empId = (int) $entry['employee']->id;
                if (isset($matched[$empId])) {
                    continue;
                }
                if (isset($entry['companies'][$companyId]) && isset($entry['perms'][$permission])) {
                    $matched[$empId] = $entry['employee'];
                }
            }

            return $memo[$cacheKey] = collect(array_values($matched));
        };
    }

    /**
     * Return all eligible Layer 1 manager employees who can claim a renewal request
     * for the given company and document type. Deduplicated by employee ID.
     * Does NOT use Gate::before / super_admin bypass.
     *
     * @return Collection<int, Employee>
     */
    public static function eligibleManagersFor(int $companyId, string $documentType): Collection
    {
        if ($companyId <= 0 || ! RenewalDocumentRegistry::isValidType($documentType)) {
            return collect();
        }

        $permission = RenewalDocumentRegistry::permissionFor($documentType);

        $allActive = Department::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->with(['companies:id', 'manager.user'])
            ->get(['id', 'parent_id', 'manager_id', 'company_id', 'is_global', 'status']);

        $childrenByParent = $allActive->groupBy('parent_id');
        $roots = $allActive->whereNull('parent_id')->filter(fn (Department $d) => $d->manager_id !== null);

        $eligibleByEmployeeId = [];

        foreach ($roots as $root) {
            $manager = $root->manager;
            if (! $manager instanceof Employee || isset($eligibleByEmployeeId[(int) $manager->id])) {
                continue;
            }

            if (! EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($manager)) {
                continue;
            }

            $user = $manager->user;
            if (! $user instanceof User || ! RenewalLegacyPermissionService::userHasExplicitRenewalPermission($user, $permission)) {
                continue;
            }

            if (! RenewalDepartmentScopeService::administrationCoversCompany($root, $companyId, $childrenByParent)) {
                continue;
            }

            $eligibleByEmployeeId[(int) $manager->id] = $manager;
        }

        return collect(array_values($eligibleByEmployeeId));
    }

    /**
     * Return all eligible v2 claimant employees for a company:
     * active company owners with eligible Saudi employee record UNION active eligible Layer 3 supervisors.
     * Deduplicated by employee ID (or user ID in currentRead mode).
     *
     * @return Collection<int, Employee>
     */
    public static function eligibleClaimantsForCompany(int $companyId, bool $currentRead = false): Collection
    {
        if ($companyId <= 0) {
            return collect();
        }

        if ($currentRead) {
            return RenewalClaimantCurrentReadLoader::loadForCompany($companyId);
        }

        $ownerUserIds = RenewalDepartmentScopeService::activeOwnerUserIdsForCompany($companyId);
        $supervisorUserIds = array_keys(
            app(Layer3CompanySupervisionService::class)->resolveSupervisorUserIdsForCompany($companyId)
        );

        $candidateUserIds = Layer3CompanySupervisionService::normalizeIds(
            array_merge($ownerUserIds, $supervisorUserIds)
        );

        if ($candidateUserIds === []) {
            return collect();
        }

        $employees = Employee::query()
            ->whereIn('user_id', $candidateUserIds)
            ->where('status', GeneralStatus::ACTIVE->value)
            ->nonTemporary()
            ->saudi()
            ->whereHas('user', function (Builder $u): void {
                $u->where('status', GeneralStatus::ACTIVE->value)
                    ->where(function (Builder $t): void {
                        $t->whereNull('user_type')
                            ->orWhere('user_type', '!=', UserType::FOREIGN_EMPLOYEE->value);
                    });
            })
            ->with(['user', 'details:id,employee_id,nationality'])
            ->orderBy('id')
            ->get();

        $matchedByEmployeeId = [];
        foreach ($employees as $employee) {
            if (! RenewalDepartmentScopeService::isPreloadedClaimantEligible($employee->user, $employee->details?->nationality)) {
                continue;
            }

            $matchedByEmployeeId[(int) $employee->id] = $employee;
        }

        return collect(array_values($matchedByEmployeeId));
    }

    /**
     * Request-scoped, zero-N+1 batch resolver for v2 eligible claimants across companies.
     *
     * @return \Closure(int, string): Collection<int, Employee>
     */
    public static function buildEligibleClaimantsResolver(): \Closure
    {
        return RenewalClaimantBatchLoader::buildResolver();
    }

    public static function canBeAssignedAsTarget(Employee $targetEmployee, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal()) {
            return false;
        }

        $targetUser = $targetEmployee->user;
        if (! $targetUser instanceof User || ! RenewalDepartmentScopeService::isUserActive($targetUser)) {
            return false;
        }

        if (! RenewalDepartmentScopeService::isEmployeeEligibleForRenewalTask($targetUser, $targetEmployee)) {
            return false;
        }

        if ($request->isRenewalV2()) {
            return RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($targetUser, (int) $request->company_id, fresh: true);
        }

        $documentType = (string) ($request->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($documentType)) {
            return false;
        }

        return RenewalLegacyPermissionService::userHasExplicitRenewalPermission($targetUser, RenewalDocumentRegistry::permissionFor($documentType))
            && in_array((int) $request->company_id, RenewalDepartmentScopeService::coveredCompanyIdsForManager($targetEmployee), true);
    }

    /**
     * @return array<int, string>
     */
    public static function reassignTargetOptions(UnifiedDeficiencyTask $request): array
    {
        if (! $request->isDocumentRenewal()) {
            return [];
        }

        $documentType = (string) ($request->metadata['document_type'] ?? '');
        $candidates = $request->isRenewalV2()
            ? self::eligibleClaimantsForCompany((int) $request->company_id)
            : (RenewalDocumentRegistry::isValidType($documentType)
                ? self::eligibleManagersFor((int) $request->company_id, $documentType)
                : collect());

        $currentId = (int) ($request->responsible_employee_id ?? 0);

        return $candidates
            ->filter(fn (Employee $emp): bool => (int) $emp->id !== $currentId)
            ->mapWithKeys(fn (Employee $emp): array => [
                (int) $emp->id => (string) ($emp->user?->name ?? $emp->employee_number ?? ('#'.$emp->id)),
            ])
            ->all();
    }

    /**
     * @return list<array{employee: Employee, perms: array<string, int>, companies: array<int, true>}>
     */
    private static function loadEligibleV1RootRecords(): array
    {
        $allActive = Department::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->with(['companies:id', 'manager.user.permissions:id,name', 'manager.user.roles.permissions:id,name'])
            ->get(['id', 'parent_id', 'manager_id', 'company_id', 'is_global', 'status']);

        $childrenByParent = $allActive->groupBy('parent_id');
        $roots = $allActive->whereNull('parent_id')->filter(fn (Department $d) => $d->manager_id !== null);

        $managerIds = $roots->pluck('manager_id')->filter()->unique()->values()->all();
        $eligibleSaudiIds = $managerIds !== []
            ? Employee::query()
                ->nonTemporary()
                ->saudi()
                ->where('status', GeneralStatus::ACTIVE->value)
                ->whereHas('user', fn ($u) => $u->whereNull('user_type')->orWhere('user_type', '!=', UserType::FOREIGN_EMPLOYEE->value))
                ->whereIn('id', $managerIds)
                ->pluck('id')
                ->flip()
                ->all()
            : [];

        $rootRecords = [];
        foreach ($roots as $root) {
            $manager = $root->manager;
            if (! $manager instanceof Employee || ! isset($eligibleSaudiIds[(int) $manager->id])) {
                continue;
            }

            $empStatus = $manager->status instanceof GeneralStatus ? $manager->status->value : (string) $manager->status;
            if ($manager->employment_type === EmploymentType::TEMPORARY || $empStatus !== GeneralStatus::ACTIVE->value) {
                continue;
            }

            $user = $manager->user;
            if (! $user instanceof User || $user->user_type === UserType::FOREIGN_EMPLOYEE) {
                continue;
            }

            $directNames = $user->permissions->pluck('name')->all();
            $roleNames = $user->roles->flatMap(fn ($r) => $r->permissions->pluck('name'))->all();
            $explicitPerms = array_flip(array_unique(array_merge($directNames, $roleNames)));

            $coveredCompanies = self::collectCoveredCompaniesForRoot($root, $childrenByParent);
            if ($coveredCompanies === []) {
                continue;
            }

            $rootRecords[] = [
                'employee' => $manager,
                'perms' => $explicitPerms,
                'companies' => $coveredCompanies,
            ];
        }

        return $rootRecords;
    }

    /**
     * @param  Collection<int|string, Collection<int, Department>>  $childrenByParent
     * @return array<int, true>
     */
    private static function collectCoveredCompaniesForRoot(Department $root, Collection $childrenByParent): array
    {
        $coveredCompanies = [];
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

                foreach (RenewalDepartmentScopeService::assignedCompanyIdsForLayer3($layer3) as $cid) {
                    $coveredCompanies[$cid] = true;
                }
            }
        }

        return $coveredCompanies;
    }
}
