<?php

namespace App\Services\Tasks\Renewals;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\TreasuryTransactionType;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Owner;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use App\Services\Departments\DepartmentHierarchyService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Operations\OperationsAuditService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class DocumentRenewalAccessService
{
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

        // Layer 2 children
        foreach ($childrenByParent->get($administration->id, collect()) as $layer2) {
            if (isset($visited[(int) $layer2->id])) {
                continue;
            }
            $visited[(int) $layer2->id] = true;

            // Layer 3 children under Layer 2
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
     * Build a request-scoped, zero-N+1 resolver for eligible managers across all
     * companies and document types. Eager-loads active departments, managers,
     * users, and permissions once.
     *
     * @return \Closure(int, string): Collection<int, Employee>
     */
    public static function buildEligibleManagersResolver(): \Closure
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
            if (
                $manager->employment_type === EmploymentType::TEMPORARY
                || $empStatus !== GeneralStatus::ACTIVE->value
            ) {
                continue;
            }

            $user = $manager->user;
            if (! $user instanceof User || $user->user_type === UserType::FOREIGN_EMPLOYEE) {
                continue;
            }

            $directNames = $user->permissions->pluck('name')->all();
            $roleNames = $user->roles->flatMap(fn ($r) => $r->permissions->pluck('name'))->all();
            $explicitPerms = array_flip(array_unique(array_merge($directNames, $roleNames)));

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
                    foreach (self::assignedCompanyIdsForLayer3($layer3) as $cid) {
                        $coveredCompanies[$cid] = true;
                    }
                }
            }

            if ($coveredCompanies === []) {
                continue;
            }

            $rootRecords[] = [
                'employee' => $manager,
                'perms' => $explicitPerms,
                'companies' => $coveredCompanies,
            ];
        }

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
            if (! $manager instanceof Employee) {
                continue;
            }

            if (isset($eligibleByEmployeeId[(int) $manager->id])) {
                continue;
            }

            if (! EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($manager)) {
                continue;
            }

            $user = $manager->user;
            if (! $user instanceof User || ! self::userHasExplicitRenewalPermission($user, $permission)) {
                continue;
            }

            if (! self::administrationCoversCompany($root, $companyId, $childrenByParent)) {
                continue;
            }

            $eligibleByEmployeeId[(int) $manager->id] = $manager;
        }

        return collect(array_values($eligibleByEmployeeId));
    }

    /**
     * Check whether the user holds the renewal permission explicitly
     * (direct or role-granted), ignoring Gate::before super_admin bypass.
     */
    public static function userHasExplicitRenewalPermission(User $user, string $permission): bool
    {
        if (! RenewalDocumentRegistry::isRenewalPermission($permission)) {
            return false;
        }

        if ($user->permissions()->where('name', $permission)->exists()) {
            return true;
        }

        return $user->roles()
            ->whereHas('permissions', fn ($q) => $q->where('name', $permission))
            ->exists();
    }

    /**
     * @return array<int, string>
     */
    public static function directRenewalPermissions(User $user): array
    {
        return $user->permissions()
            ->whereIn('name', RenewalDocumentRegistry::allPermissionKeys())
            ->pluck('name')
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function roleInheritedRenewalPermissions(User $user): array
    {
        return $user->roles()
            ->with(['permissions' => fn ($q) => $q->whereIn('name', RenewalDocumentRegistry::allPermissionKeys())])
            ->get()
            ->flatMap(fn ($role) => $role->permissions->pluck('name'))
            ->unique()
            ->values()
            ->all();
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

    /**
     * Live single-source-of-truth resolver for eligible v2 renewal claimants of a company:
     * active actual owners + eligible Layer 3 supervisors, deduplicated by user_id and
     * filtered to active, non-temporary Saudi employees (deduplicated by employee_id).
     *
     * When $currentRead is true (inside a transaction before auto-assignment), uses
     * sharedLock() in a fixed deterministic order (owners -> departments -> employees -> users)
     * so MySQL REPEATABLE READ observes latest committed membership/ownership changes.
     *
     * @return Collection<int, Employee>
     */
    public static function eligibleClaimantsForCompany(int $companyId, bool $currentRead = false): Collection
    {
        if ($companyId <= 0) {
            return collect();
        }

        if ($currentRead) {
            return self::eligibleClaimantsForCompanyCurrentRead($companyId);
        }

        $ownerUserIds = self::activeOwnerUserIdsForCompany($companyId);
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
            if (! $employee->user instanceof User || ! self::isUserActive($employee->user)) {
                continue;
            }

            if ($employee->user->user_type === UserType::EMPLOYEE
                && ! Layer3CompanySupervisionService::isSaudiNationality($employee->details?->nationality)) {
                continue;
            }

            $matchedByEmployeeId[(int) $employee->id] = $employee;
        }

        return collect(array_values($matchedByEmployeeId));
    }

    /**
     * Current-read transactional variant of eligibleClaimantsForCompany() using sharedLock()
     * scoped strictly to $companyId and its department ancestors (no full-table department lock
     * and no unlocked eager-load queries for pivot/details relations).
     *
     * Deterministic lock order:
     * owners (company) -> company_department (company) -> departments (L3 + L2 + L1 ancestors)
     * -> employees -> employee_details -> users.
     *
     * @return Collection<int, Employee>
     */
    private static function eligibleClaimantsForCompanyCurrentRead(int $companyId): Collection
    {
        $supervision = app(Layer3CompanySupervisionService::class);
        $supervision->invalidateCache();

        // 1. Current read on active owners for this company
        $ownerUserIds = Owner::query()
            ->where('company_id', $companyId)
            ->where('status', GeneralStatus::ACTIVE->value)
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->sharedLock()
            ->pluck('user_id')
            ->all();
        $ownerUserIds = Layer3CompanySupervisionService::normalizeIds($ownerUserIds);

        // 2. Current read on company_department pivot rows for this company (narrowed)
        $pivotDeptIds = DB::table('company_department')
            ->where('company_id', $companyId)
            ->orderBy('department_id')
            ->sharedLock()
            ->pluck('department_id')
            ->all();

        $directDeptIds = Department::query()
            ->where('company_id', $companyId)
            ->whereNotNull('parent_id')
            ->orderBy('id')
            ->sharedLock()
            ->pluck('id')
            ->all();

        $candidateLayer3Ids = Layer3CompanySupervisionService::normalizeIds(
            array_merge($pivotDeptIds, $directDeptIds)
        );

        // 3. Current read on ONLY the candidate Layer 3 departments and their Layer 2 & Layer 1 ancestors
        $validLayer3DeptIds = [];
        if ($candidateLayer3Ids !== []) {
            $layer3Depts = Department::query()
                ->whereIn('id', $candidateLayer3Ids)
                ->orderBy('id')
                ->sharedLock()
                ->get(['id', 'parent_id', 'company_id', 'is_global', 'status', 'deleted_at']);

            // Load all pivot company IDs for these candidate Layer 3 departments with sharedLock()
            $pivotRows = DB::table('company_department')
                ->whereIn('department_id', $candidateLayer3Ids)
                ->orderBy('department_id')
                ->orderBy('company_id')
                ->sharedLock()
                ->get(['department_id', 'company_id']);

            $companiesByDeptId = [];
            foreach ($pivotRows as $row) {
                $companyModel = new Company;
                $companyModel->id = (int) $row->company_id;
                $companiesByDeptId[(int) $row->department_id][] = $companyModel;
            }

            foreach ($layer3Depts as $dept) {
                $dept->setRelation('companies', collect($companiesByDeptId[(int) $dept->id] ?? []));
            }

            $layer2Ids = Layer3CompanySupervisionService::normalizeIds(
                $layer3Depts->pluck('parent_id')->filter()->all()
            );
            $layer2Depts = $layer2Ids !== []
                ? Department::query()
                    ->whereIn('id', $layer2Ids)
                    ->orderBy('id')
                    ->sharedLock()
                    ->get(['id', 'parent_id', 'company_id', 'is_global', 'status', 'deleted_at'])
                : collect();

            $layer1Ids = Layer3CompanySupervisionService::normalizeIds(
                $layer2Depts->pluck('parent_id')->filter()->all()
            );
            $layer1Depts = $layer1Ids !== []
                ? Department::query()
                    ->whereIn('id', $layer1Ids)
                    ->orderBy('id')
                    ->sharedLock()
                    ->get(['id', 'parent_id', 'company_id', 'is_global', 'status', 'deleted_at'])
                : collect();

            $departmentsById = $layer3Depts
                ->concat($layer2Depts)
                ->concat($layer1Depts)
                ->keyBy('id');

            foreach ($layer3Depts as $department) {
                if ($department->parent_id === null || $department->trashed() || ! Layer3CompanySupervisionService::isActiveStatus($department->status)) {
                    continue;
                }

                $chain = $supervision->validateDepartmentChain(
                    department: $department,
                    fresh: false,
                    alreadyReloaded: true,
                    departmentsById: $departmentsById,
                );

                if ($chain['ok'] && in_array($companyId, $chain['company_ids'], true)) {
                    $validLayer3DeptIds[] = (int) $department->id;
                }
            }
        }

        if ($ownerUserIds === [] && $validLayer3DeptIds === []) {
            return collect();
        }

        // 4. Current read on candidate employees (without unlocked eager-load)
        $employees = Employee::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->nonTemporary()
            ->saudi()
            ->whereNotNull('user_id')
            ->where(function (Builder $q) use ($ownerUserIds, $validLayer3DeptIds): void {
                if ($ownerUserIds !== []) {
                    $q->orWhereIn('user_id', $ownerUserIds);
                }
                if ($validLayer3DeptIds !== []) {
                    $q->orWhereIn('department_id', $validLayer3DeptIds);
                }
            })
            ->orderBy('id')
            ->sharedLock()
            ->get();

        if ($employees->isEmpty()) {
            return collect();
        }

        // 5. Current read on employee_details for matched employees
        $employeeIds = Layer3CompanySupervisionService::normalizeIds($employees->pluck('id')->all());
        $detailsByEmployeeId = EmployeeDetail::query()
            ->whereIn('employee_id', $employeeIds)
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'employee_id', 'nationality'])
            ->keyBy('employee_id');

        // 6. Current read on users for matched employees
        $userIds = Layer3CompanySupervisionService::normalizeIds($employees->pluck('user_id')->all());
        $activeUsersById = User::query()
            ->whereIn('id', $userIds)
            ->where('status', GeneralStatus::ACTIVE->value)
            ->where(function (Builder $t): void {
                $t->whereNull('user_type')
                    ->orWhere('user_type', '!=', UserType::FOREIGN_EMPLOYEE->value);
            })
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy('id');

        $matchedByUserId = [];
        $matchedByEmployeeId = [];
        foreach ($employees as $employee) {
            $uid = (int) $employee->user_id;
            if (isset($matchedByUserId[$uid])) {
                continue;
            }

            $user = $activeUsersById->get($uid);
            if (! $user instanceof User || ! self::isUserActive($user)) {
                continue;
            }

            $detail = $detailsByEmployeeId->get((int) $employee->id);
            $employee->setRelation('details', $detail);

            if ($user->user_type === UserType::EMPLOYEE
                && ! Layer3CompanySupervisionService::isSaudiNationality($detail?->nationality)) {
                continue;
            }

            $employee->setRelation('user', $user);
            $matchedByUserId[$uid] = true;
            $matchedByEmployeeId[(int) $employee->id] = $employee;
        }

        return collect(array_values($matchedByEmployeeId));
    }

    /**
     * Request-scoped, zero-N+1 batch resolver for v2 eligible claimants across companies.
     * Preloads active owners, valid Layer 3 department chains, and eligible Saudi employees once.
     *
     * @return \Closure(int, string): Collection<int, Employee>
     */
    public static function buildEligibleClaimantsResolver(): \Closure
    {
        $ownerUsersByCompany = [];
        $candidateUserIds = [];

        $activeOwners = Owner::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->whereNotNull('company_id')
            ->whereNotNull('user_id')
            ->whereHas('user', fn (Builder $q) => $q->where('status', GeneralStatus::ACTIVE->value))
            ->get(['company_id', 'user_id']);

        foreach ($activeOwners as $owner) {
            $cid = (int) $owner->company_id;
            $uid = (int) $owner->user_id;
            if ($cid > 0 && $uid > 0) {
                $ownerUsersByCompany[$cid][$uid] = true;
                $candidateUserIds[$uid] = true;
            }
        }

        $supervision = app(Layer3CompanySupervisionService::class);
        $allDepartments = Department::query()
            ->with('companies:id')
            ->get(['id', 'parent_id', 'company_id', 'is_global', 'status', 'deleted_at']);
        $departmentsById = $allDepartments->keyBy('id');

        $validLayer3CompaniesByDept = [];
        $validLayer3DeptsByCompany = [];
        foreach ($allDepartments as $department) {
            if ($department->parent_id === null || $department->trashed() || ! Layer3CompanySupervisionService::isActiveStatus($department->status)) {
                continue;
            }

            $chain = $supervision->validateDepartmentChain(
                department: $department,
                fresh: false,
                alreadyReloaded: true,
                departmentsById: $departmentsById,
            );

            if ($chain['ok'] && $chain['company_ids'] !== []) {
                $deptId = (int) $department->id;
                $validLayer3CompaniesByDept[$deptId] = $chain['company_ids'];
                foreach ($chain['company_ids'] as $cid) {
                    $validLayer3DeptsByCompany[$cid][$deptId] = true;
                }
            }
        }

        $validDeptIds = array_keys($validLayer3CompaniesByDept);
        $ownerUserList = array_keys($candidateUserIds);

        $employeesByUserId = [];
        $employeesByDeptId = [];

        if ($validDeptIds !== [] || $ownerUserList !== []) {
            $employees = Employee::query()
                ->where('status', GeneralStatus::ACTIVE->value)
                ->nonTemporary()
                ->saudi()
                ->whereNotNull('user_id')
                ->where(function (Builder $q) use ($validDeptIds, $ownerUserList): void {
                    if ($ownerUserList !== []) {
                        $q->orWhereIn('user_id', $ownerUserList);
                    }
                    if ($validDeptIds !== []) {
                        $q->orWhereIn('department_id', $validDeptIds);
                    }
                })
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

            foreach ($employees as $employee) {
                $user = $employee->user;
                if (! $user instanceof User || ! self::isUserActive($user)) {
                    continue;
                }

                if ($user->user_type === UserType::EMPLOYEE
                    && ! Layer3CompanySupervisionService::isSaudiNationality($employee->details?->nationality)) {
                    continue;
                }

                $employeesByUserId[(int) $user->id] = $employee;
                if ($employee->department_id && isset($validLayer3CompaniesByDept[(int) $employee->department_id])) {
                    $employeesByDeptId[(int) $employee->department_id][] = $employee;
                }
            }
        }

        $memo = [];

        return static function (int $companyId, string $documentType = '') use (
            &$memo,
            $ownerUsersByCompany,
            $validLayer3DeptsByCompany,
            $employeesByUserId,
            $employeesByDeptId
        ): Collection {
            if (isset($memo[$companyId])) {
                return $memo[$companyId];
            }

            if ($companyId <= 0) {
                return $memo[$companyId] = collect();
            }

            $matchedByUserId = [];
            $matchedByEmployeeId = [];

            foreach (array_keys($ownerUsersByCompany[$companyId] ?? []) as $uid) {
                $emp = $employeesByUserId[$uid] ?? null;
                if ($emp instanceof Employee) {
                    $matchedByUserId[$uid] = true;
                    $matchedByEmployeeId[(int) $emp->id] = $emp;
                }
            }

            foreach (array_keys($validLayer3DeptsByCompany[$companyId] ?? []) as $deptId) {
                foreach ($employeesByDeptId[$deptId] ?? [] as $emp) {
                    $uid = (int) $emp->user_id;
                    if (isset($matchedByUserId[$uid])) {
                        continue;
                    }
                    $matchedByUserId[$uid] = true;
                    $matchedByEmployeeId[(int) $emp->id] = $emp;
                }
            }

            return $memo[$companyId] = collect(array_values($matchedByEmployeeId));
        };
    }

    /**
     * Explain why a viewer cannot claim an available v2 renewal request (e.g. active owner without employee record).
     */
    public static function claimIneligibilityReason(User $user, UnifiedDeficiencyTask $request): ?string
    {
        if (! $request->isDocumentRenewal()
            || ! $request->isRenewalV2()
            || $request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE
            || $request->responsible_employee_id !== null) {
            return null;
        }

        if (self::canClaim($user, $request)) {
            return null;
        }

        if (! self::isUserActive($user)) {
            return 'inactive_account';
        }

        if (! self::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true)) {
            return 'not_company_owner_or_supervisor';
        }

        $employee = $user->employee()->withTrashed()->first();
        if (! $employee instanceof Employee) {
            return 'missing_employee_profile';
        }

        if ($employee->trashed() || ! Layer3CompanySupervisionService::isActiveStatus($employee->status)) {
            return 'employee_inactive_or_trashed';
        }

        if (! self::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return 'employee_temporary_or_non_saudi';
        }

        return 'not_eligible_to_claim';
    }

    public static function canAccessPage(User $user): bool
    {
        if (! self::isUserActive($user)) {
            return false;
        }

        if ($user->isSuperAdmin()
            || $user->isOwner()
            || self::activeOwnedCompanyIdsForUser($user) !== []
            || Layer3CompanySupervisionService::hasAnySupervisedCompanies($user)
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction')) {
            return true;
        }

        $employee = $user->employee;
        if (! $employee instanceof Employee) {
            return false;
        }

        if (self::directRenewalPermissions($user) !== []
            || self::roleInheritedRenewalPermissions($user) !== []) {
            return true;
        }

        if (Department::query()
            ->whereNull('parent_id')
            ->where('status', GeneralStatus::ACTIVE->value)
            ->where('manager_id', $employee->id)
            ->exists()) {
            return true;
        }

        return UnifiedDeficiencyTask::query()
            ->documentRenewals()
            ->where('responsible_employee_id', $employee->id)
            ->where(function (Builder $ver): void {
                $ver->whereNull('metadata->workflow_version')
                    ->orWhere('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1);
            })
            ->exists();
    }

    public static function canClaim(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal()) {
            return false;
        }

        if (! self::isUserActive($user)) {
            return false;
        }

        if ($request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE || $request->responsible_employee_id !== null) {
            return false;
        }

        $documentType = (string) ($request->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($documentType)) {
            return false;
        }

        $employee = $user->employee;
        if (! $employee instanceof Employee || ! self::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return false;
        }

        if ($request->isRenewalV2()) {
            return self::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true);
        }

        if (! self::userHasExplicitRenewalPermission($user, RenewalDocumentRegistry::permissionFor($documentType))) {
            return false;
        }

        return in_array((int) $request->company_id, self::coveredCompanyIdsForManager($employee), true);
    }

    public static function canEditRenewalWork(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal()) {
            return false;
        }

        if (! self::isUserActive($user)) {
            return false;
        }

        if (! in_array($request->status, [
            UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
        ], true)) {
            return false;
        }

        $employee = $user->employee;
        if (! $employee instanceof Employee || (int) $employee->id !== (int) $request->responsible_employee_id) {
            return false;
        }

        if (! self::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return false;
        }

        $documentType = (string) ($request->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($documentType)) {
            return false;
        }

        if ($request->isRenewalV2()) {
            return self::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true);
        }

        if (! self::userHasExplicitRenewalPermission($user, RenewalDocumentRegistry::permissionFor($documentType))) {
            return false;
        }

        return in_array((int) $request->company_id, self::coveredCompanyIdsForManager($employee), true);
    }

    public static function canBeAssignedAsTarget(Employee $targetEmployee, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal()) {
            return false;
        }

        $targetUser = $targetEmployee->user;
        if (! $targetUser instanceof User || ! self::isUserActive($targetUser)) {
            return false;
        }

        if (! self::isEmployeeEligibleForRenewalTask($targetUser, $targetEmployee)) {
            return false;
        }

        if ($request->isRenewalV2()) {
            return self::isActiveOwnerOrLayer3Supervisor($targetUser, (int) $request->company_id, fresh: true);
        }

        $documentType = (string) ($request->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($documentType)) {
            return false;
        }

        return self::userHasExplicitRenewalPermission($targetUser, RenewalDocumentRegistry::permissionFor($documentType))
            && in_array((int) $request->company_id, self::coveredCompanyIdsForManager($targetEmployee), true);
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

    public static function isUserActive(User $user): bool
    {
        $status = $user->status instanceof GeneralStatus ? $user->status->value : (string) $user->status;

        return $status === GeneralStatus::ACTIVE->value;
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

    public static function canApproveManager(User $user, UnifiedDeficiencyTask $request, bool $currentRead = false): bool
    {
        if (
            ! $request->isDocumentRenewal()
            || ! $request->isRenewalV2()
            || $request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER
        ) {
            return false;
        }

        if (! self::isUserActive($user)) {
            return false;
        }

        $employee = $user->employee;
        if (! $employee instanceof Employee) {
            return false;
        }

        $route = self::resolveV2ManagerRoute($request, $currentRead);
        if (! $route['ok'] || ! $route['manager_user'] instanceof User || ! $route['manager_employee'] instanceof Employee) {
            return false;
        }

        return (int) $route['manager_user']->id === (int) $user->id
            && (int) $route['manager_employee']->id === (int) $employee->id;
    }

    /**
     * Resolve and validate the live Layer 1 administration manager route for a V2 renewal request.
     * Deliberately does NOT require any of the 9 legacy renewal permissions (Batch 2B decision 2026-12-21)
     * and does NOT allow super_admin bypass or self-approval.
     *
     * @return array{
     *     ok: bool,
     *     error: ?string,
     *     assignee_department: ?Department,
     *     root_department: ?Department,
     *     manager_employee: ?Employee,
     *     manager_user: ?User,
     *     path_ids: array<int, int>
     * }
     */
    public static function resolveV2ManagerRoute(UnifiedDeficiencyTask $request, bool $currentRead = false): array
    {
        $fail = static fn (string $error, array $pathIds = []): array => [
            'ok' => false,
            'error' => $error,
            'assignee_department' => null,
            'root_department' => null,
            'manager_employee' => null,
            'manager_user' => null,
            'path_ids' => $pathIds,
        ];

        $assigneeId = (int) ($request->responsible_employee_id ?? 0);
        if ($assigneeId <= 0) {
            return $fail('assignee_missing');
        }

        // 1. Read assignee employee (with sharedLock when $currentRead is true)
        $assigneeQuery = Employee::query();
        if ($currentRead) {
            $assigneeQuery->sharedLock();
        }
        $assignee = $assigneeQuery->find($assigneeId);

        if (! $assignee instanceof Employee || $assignee->trashed()) {
            return $fail('assignee_missing');
        }

        $departmentId = (int) ($assignee->department_id ?? 0);
        if ($departmentId <= 0) {
            return $fail('assignee_department_missing');
        }

        $recordedAssigneeDeptId = filled($request->metadata['assignee_department_id'] ?? null)
            ? (int) $request->metadata['assignee_department_id']
            : null;
        if ($recordedAssigneeDeptId !== null && $recordedAssigneeDeptId !== $departmentId) {
            return $fail('assignee_department_changed');
        }

        // 2. Walk the entire department chain (L3 -> L2 -> L1) with sharedLock on every layer
        // and on company_department pivots so no unlocked eager-load or secondary query is used.
        $pathIds = [];
        $seen = [];
        $chainDepts = [];
        $currentDeptId = $departmentId;

        while ($currentDeptId > 0) {
            if (isset($seen[$currentDeptId])) {
                return $fail('department_cycle_detected', $pathIds);
            }
            $seen[$currentDeptId] = true;
            $pathIds[] = $currentDeptId;

            if (count($pathIds) > DepartmentHierarchyService::MAX_DEPTH) {
                return $fail('department_depth_exceeded', $pathIds);
            }

            $deptQ = Department::query();
            if ($currentRead) {
                $deptQ->sharedLock();
            }
            $dept = $deptQ->find($currentDeptId, ['id', 'parent_id', 'manager_id', 'company_id', 'is_global', 'status', 'deleted_at']);
            if (! $dept instanceof Department) {
                return $fail(count($pathIds) === 1 ? 'assignee_department_missing' : 'department_parent_missing', $pathIds);
            }

            if (! self::isDepartmentActive($dept)) {
                return $fail(count($pathIds) === 1 ? 'assignee_department_missing' : 'department_chain_invalid', $pathIds);
            }

            $chainDepts[(int) $dept->id] = $dept;

            if ($dept->parent_id === null) {
                break;
            }

            $currentDeptId = (int) $dept->parent_id;
        }

        if ($chainDepts === []) {
            return $fail('assignee_department_missing');
        }

        // Lock company_department pivot rows for all departments in the chain
        $chainIdsSorted = array_keys($chainDepts);
        sort($chainIdsSorted);
        $pivotQ = DB::table('company_department')
            ->whereIn('department_id', $chainIdsSorted)
            ->orderBy('department_id')
            ->orderBy('company_id');
        if ($currentRead) {
            $pivotQ->sharedLock();
        }
        $pivotRows = $pivotQ->get(['department_id', 'company_id']);

        $companiesByDeptId = [];
        foreach ($pivotRows as $row) {
            $companyModel = new Company;
            $companyModel->id = (int) $row->company_id;
            $companiesByDeptId[(int) $row->department_id][] = $companyModel;
        }
        foreach ($chainDepts as $id => $dept) {
            $dept->setRelation('companies', collect($companiesByDeptId[$id] ?? []));
        }

        $department = $chainDepts[$departmentId];
        $rootId = end($pathIds);
        $root = $chainDepts[$rootId];

        $supervision = app(Layer3CompanySupervisionService::class);
        if ($currentRead) {
            $supervision->invalidateCache();
        }

        $chain = $supervision->validateDepartmentChain(
            department: $department,
            fresh: false,
            alreadyReloaded: true,
            departmentsById: collect($chainDepts),
        );
        if (! $chain['ok']) {
            return $fail('department_chain_invalid', $pathIds);
        }

        if (! in_array((int) $request->company_id, $chain['company_ids'], true)) {
            return $fail('department_does_not_cover_company', $pathIds);
        }

        if (! $root->is_global || $root->company_id !== null || $root->companies->isNotEmpty()) {
            return $fail('root_not_group_administration', $pathIds);
        }

        if (! $root->manager_id) {
            return $fail('root_manager_missing', $pathIds);
        }

        $recordedRootId = filled($request->metadata['manager_root_department_id'] ?? null)
            ? (int) $request->metadata['manager_root_department_id']
            : null;
        if ($recordedRootId !== null && $recordedRootId !== (int) $root->id) {
            return $fail('manager_route_changed', $pathIds);
        }

        // 3. Read manager employee, employee_details, and user under sharedLock (no unlocked eager-load)
        $managerEmpQuery = Employee::query();
        if ($currentRead) {
            $managerEmpQuery->sharedLock();
        }
        $managerEmployee = $managerEmpQuery->find((int) $root->manager_id);

        if (! $managerEmployee instanceof Employee || $managerEmployee->trashed()) {
            return $fail('root_manager_invalid', $pathIds);
        }

        $managerDetailQuery = EmployeeDetail::query()->where('employee_id', $managerEmployee->id);
        if ($currentRead) {
            $managerDetailQuery->sharedLock();
        }
        $managerDetail = $managerDetailQuery->first(['id', 'employee_id', 'nationality']);
        $managerEmployee->setRelation('details', $managerDetail);

        $managerUserQuery = User::query();
        if ($currentRead) {
            $managerUserQuery->sharedLock();
        }
        $managerUser = $managerEmployee->user_id ? $managerUserQuery->find((int) $managerEmployee->user_id) : null;

        if (! $managerUser instanceof User || ! self::isUserActive($managerUser)) {
            return $fail('root_manager_user_inactive', $pathIds);
        }

        $managerEmployee->setRelation('user', $managerUser);

        if (! self::isEmployeeEligibleForRenewalTask($managerUser, $managerEmployee)) {
            return $fail('root_manager_ineligible', $pathIds);
        }

        if (
            (int) $managerEmployee->id === (int) $assignee->id
            || (int) $managerUser->id === (int) ($assignee->user_id ?? 0)
            || (int) $managerUser->id === (int) ($request->metadata['submitted_by_user_id'] ?? 0)
        ) {
            return $fail('manager_is_assignee_self_approval', $pathIds);
        }

        return [
            'ok' => true,
            'error' => null,
            'assignee_department' => $department,
            'root_department' => $root,
            'manager_employee' => $managerEmployee,
            'manager_user' => $managerUser,
            'path_ids' => $pathIds,
        ];
    }

    /**
     * Build a single-query map of valid active Layer 3 departments under active Layer 1
     * administrations managed by $employee: [layer3_dept_id => ['root_id' => int, 'company_ids' => list<int>]].
     * Does NOT check the 9 legacy renewal permissions.
     *
     * @return array<int, array{root_id: int, company_ids: list<int>}>
     */
    public static function v2ManagedDepartmentCompanyMapForManager(Employee $employee): array
    {
        $user = $employee->user;
        if (! $user instanceof User || ! self::isUserActive($user) || ! self::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return [];
        }

        $allDepartments = Department::query()
            ->with('companies:id')
            ->get(['id', 'parent_id', 'manager_id', 'company_id', 'is_global', 'status', 'deleted_at']);

        $roots = $allDepartments->filter(
            fn (Department $d): bool => $d->parent_id === null
                && ! $d->trashed()
                && self::isDepartmentActive($d)
                && (int) ($d->manager_id ?? 0) === (int) $employee->id
                && (bool) $d->is_global
                && $d->company_id === null
                && $d->companies->isEmpty()
        );

        if ($roots->isEmpty()) {
            return [];
        }

        $departmentsById = $allDepartments->keyBy('id');
        $childrenByParent = $allDepartments->groupBy('parent_id');
        $supervision = app(Layer3CompanySupervisionService::class);
        $map = [];

        foreach ($roots as $root) {
            $rootId = (int) $root->id;
            foreach ($childrenByParent->get($rootId, collect()) as $layer2) {
                if ($layer2->trashed() || ! self::isDepartmentActive($layer2)) {
                    continue;
                }

                foreach ($childrenByParent->get((int) $layer2->id, collect()) as $layer3) {
                    if ($layer3->trashed() || ! self::isDepartmentActive($layer3)) {
                        continue;
                    }

                    $chain = $supervision->validateDepartmentChain(
                        department: $layer3,
                        fresh: false,
                        alreadyReloaded: true,
                        departmentsById: $departmentsById,
                    );

                    if ($chain['ok'] && $chain['company_ids'] !== []) {
                        $map[(int) $layer3->id] = [
                            'root_id' => $rootId,
                            'company_ids' => $chain['company_ids'],
                        ];
                    }
                }
            }
        }

        return $map;
    }

    /**
     * List outgoing treasury transactions eligible for linking as a previous payment
     * on a renewal request (same company, matching amount if provided, unlinked & unreserved).
     *
     * @return array<int, string>
     */
    public static function linkableTreasuryTransactionOptions(
        User $user,
        UnifiedDeficiencyTask $request,
        ?float $amount = null,
    ): array {
        if (! $request->isDocumentRenewal() || ! $request->isRenewalV2() || ! self::isUserActive($user)) {
            return [];
        }

        $companyId = (int) $request->company_id;
        if (! in_array($companyId, CompanyFormService::getAuthorizedCompanyIds($user), true)
            && ! self::isActiveOwnerOrLayer3Supervisor($user, $companyId, fresh: true)) {
            return [];
        }

        $query = TreasuryTransaction::query()
            ->where('company_id', $companyId)
            ->where('transaction_type', TreasuryTransactionType::OUTGOING->value)
            ->orderByDesc('id')
            ->limit(100);

        if ($amount !== null && $amount > 0) {
            $rounded = round($amount, 2);
            $query->whereBetween('amount', [$rounded - 0.009, $rounded + 0.009]);
        }

        $transactions = $query->get();
        if ($transactions->isEmpty()) {
            return [];
        }

        $linkedIds = FinancialTreasuryService::linkedTransactionIds(
            transactions: $transactions,
            companyId: $companyId,
            excludeRenewalRequestId: (int) $request->id,
        );

        $options = [];
        foreach ($transactions as $tx) {
            if (isset($linkedIds[(int) $tx->id])) {
                continue;
            }

            $date = $tx->transaction_date?->format('Y-m-d') ?? '—';
            $label = sprintf(
                '#%d — %s — %s (%s)',
                $tx->id,
                number_format((float) $tx->amount, 2),
                $date,
                mb_strimwidth((string) ($tx->description ?: $tx->recipient_or_payer ?: ''), 0, 45, '…'),
            );
            $options[(int) $tx->id] = $label;
        }

        return $options;
    }

    public static function canApproveTreasury(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal() || $request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY) {
            return false;
        }

        if (! self::isUserActive($user)) {
            return false;
        }

        // Strict no self-approval check
        $request->loadMissing('responsibleEmployee');
        if ((int) ($request->responsibleEmployee?->user_id ?? 0) === (int) $user->id) {
            return false;
        }

        if ((int) ($request->metadata['submitted_by_user_id'] ?? 0) === (int) $user->id) {
            return false;
        }

        $hasTreasuryPermission = $user->isSuperAdmin()
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction');
        if (! $hasTreasuryPermission) {
            return false;
        }

        $authorizedCompanyIds = CompanyFormService::getAuthorizedCompanyIds($user);
        if (! in_array((int) $request->company_id, $authorizedCompanyIds, true)) {
            return false;
        }

        $requestBranchId = filled($request->metadata['branch_id'] ?? null)
            ? (int) $request->metadata['branch_id']
            : null;
        $userBranchId = self::userRestrictedBranchId($user, (int) $request->company_id);

        if ($requestBranchId !== null && $userBranchId !== null && $userBranchId !== $requestBranchId) {
            return false;
        }

        return true;
    }

    /**
     * @return Collection<int, User>
     */
    public static function eligibleTreasuryReviewers(int $companyId, ?int $excludeUserId = null, ?int $branchId = null): Collection
    {
        $candidates = User::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->when($excludeUserId !== null, fn ($q) => $q->where('id', '!=', $excludeUserId))
            ->where(function ($query): void {
                $query->whereHas('roles', fn ($r) => $r->whereIn('name', ['super_admin', 'Super Admin', 'مدير النظام']))
                    ->orWhereHas('permissions', fn ($p) => $p->where('name', 'update_treasury_transaction'))
                    ->orWhereHas('roles.permissions', fn ($p) => $p->where('name', 'update_treasury_transaction'));
            })
            ->with('employee.department')
            ->get();

        return $candidates->filter(function (User $candidate) use ($companyId, $branchId): bool {
            if (! ($candidate->isSuperAdmin() || app(CompanyAuthorizationService::class)->hasExplicitPermission($candidate, 'update_treasury_transaction'))) {
                return false;
            }

            if (! in_array($companyId, CompanyFormService::getAuthorizedCompanyIds($candidate), true)) {
                return false;
            }

            if ($branchId !== null) {
                $userBranchId = self::userRestrictedBranchId($candidate, $companyId);
                if ($userBranchId !== null && $userBranchId !== $branchId) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    public static function canReassign(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal() || ! self::isUserActive($user)) {
            return false;
        }

        // Reassignment is strictly after claim and before completion/cancellation.
        if ($request->responsible_employee_id === null || in_array($request->status, [
            UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
            UnifiedDeficiencyTask::RENEWAL_STATUS_CANCELLED,
        ], true)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        if ($request->isRenewalV2()) {
            return self::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true);
        }

        return $user->isOwner()
            && in_array((int) $request->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true);
    }

    public static function canViewRequest(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal() || ! self::isUserActive($user)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return $request->isRenewalV2()
            ? self::canViewV2Request($user, $request)
            : self::canViewV1Request($user, $request);
    }

    private static function canViewV1Request(User $user, UnifiedDeficiencyTask $request): bool
    {
        if ($user->employee && (int) $user->employee->id === (int) $request->responsible_employee_id) {
            return true;
        }

        if (self::canClaim($user, $request)) {
            return true;
        }

        if (self::canApproveTreasury($user, $request)) {
            return true;
        }

        if (($user->isOwner() || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction'))
            && in_array((int) $request->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true)) {
            $requestBranchId = filled($request->metadata['branch_id'] ?? null)
                ? (int) $request->metadata['branch_id']
                : null;
            $userBranchId = self::userRestrictedBranchId($user, (int) $request->company_id);

            if ($requestBranchId !== null && $userBranchId !== null && $userBranchId !== $requestBranchId) {
                return false;
            }

            return true;
        }

        return false;
    }

    private static function canViewV2Request(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (self::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true)) {
            return true;
        }

        if (self::canApproveManager($user, $request)) {
            return true;
        }

        if ($request->status === UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED
            && (int) $request->resolved_by_user_id === (int) $user->id) {
            $route = self::resolveV2ManagerRoute($request);
            if ($route['ok'] && (int) ($route['manager_user']?->id ?? 0) === (int) $user->id) {
                return true;
            }
        }

        if (self::canApproveTreasury($user, $request)) {
            return true;
        }

        if (app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction')
            && in_array((int) $request->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true)) {
            $requestBranchId = filled($request->metadata['branch_id'] ?? null)
                ? (int) $request->metadata['branch_id']
                : null;
            $userBranchId = self::userRestrictedBranchId($user, (int) $request->company_id);

            if ($requestBranchId !== null && $userBranchId !== null && $userBranchId !== $requestBranchId) {
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * Unified SQL scope matching canViewRequest() for DocumentRenewals table & counters.
     * Isolates V1 baseline visibility rules from V2 ownership/Layer 3 supervision rules.
     */
    public static function scopeVisibleRequestsQuery(Builder $query, User $user): Builder
    {
        if (! self::isUserActive($user)) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $employee = $user->employee;
        $isEmployeeEligible = $employee instanceof Employee
            && self::isEmployeeEligibleForRenewalTask($user, $employee);

        $managedCompanyIds = self::v2ResponsibleCompanyIdsForUser($user);
        $v2ManagerDeptMap = $isEmployeeEligible ? self::v2ManagedDepartmentCompanyMapForManager($employee) : [];
        $v1CoveredCompanyIds = $isEmployeeEligible ? self::coveredCompanyIdsForManager($employee) : [];

        $allowedDocTypes = [];
        if ($v1CoveredCompanyIds !== []) {
            $explicitRenewalPerms = array_flip(array_merge(
                self::directRenewalPermissions($user),
                self::roleInheritedRenewalPermissions($user),
            ));
            foreach (RenewalDocumentRegistry::allTypes() as $type) {
                if (isset($explicitRenewalPerms[RenewalDocumentRegistry::permissionFor($type)])) {
                    $allowedDocTypes[] = $type;
                }
            }
        }

        $isOwner = $user->isOwner();
        $hasTreasury = app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction');
        $authorizedCompanyIds = ($isOwner || $hasTreasury) ? CompanyFormService::getAuthorizedCompanyIds($user) : [];
        $v1OwnerCompanyIds = $isOwner ? $authorizedCompanyIds : [];
        $v1TreasuryCompanyIds = (! $isOwner && $hasTreasury) ? $authorizedCompanyIds : [];

        $v2TreasuryCompanyIds = $hasTreasury ? $authorizedCompanyIds : [];
        $nonManagedV2TreasuryCompanyIds = array_values(array_diff($v2TreasuryCompanyIds, $managedCompanyIds));
        $userBranchId = self::userRestrictedBranchId($user);

        return $query->where(function (Builder $q) use (
            $user,
            $employee,
            $managedCompanyIds,
            $v2ManagerDeptMap,
            $v1CoveredCompanyIds,
            $allowedDocTypes,
            $v1OwnerCompanyIds,
            $v1TreasuryCompanyIds,
            $nonManagedV2TreasuryCompanyIds,
            $userBranchId
        ): void {
            $hasV1Condition = $employee !== null
                || ($v1CoveredCompanyIds !== [] && $allowedDocTypes !== [])
                || $v1OwnerCompanyIds !== []
                || $v1TreasuryCompanyIds !== [];

            $hasV2Condition = $managedCompanyIds !== []
                || $nonManagedV2TreasuryCompanyIds !== []
                || $v2ManagerDeptMap !== [];

            if (! $hasV1Condition && ! $hasV2Condition) {
                $q->whereRaw('1 = 0');

                return;
            }

            if ($hasV1Condition) {
                $q->orWhere(function (Builder $v1) use (
                    $user,
                    $employee,
                    $v1CoveredCompanyIds,
                    $allowedDocTypes,
                    $v1OwnerCompanyIds,
                    $v1TreasuryCompanyIds,
                    $userBranchId
                ): void {
                    $v1->where(function (Builder $ver): void {
                        $ver->whereNull('metadata->workflow_version')
                            ->orWhere('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1);
                    })->where(function (Builder $v1Scope) use (
                        $user,
                        $employee,
                        $v1CoveredCompanyIds,
                        $allowedDocTypes,
                        $v1OwnerCompanyIds,
                        $v1TreasuryCompanyIds,
                        $userBranchId
                    ): void {
                        if ($employee) {
                            $v1Scope->orWhere('responsible_employee_id', $employee->id);
                        }

                        if ($v1CoveredCompanyIds !== [] && $allowedDocTypes !== []) {
                            $v1Scope->orWhere(function (Builder $avail) use ($v1CoveredCompanyIds, $allowedDocTypes): void {
                                $avail->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE)
                                    ->whereNull('responsible_employee_id')
                                    ->whereIn('company_id', $v1CoveredCompanyIds)
                                    ->whereIn('metadata->document_type', $allowedDocTypes);
                            });
                        }

                        if ($v1OwnerCompanyIds !== []) {
                            $v1Scope->orWhere(function (Builder $ownerQ) use ($v1OwnerCompanyIds, $userBranchId): void {
                                $ownerQ->whereIn('company_id', $v1OwnerCompanyIds);
                                if ($userBranchId !== null) {
                                    $ownerQ->where(function (Builder $bq) use ($userBranchId): void {
                                        $bq->whereNull('metadata->branch_id')
                                            ->orWhere('metadata->branch_id', $userBranchId);
                                    });
                                }
                            });
                        }

                        if ($v1TreasuryCompanyIds !== []) {
                            $v1Scope->orWhere(function (Builder $treasQ) use ($v1TreasuryCompanyIds, $userBranchId, $user, $employee): void {
                                $treasQ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY)
                                    ->whereIn('company_id', $v1TreasuryCompanyIds)
                                    ->where(function (Builder $nq) use ($user, $employee): void {
                                        if ($employee) {
                                            $nq->whereNull('responsible_employee_id')
                                                ->orWhere('responsible_employee_id', '!=', $employee->id);
                                        }
                                        $nq->where(function (Builder $sq) use ($user): void {
                                            $sq->whereNull('metadata->submitted_by_user_id')
                                                ->orWhere('metadata->submitted_by_user_id', '!=', $user->id);
                                        });
                                    });

                                if ($userBranchId !== null) {
                                    $treasQ->where(function (Builder $bq) use ($userBranchId): void {
                                        $bq->whereNull('metadata->branch_id')
                                            ->orWhere('metadata->branch_id', $userBranchId);
                                    });
                                }
                            });
                        }
                    });
                });
            }

            if ($hasV2Condition) {
                $q->orWhere(function (Builder $v2) use (
                    $user,
                    $employee,
                    $managedCompanyIds,
                    $v2ManagerDeptMap,
                    $nonManagedV2TreasuryCompanyIds,
                    $userBranchId
                ): void {
                    $v2->where('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2)
                        ->where(function (Builder $v2Scope) use (
                            $user,
                            $employee,
                            $managedCompanyIds,
                            $v2ManagerDeptMap,
                            $nonManagedV2TreasuryCompanyIds,
                            $userBranchId
                        ): void {
                            if ($managedCompanyIds !== []) {
                                $v2Scope->orWhereIn('company_id', $managedCompanyIds);
                            }

                            if ($nonManagedV2TreasuryCompanyIds !== []) {
                                $v2Scope->orWhere(function (Builder $treasQ) use ($nonManagedV2TreasuryCompanyIds, $userBranchId): void {
                                    $treasQ->whereIn('company_id', $nonManagedV2TreasuryCompanyIds);
                                    if ($userBranchId !== null) {
                                        $treasQ->where(function (Builder $bq) use ($userBranchId): void {
                                            $bq->whereNull('metadata->branch_id')
                                                ->orWhere('metadata->branch_id', $userBranchId);
                                        });
                                    }
                                });
                            }

                            if ($v2ManagerDeptMap !== [] && $employee instanceof Employee) {
                                $v2Scope->orWhere(function (Builder $mgrQ) use ($user, $employee, $v2ManagerDeptMap): void {
                                    $mgrQ->where(function (Builder $stQ) use ($user): void {
                                        $stQ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER)
                                            ->orWhere(function (Builder $doneQ) use ($user): void {
                                                $doneQ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED)
                                                    ->where('resolved_by_user_id', $user->id);
                                            });
                                    })
                                        ->whereNotNull('responsible_employee_id')
                                        ->where('responsible_employee_id', '!=', $employee->id)
                                        ->where(function (Builder $subQ) use ($user): void {
                                            $subQ->whereNull('metadata->submitted_by_user_id')
                                                ->orWhere('metadata->submitted_by_user_id', '!=', $user->id);
                                        })
                                        ->where(function (Builder $pairQ) use ($v2ManagerDeptMap): void {
                                            foreach ($v2ManagerDeptMap as $deptId => $info) {
                                                $pairQ->orWhere(function (Builder $p) use ($deptId, $info): void {
                                                    $p->whereIn('company_id', $info['company_ids'])
                                                        ->whereHas('responsibleEmployee', fn (Builder $e) => $e->where('department_id', $deptId))
                                                        ->where(function (Builder $ad) use ($deptId): void {
                                                            $ad->whereNull('metadata->assignee_department_id')
                                                                ->orWhere('metadata->assignee_department_id', $deptId);
                                                        })
                                                        ->where(function (Builder $rd) use ($info): void {
                                                            $rd->whereNull('metadata->manager_root_department_id')
                                                                ->orWhere('metadata->manager_root_department_id', $info['root_id']);
                                                        });
                                                });
                                            }
                                        });
                                });
                            }
                        });
                });
            }
        });
    }

    /**
     * Unified SQL scope matching canClaim() for "Available to Claim" in MyTasks and DocumentRenewals.
     */
    public static function scopeAvailableForClaimQuery(Builder $query, User $user): Builder
    {
        if (! self::isUserActive($user)) {
            return $query->whereRaw('1 = 0');
        }

        $employee = $user->employee;
        if (! $employee instanceof Employee || ! self::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return $query->whereRaw('1 = 0');
        }

        $v2CompanyIds = self::v2ResponsibleCompanyIdsForUser($user);
        $v1CoveredCompanyIds = self::coveredCompanyIdsForManager($employee);
        $allowedDocTypes = [];
        if ($v1CoveredCompanyIds !== []) {
            $explicitRenewalPerms = array_flip(array_merge(
                self::directRenewalPermissions($user),
                self::roleInheritedRenewalPermissions($user),
            ));
            foreach (RenewalDocumentRegistry::allTypes() as $type) {
                if (isset($explicitRenewalPerms[RenewalDocumentRegistry::permissionFor($type)])) {
                    $allowedDocTypes[] = $type;
                }
            }
        }

        if ($v2CompanyIds === [] && ($v1CoveredCompanyIds === [] || $allowedDocTypes === [])) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE)
            ->whereNull('responsible_employee_id')
            ->where(function (Builder $q) use ($v2CompanyIds, $v1CoveredCompanyIds, $allowedDocTypes): void {
                if ($v2CompanyIds !== []) {
                    $q->orWhere(function (Builder $v2) use ($v2CompanyIds): void {
                        $v2->where('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2)
                            ->whereIn('company_id', $v2CompanyIds);
                    });
                }

                if ($v1CoveredCompanyIds !== [] && $allowedDocTypes !== []) {
                    $q->orWhere(function (Builder $v1) use ($v1CoveredCompanyIds, $allowedDocTypes): void {
                        $v1->where(function (Builder $ver): void {
                            $ver->whereNull('metadata->workflow_version')
                                ->orWhere('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1);
                        })
                            ->whereIn('company_id', $v1CoveredCompanyIds)
                            ->whereIn('metadata->document_type', $allowedDocTypes);
                    });
                }
            });
    }

    private static function isEmployeeEligibleForRenewalTask(User $user, Employee $employee): bool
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

    /**
     * Synchronize Layer 1 manager renewal permissions safely (whitelist-only, never syncPermissions()).
     * Also handles manager replacement per Section 6 & 17.5.
     *
     * @param  array<int, string>  $selectedPermissions
     * @return array{
     *     transferred: array<int, string>,
     *     granted: array<int, string>,
     *     revoked_from_old: array<int, string>,
     *     kept_for_old_other_admin: bool,
     *     old_role_inherited: array<int, string>,
     *     new_role_inherited: array<int, string>
     * }
     */
    public static function syncLayerOneManagerPermissions(
        Department $department,
        ?int $oldManagerId,
        ?int $newManagerId,
        ?array $selectedPermissions = null,
        ?int $actorUserId = null,
    ): array {
        $result = [
            'transferred' => [],
            'granted' => [],
            'revoked_from_old' => [],
            'kept_for_old_other_admin' => false,
            'old_role_inherited' => [],
            'new_role_inherited' => [],
        ];

        if ($department->parent_id !== null) {
            return $result;
        }

        $whitelist = RenewalDocumentRegistry::allPermissionKeys();
        RenewalDocumentRegistry::syncPermissionDefinitions();

        return DB::transaction(function () use ($department, $oldManagerId, $newManagerId, $selectedPermissions, $actorUserId, $whitelist, $result): array {
            $oldUser = $oldManagerId ? Employee::with('user')->find($oldManagerId)?->user : null;
            $newUser = $newManagerId ? Employee::with('user')->find($newManagerId)?->user : null;

            $managerChanged = $oldManagerId !== $newManagerId;

            if ($oldUser instanceof User) {
                $result['old_role_inherited'] = self::roleInheritedRenewalPermissions($oldUser);
            }
            if ($newUser instanceof User) {
                $result['new_role_inherited'] = self::roleInheritedRenewalPermissions($newUser);
            }

            if ($managerChanged && $oldUser instanceof User) {
                $oldDirect = self::directRenewalPermissions($oldUser);

                if ($newUser instanceof User && $oldDirect !== []) {
                    foreach ($oldDirect as $perm) {
                        if (! $newUser->hasDirectPermission($perm)) {
                            $newUser->givePermissionTo($perm);
                        }
                    }
                    $result['transferred'] = $oldDirect;
                }

                $stillManagesOtherActiveRoot = Department::query()
                    ->whereNull('parent_id')
                    ->where('status', GeneralStatus::ACTIVE->value)
                    ->where('manager_id', $oldManagerId)
                    ->where('id', '!=', $department->id)
                    ->exists();

                if ($stillManagesOtherActiveRoot) {
                    $result['kept_for_old_other_admin'] = true;
                } elseif ($oldDirect !== []) {
                    foreach ($oldDirect as $perm) {
                        $oldUser->revokePermissionTo($perm);
                    }
                    $result['revoked_from_old'] = $oldDirect;
                }
            }

            if ($newUser instanceof User && $selectedPermissions !== null) {
                $desired = array_values(array_intersect($whitelist, $selectedPermissions));
                if ($managerChanged && $result['transferred'] !== []) {
                    $desired = array_values(array_unique(array_merge($desired, $result['transferred'])));
                }
                $currentDirect = self::directRenewalPermissions($newUser);

                $toGrant = array_values(array_diff($desired, $currentDirect));
                $toRevoke = array_values(array_diff($currentDirect, $desired));

                foreach ($toGrant as $perm) {
                    $newUser->givePermissionTo($perm);
                }
                foreach ($toRevoke as $perm) {
                    $newUser->revokePermissionTo($perm);
                }

                $result['granted'] = $toGrant;
                if (! $managerChanged && $toRevoke !== []) {
                    $result['revoked_from_old'] = $toRevoke;
                }
            }

            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            $auditCompanyId = self::companyIdsCoveredByAdministration($department)[0] ?? null;
            if ($auditCompanyId !== null) {
                OperationsAuditService::record(
                    companyId: $auditCompanyId,
                    transactionId: null,
                    actionType: 'renewal_permissions_synced',
                    oldStatus: $oldManagerId ? "manager:{$oldManagerId}" : null,
                    newStatus: $newManagerId ? "manager:{$newManagerId}" : null,
                    payload: array_merge($result, [
                        'department_id' => $department->id,
                        'department_code' => $department->department_code,
                    ]),
                    userId: $actorUserId ?? auth()->id(),
                );
            }

            return $result;
        });
    }

    private static function isDepartmentActive(Department $department): bool
    {
        $status = $department->status instanceof GeneralStatus ? $department->status->value : (string) $department->status;

        return $status === GeneralStatus::ACTIVE->value && ! $department->trashed();
    }

    /**
     * @return array<int, int>
     */
    private static function assignedCompanyIdsForLayer3(Department $layer3): array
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
    private static function administrationCoversCompany(Department $root, int $companyId, Collection $childrenByParent): bool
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
