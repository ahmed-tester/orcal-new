<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Departments\DepartmentHierarchyService;
use App\Services\Layer3CompanySupervisionService;
use Illuminate\Support\Facades\DB;

class RenewalManagerResolver
{
    public static function canApproveManager(User $user, UnifiedDeficiencyTask $request, bool $currentRead = false): bool
    {
        if (
            ! $request->isDocumentRenewal()
            || ! $request->isRenewalV2()
            || $request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER
        ) {
            return false;
        }

        if (! RenewalDepartmentScopeService::isUserActive($user)) {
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
        // 1. Read assignee employee (with sharedLock when $currentRead is true)
        [$assignee, $departmentId, $assigneeError] = self::loadAndValidateAssignee($request, $currentRead);
        if ($assigneeError !== null || ! $assignee instanceof Employee) {
            return self::failResult($assigneeError ?? 'assignee_missing');
        }

        // 2. Walk the entire department chain (L3 -> L2 -> L1) with sharedLock on every layer
        // and on company_department pivots so no unlocked eager-load or secondary query is used.
        [$chainDepts, $pathIds, $chainError] = self::loadDepartmentChain($departmentId, $currentRead);
        if ($chainError !== null || $chainDepts === []) {
            return self::failResult($chainError ?? 'assignee_department_missing', $pathIds);
        }

        $department = $chainDepts[$departmentId];
        $rootId = end($pathIds);
        $root = $chainDepts[$rootId];

        $routeError = self::validateChainAndRoot($department, $root, $chainDepts, $request, $currentRead);
        if ($routeError !== null) {
            return self::failResult($routeError, $pathIds);
        }

        // 3. Read manager employee, employee_details, and user under sharedLock (no unlocked eager-load)
        [$managerEmployee, $managerUser, $managerError] = self::loadAndValidateManager($root, $assignee, $request, $currentRead);
        if ($managerError !== null) {
            return self::failResult($managerError, $pathIds);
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
        if (! $user instanceof User
            || ! RenewalDepartmentScopeService::isUserActive($user)
            || ! RenewalDepartmentScopeService::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return [];
        }

        $allDepartments = Department::query()
            ->with('companies:id')
            ->get(['id', 'parent_id', 'manager_id', 'company_id', 'is_global', 'status', 'deleted_at']);

        $roots = $allDepartments->filter(
            fn (Department $d): bool => $d->parent_id === null
                && ! $d->trashed()
                && RenewalDepartmentScopeService::isDepartmentActive($d)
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
                if ($layer2->trashed() || ! RenewalDepartmentScopeService::isDepartmentActive($layer2)) {
                    continue;
                }

                foreach ($childrenByParent->get((int) $layer2->id, collect()) as $layer3) {
                    if ($layer3->trashed() || ! RenewalDepartmentScopeService::isDepartmentActive($layer3)) {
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
     * @param  array<int, int>  $pathIds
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
    private static function failResult(string $error, array $pathIds = []): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'assignee_department' => null,
            'root_department' => null,
            'manager_employee' => null,
            'manager_user' => null,
            'path_ids' => $pathIds,
        ];
    }

    /**
     * @return array{0: ?Employee, 1: int, 2: ?string}
     */
    private static function loadAndValidateAssignee(UnifiedDeficiencyTask $request, bool $currentRead): array
    {
        $assigneeId = (int) ($request->responsible_employee_id ?? 0);
        if ($assigneeId <= 0) {
            return [null, 0, 'assignee_missing'];
        }

        $assigneeQuery = Employee::query();
        if ($currentRead) {
            $assigneeQuery->sharedLock();
        }
        $assignee = $assigneeQuery->find($assigneeId);

        if (! $assignee instanceof Employee || $assignee->trashed()) {
            return [null, 0, 'assignee_missing'];
        }

        $departmentId = (int) ($assignee->department_id ?? 0);
        if ($departmentId <= 0) {
            return [null, 0, 'assignee_department_missing'];
        }

        $recordedAssigneeDeptId = filled($request->metadata['assignee_department_id'] ?? null)
            ? (int) $request->metadata['assignee_department_id']
            : null;
        if ($recordedAssigneeDeptId !== null && $recordedAssigneeDeptId !== $departmentId) {
            return [null, 0, 'assignee_department_changed'];
        }

        return [$assignee, $departmentId, null];
    }

    /**
     * @return array{0: array<int, Department>, 1: array<int, int>, 2: ?string}
     */
    private static function loadDepartmentChain(int $departmentId, bool $currentRead): array
    {
        $pathIds = [];
        $seen = [];
        $chainDepts = [];
        $currentDeptId = $departmentId;

        while ($currentDeptId > 0) {
            if (isset($seen[$currentDeptId])) {
                return [[], $pathIds, 'department_cycle_detected'];
            }
            $seen[$currentDeptId] = true;
            $pathIds[] = $currentDeptId;

            if (count($pathIds) > DepartmentHierarchyService::MAX_DEPTH) {
                return [[], $pathIds, 'department_depth_exceeded'];
            }

            $deptQ = Department::query();
            if ($currentRead) {
                $deptQ->sharedLock();
            }
            $dept = $deptQ->find($currentDeptId, ['id', 'parent_id', 'manager_id', 'company_id', 'is_global', 'status', 'deleted_at']);
            if (! $dept instanceof Department) {
                return [[], $pathIds, count($pathIds) === 1 ? 'assignee_department_missing' : 'department_parent_missing'];
            }

            if (! RenewalDepartmentScopeService::isDepartmentActive($dept)) {
                return [[], $pathIds, count($pathIds) === 1 ? 'assignee_department_missing' : 'department_chain_invalid'];
            }

            $chainDepts[(int) $dept->id] = $dept;

            if ($dept->parent_id === null) {
                break;
            }

            $currentDeptId = (int) $dept->parent_id;
        }

        if ($chainDepts === []) {
            return [[], $pathIds, 'assignee_department_missing'];
        }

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

        return [$chainDepts, $pathIds, null];
    }

    /**
     * @param  array<int, Department>  $chainDepts
     */
    private static function validateChainAndRoot(
        Department $department,
        Department $root,
        array $chainDepts,
        UnifiedDeficiencyTask $request,
        bool $currentRead,
    ): ?string {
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
            return 'department_chain_invalid';
        }

        if (! in_array((int) $request->company_id, $chain['company_ids'], true)) {
            return 'department_does_not_cover_company';
        }

        if (! $root->is_global || $root->company_id !== null || $root->companies->isNotEmpty()) {
            return 'root_not_group_administration';
        }

        if (! $root->manager_id) {
            return 'root_manager_missing';
        }

        $recordedRootId = filled($request->metadata['manager_root_department_id'] ?? null)
            ? (int) $request->metadata['manager_root_department_id']
            : null;
        if ($recordedRootId !== null && $recordedRootId !== (int) $root->id) {
            return 'manager_route_changed';
        }

        return null;
    }

    /**
     * @return array{0: ?Employee, 1: ?User, 2: ?string}
     */
    private static function loadAndValidateManager(
        Department $root,
        Employee $assignee,
        UnifiedDeficiencyTask $request,
        bool $currentRead,
    ): array {
        $managerEmpQuery = Employee::query();
        if ($currentRead) {
            $managerEmpQuery->sharedLock();
        }
        $managerEmployee = $managerEmpQuery->find((int) $root->manager_id);

        if (! $managerEmployee instanceof Employee || $managerEmployee->trashed()) {
            return [null, null, 'root_manager_invalid'];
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

        if (! $managerUser instanceof User || ! RenewalDepartmentScopeService::isUserActive($managerUser)) {
            return [null, null, 'root_manager_user_inactive'];
        }

        $managerEmployee->setRelation('user', $managerUser);

        if (! RenewalDepartmentScopeService::isEmployeeEligibleForRenewalTask($managerUser, $managerEmployee)) {
            return [null, null, 'root_manager_ineligible'];
        }

        if (
            (int) $managerEmployee->id === (int) $assignee->id
            || (int) $managerUser->id === (int) ($assignee->user_id ?? 0)
            || (int) $managerUser->id === (int) ($request->metadata['submitted_by_user_id'] ?? 0)
        ) {
            return [null, null, 'manager_is_assignee_self_approval'];
        }

        return [$managerEmployee, $managerUser, null];
    }
}
