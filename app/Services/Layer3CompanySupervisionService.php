<?php

namespace App\Services;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\User;
use App\Services\Authorization\AuthorizationRequestCache;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Layer3CompanySupervisionService
{
    public function __construct(
        protected AuthorizationRequestCache $cache,
    ) {}

    public function invalidateCache(?int $userId = null): void
    {
        $this->cache->invalidate($userId);
    }

    public function cacheResolvedUser(int $userId, ?User $user): void
    {
        $this->cache->cacheResolvedUser($userId, $user);
    }

    public static function clearCache(?int $userId = null): void
    {
        app(self::class)->invalidateCache($userId);
    }

    protected function hasTable(string $table): bool
    {
        return $this->cache->hasTable($table);
    }

    public static function isActiveStatus(mixed $status): bool
    {
        return AuthorizationRequestCache::isActiveStatus($status);
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    public static function normalizeIds(array $ids): array
    {
        $normalized = [];
        foreach ($ids as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $normalized[(int) $id] = (int) $id;
            }
        }

        ksort($normalized);

        return array_values($normalized);
    }

    public function checkEligibility(User $user, bool $fresh = false, ?Employee $preloadedEmployee = null): bool
    {
        $resolvedUser = $this->resolveUser($user, $fresh);
        if (! $resolvedUser || ! static::isActiveStatus($resolvedUser->status)) {
            if ($fresh && $user->getKey()) {
                $this->invalidateCache((int) $user->getKey());
            }

            return false;
        }

        if (! $this->hasTable('employees') || ! $this->hasTable('departments')) {
            return false;
        }

        $employee = $preloadedEmployee ?? $this->findEmployeeForUser($resolvedUser, $fresh);

        return $this->isEmployeeEligible($resolvedUser, $employee);
    }

    /**
     * @param  array<int, true>|null  $precomputedSaudiEmployeeIds
     */
    protected function isEmployeeEligible(
        User $resolvedUser,
        ?Employee $employee,
        ?array $precomputedSaudiEmployeeIds = null,
    ): bool {
        if (! $employee instanceof Employee || $employee->trashed() || ! $employee->department_id) {
            return false;
        }

        if (! static::isActiveStatus($employee->status)) {
            return false;
        }

        if ($employee->is_temporary || $employee->employment_type === EmploymentType::TEMPORARY) {
            return false;
        }

        if ($this->hasTable('employee_details')) {
            if (! $employee->relationLoaded('user')) {
                $employee->setRelation('user', $resolvedUser);
            }

            $passesSaudiTaskCheck = $precomputedSaudiEmployeeIds !== null
                ? isset($precomputedSaudiEmployeeIds[(int) $employee->getKey()])
                : EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee);

            if (! $passesSaudiTaskCheck) {
                return false;
            }

            if ($resolvedUser->user_type === UserType::EMPLOYEE) {
                $nationality = $employee->relationLoaded('details')
                    ? $employee->details?->nationality
                    : EmployeeDetail::query()
                        ->where('employee_id', $employee->getKey())
                        ->value('nationality');

                return static::isSaudiNationality($nationality);
            }

            return true;
        }

        // Fail closed when nationality details table is absent: never treat generic EMPLOYEE as Saudi.
        return in_array($resolvedUser->user_type, [
            UserType::SAUDI_EMPLOYEE,
            UserType::OWNER,
        ], true);
    }

    protected function findEmployeeForUser(User $user, bool $fresh = false): ?Employee
    {
        if (! $fresh && $user->relationLoaded('employee')) {
            $loaded = $user->getRelation('employee');

            return $loaded instanceof Employee ? $loaded : null;
        }

        $query = Employee::query()->where('user_id', $user->getKey());
        if ($this->hasTable('employee_details')) {
            $query->with('details:id,employee_id,nationality');
        }

        return $query->first();
    }

    public static function isSaudiNationality(mixed $nationality): bool
    {
        if (! is_string($nationality) || trim($nationality) === '') {
            return false;
        }

        $lower = mb_strtolower($nationality, 'UTF-8');

        return str_contains($lower, 'سعود') || str_contains($lower, 'saudi');
    }

    public static function isEligibleSupervisor(User $user, bool $fresh = false): bool
    {
        return app(self::class)->checkEligibility($user, $fresh);
    }

    /**
     * Resolve company IDs supervised by an eligible Saudi non-temporary employee
     * assigned directly to an active, structurally valid Layer 3 subdepartment.
     *
     * @return list<int>
     */
    public function supervisedCompanyIdsFor(User $user, bool $fresh = false, ?Employee $preloadedEmployee = null): array
    {
        $userId = (int) $user->getKey();
        if (! $fresh && $userId > 0 && array_key_exists($userId, $this->cache->supervisedCompanies)) {
            return $this->cache->supervisedCompanies[$userId];
        }

        $companyIds = $this->computeSupervisedCompanyIds($user, $fresh, $preloadedEmployee);

        if ($userId > 0) {
            $this->cache->supervisedCompanies[$userId] = $companyIds;
        }

        return $companyIds;
    }

    /**
     * @return list<int>
     */
    public static function getSupervisedCompanyIds(User $user, bool $fresh = false): array
    {
        return app(self::class)->supervisedCompanyIdsFor($user, $fresh);
    }

    public function userSupervisesCompany(User $user, ?int $companyId, bool $fresh = false): bool
    {
        if ($companyId === null || $companyId <= 0) {
            return false;
        }

        return in_array($companyId, $this->supervisedCompanyIdsFor($user, $fresh), true);
    }

    public static function supervisesCompany(User $user, ?int $companyId, bool $fresh = false): bool
    {
        return app(self::class)->userSupervisesCompany($user, $companyId, $fresh);
    }

    /**
     * Legacy compatibility wrapper delegating to CompanyAuthorizationService.
     *
     * @return list<int>
     */
    public static function getOwnerPrivilegedCompanyIds(User $user, bool $fresh = false): array
    {
        return app(CompanyAuthorizationService::class)->managedCompanyIds($user, $fresh);
    }

    /**
     * Legacy compatibility wrapper delegating to CompanyAuthorizationService.
     */
    public static function hasOwnerPrivilegeForCompany(User $user, ?int $companyId, bool $fresh = false): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if ($companyId === null || $companyId <= 0) {
            return false;
        }

        return app(CompanyAuthorizationService::class)->managesCompany($user, $companyId, $fresh);
    }

    public static function hasAnySupervisedCompanies(User $user, bool $fresh = false): bool
    {
        return app(self::class)->supervisedCompanyIdsFor($user, $fresh) !== [];
    }

    public static function canAccessAllBranchesForCompany(User $user, ?int $companyId, bool $fresh = false): bool
    {
        return app(CompanyAuthorizationService::class)->canAccessAllBranchesForCompany($user, $companyId, $fresh);
    }

    /**
     * Check whether the user holds a Spatie permission directly or through a role,
     * bypassing Gate::before so neither Owner nor Layer 3 delegation escalates it.
     */
    public static function hasExplicitPermission(User $user, string $permission, bool $fresh = false): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, $permission, $fresh);
    }

    /**
     * Validate that the given department is an active, structurally valid Layer 3
     * subdepartment with an active Layer 2 parent and active Layer 1 group root,
     * and return its assigned company IDs.
     *
     * @param  Collection<int, Department>|null  $departmentsById  Optional preloaded map for O(1) batch checks
     * @return array{ok: bool, error: ?string, company_ids: list<int>, path_ids: list<int>}
     */
    public function validateDepartmentChain(
        Department $department,
        bool $fresh = false,
        bool $alreadyReloaded = false,
        ?Collection $departmentsById = null,
    ): array {
        $target = $department;
        if ($fresh && ! $alreadyReloaded && $departmentsById === null) {
            $query = Department::query();
            if ($this->hasTable('company_department')) {
                $query->with('companies:id');
            }
            $reloaded = $query->find($department->getKey());
            if (! $reloaded instanceof Department) {
                return ['ok' => false, 'error' => 'layer3_missing', 'company_ids' => [], 'path_ids' => [(int) $department->id]];
            }
            $target = $reloaded;
        }

        if ($target->trashed() || ! static::isActiveStatus($target->status)) {
            return ['ok' => false, 'error' => 'layer3_inactive_or_trashed', 'company_ids' => [], 'path_ids' => [(int) $target->id]];
        }

        if ($target->parent_id === null) {
            return ['ok' => false, 'error' => 'not_layer3_department', 'company_ids' => [], 'path_ids' => [(int) $target->id]];
        }

        $seen = [(int) $target->id => true];
        $pathIds = [(int) $target->id];

        $layer2 = $departmentsById !== null
            ? $departmentsById->get($target->parent_id)
            : Department::query()->with('companies:id')->find($target->parent_id);
        if (! $layer2 || $layer2->trashed() || ! static::isActiveStatus($layer2->status)) {
            return ['ok' => false, 'error' => 'layer2_missing_or_inactive', 'company_ids' => [], 'path_ids' => $pathIds];
        }

        $layer2Id = (int) $layer2->id;
        if (isset($seen[$layer2Id])) {
            return ['ok' => false, 'error' => 'department_cycle_detected', 'company_ids' => [], 'path_ids' => $pathIds];
        }
        $seen[$layer2Id] = true;
        $pathIds[] = $layer2Id;

        if ($layer2->parent_id === null || ! $layer2->is_global || $layer2->company_id !== null || $layer2->companies->isNotEmpty()) {
            return ['ok' => false, 'error' => 'layer2_invalid_structure', 'company_ids' => [], 'path_ids' => $pathIds];
        }

        $layer1 = $departmentsById !== null
            ? $departmentsById->get($layer2->parent_id)
            : Department::query()->with('companies:id')->find($layer2->parent_id);
        if (! $layer1 || $layer1->trashed() || ! static::isActiveStatus($layer1->status)) {
            return ['ok' => false, 'error' => 'layer1_missing_or_inactive', 'company_ids' => [], 'path_ids' => $pathIds];
        }

        $layer1Id = (int) $layer1->id;
        if (isset($seen[$layer1Id])) {
            return ['ok' => false, 'error' => 'department_cycle_detected', 'company_ids' => [], 'path_ids' => $pathIds];
        }
        $pathIds[] = $layer1Id;

        if ($layer1->parent_id !== null || ! $layer1->is_global || $layer1->company_id !== null || $layer1->companies->isNotEmpty()) {
            return ['ok' => false, 'error' => 'layer1_invalid_structure', 'company_ids' => [], 'path_ids' => $pathIds];
        }

        $companyIds = $this->extractDepartmentCompanyIds($target, $fresh && ! $alreadyReloaded && $departmentsById === null);
        if ($companyIds === []) {
            return ['ok' => false, 'error' => 'layer3_no_companies', 'company_ids' => [], 'path_ids' => $pathIds];
        }

        return [
            'ok' => true,
            'error' => null,
            'company_ids' => $companyIds,
            'path_ids' => $pathIds,
        ];
    }

    /**
     * Batch-resolve structurally valid Layer 3 department IDs covering the given company,
     * loading only the candidate Layer 3 departments and their Layer 2/Layer 1 ancestors.
     *
     * @return array<int, true>
     */
    public function validLayer3DepartmentIdsForCompany(int $companyId): array
    {
        if ($companyId <= 0 || ! $this->hasTable('departments')) {
            return [];
        }

        $hasPivot = $this->hasTable('company_department');
        $layer3Depts = Department::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->whereNotNull('parent_id')
            ->where(function (Builder $query) use ($companyId, $hasPivot): void {
                if ($hasPivot) {
                    $query->whereHas('companies', fn (Builder $q) => $q->where('companies.id', $companyId))
                        ->orWhere(fn (Builder $q) => $q->where('company_id', $companyId)->where('is_global', false));
                } else {
                    $query->where('company_id', $companyId)->where('is_global', false);
                }
            })
            ->get(['id', 'parent_id', 'company_id', 'is_global', 'status', 'deleted_at']);

        if ($layer3Depts->isEmpty()) {
            return [];
        }

        $departmentsById = $layer3Depts->keyBy('id');

        $layer2Ids = $layer3Depts->pluck('parent_id')->filter()->map(fn ($id): int => (int) $id)->unique()->diff($departmentsById->keys())->values()->all();
        if ($layer2Ids !== []) {
            $layer2Depts = Department::query()
                ->whereIn('id', $layer2Ids)
                ->get(['id', 'parent_id', 'company_id', 'is_global', 'status', 'deleted_at']);
            foreach ($layer2Depts as $dept) {
                $departmentsById->put($dept->id, $dept);
            }
        }

        $layer1Ids = $departmentsById
            ->whereIn('id', $layer3Depts->pluck('parent_id')->filter()->all())
            ->pluck('parent_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->diff($departmentsById->keys())
            ->values()
            ->all();

        if ($layer1Ids !== []) {
            $layer1Depts = Department::query()
                ->whereIn('id', $layer1Ids)
                ->get(['id', 'parent_id', 'company_id', 'is_global', 'status', 'deleted_at']);
            foreach ($layer1Depts as $dept) {
                $departmentsById->put($dept->id, $dept);
            }
        }

        // Hydrate the `companies` relation for all loaded departments in a single pivot query
        $pivotByDept = [];
        if ($hasPivot) {
            $pivotRows = DB::table('company_department')
                ->whereIn('department_id', $departmentsById->keys()->all())
                ->get(['department_id', 'company_id']);
            foreach ($pivotRows as $row) {
                $pivotByDept[(int) $row->department_id][] = (object) ['id' => (int) $row->company_id];
            }
        }
        foreach ($departmentsById as $dept) {
            $dept->setRelation('companies', collect($pivotByDept[(int) $dept->id] ?? []));
        }

        $validDeptIds = [];
        foreach ($layer3Depts as $dept) {
            $chain = $this->validateDepartmentChain($dept, fresh: false, alreadyReloaded: true, departmentsById: $departmentsById);
            if ($chain['ok'] && in_array($companyId, $chain['company_ids'], true)) {
                $validDeptIds[(int) $dept->id] = true;
            }
        }

        return $validDeptIds;
    }

    /**
     * Single-source-of-truth batch resolver for active user IDs who are eligible
     * Layer 3 supervisors of the target company. Uses the exact same eligibility
     * and department-chain rules as live single-user checks in O(1) queries.
     *
     * @param  Collection<int, User>|null  $candidates
     * @return array<int, true>
     */
    public function resolveSupervisorUserIdsForCompany(int $companyId, ?Collection $candidates = null): array
    {
        if ($companyId <= 0 || ! $this->hasTable('employees') || ! $this->hasTable('departments')) {
            return [];
        }

        $validDeptIds = $this->validLayer3DepartmentIdsForCompany($companyId);
        if ($validDeptIds === []) {
            return [];
        }

        $hasDetails = $this->hasTable('employee_details');
        $precomputedSaudiIds = null;

        if ($candidates === null) {
            $empQuery = Employee::query()
                ->whereIn('department_id', array_keys($validDeptIds))
                ->where('status', GeneralStatus::ACTIVE->value)
                ->whereNotNull('user_id')
                ->with(['user:id,status,user_type']);

            if ($hasDetails) {
                $empQuery->nonTemporary()
                    ->saudi()
                    ->whereDoesntHave('user', fn (Builder $q) => $q->where('user_type', UserType::FOREIGN_EMPLOYEE->value));
            }

            $candidateEmployees = $empQuery->get();
            if ($hasDetails && $candidateEmployees->contains(fn (Employee $emp): bool => $emp->user?->user_type === UserType::EMPLOYEE)) {
                $candidateEmployees->load('details:id,employee_id,nationality');
            }
            $candidatePairs = [];
            $saudiIds = [];
            foreach ($candidateEmployees as $employee) {
                if ($employee->user instanceof User && static::isActiveStatus($employee->user->status)) {
                    $candidatePairs[] = [$employee->user, $employee];
                    if ($hasDetails) {
                        $saudiIds[(int) $employee->getKey()] = true;
                    }
                }
            }
            if ($hasDetails) {
                $precomputedSaudiIds = $saudiIds;
            }
        } else {
            $candidatePairs = [];
            foreach ($candidates as $user) {
                if (! static::isActiveStatus($user->status)) {
                    continue;
                }
                $employee = $user->employee;
                if ($employee instanceof Employee && isset($validDeptIds[(int) ($employee->department_id ?? 0)])) {
                    $candidatePairs[] = [$user, $employee];
                }
            }

            if ($candidatePairs !== [] && $hasDetails) {
                $employeeIds = array_map(fn (array $pair): int => (int) $pair[1]->getKey(), $candidatePairs);
                $precomputedSaudiIds = EmployeePerformanceAccessService::filterEligibleSaudiTaskEmployeeIds($employeeIds);
            }
        }

        if ($candidatePairs === []) {
            return [];
        }

        $supervisorUserIds = [];
        foreach ($candidatePairs as [$user, $employee]) {
            if ($this->isEmployeeEligible($user, $employee, $precomputedSaudiIds)) {
                $supervisorUserIds[(int) $user->getKey()] = true;
            }
        }

        return $supervisorUserIds;
    }

    /**
     * @return array{ok: bool, error: ?string, company_ids: list<int>, path_ids: list<int>}
     */
    public static function validateLayer3DepartmentChain(Department $department, bool $fresh = false): array
    {
        return app(self::class)->validateDepartmentChain($department, $fresh);
    }

    /**
     * Read-only pre-activation inventory preview of Layer 3 departments, members,
     * eligibility, covered companies, Layer 1 managers, and open renewal requests.
     * Performs ZERO writes.
     *
     * @return array{
     *     layer3_departments: list<array<string, mixed>>,
     *     totals: array<string, int>
     * }
     */
    public static function buildAuditPreview(): array
    {
        return Layer3SupervisionAuditService::buildAuditPreview(app(self::class));
    }

    /**
     * @return list<int>
     */
    protected function computeSupervisedCompanyIds(User $user, bool $fresh = false, ?Employee $preloadedEmployee = null): array
    {
        $resolvedUser = $this->resolveUser($user, $fresh);
        if (! $resolvedUser || ! static::isActiveStatus($resolvedUser->status)) {
            if ($fresh && $user->getKey()) {
                $this->invalidateCache((int) $user->getKey());
            }

            return [];
        }

        if (! $this->hasTable('employees') || ! $this->hasTable('departments')) {
            return [];
        }

        $employee = $preloadedEmployee ?? $this->findEmployeeForUser($resolvedUser, $fresh);
        if (! $this->isEmployeeEligible($resolvedUser, $employee) || ! $employee?->department_id) {
            return [];
        }

        $departmentQuery = Department::query();
        if ($this->hasTable('company_department')) {
            $departmentQuery->with('companies:id');
        }
        $department = $departmentQuery->find($employee->department_id);

        if (! $department instanceof Department) {
            return [];
        }

        $chain = $this->validateDepartmentChain($department, $fresh, alreadyReloaded: true);

        return $chain['ok'] ? $chain['company_ids'] : [];
    }

    /**
     * @return list<int>
     */
    protected function extractDepartmentCompanyIds(Department $department, bool $fresh = false): array
    {
        $ids = $this->hasTable('company_department')
            ? ((! $fresh && $department->relationLoaded('companies'))
                ? $department->companies->pluck('id')->all()
                : $department->companies()->pluck('companies.id')->all())
            : [];

        if ($ids === [] && ! $department->is_global && $department->company_id) {
            $ids = [$department->company_id];
        }

        return static::normalizeIds($ids);
    }

    protected function resolveUser(User $user, bool $fresh): ?User
    {
        return $this->cache->resolveUser($user, $fresh);
    }
}
