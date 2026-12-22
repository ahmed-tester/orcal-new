<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Owner;
use App\Models\User;
use App\Services\Layer3CompanySupervisionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RenewalClaimantCurrentReadLoader
{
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
    public static function loadForCompany(int $companyId): Collection
    {
        $supervision = app(Layer3CompanySupervisionService::class);
        $supervision->invalidateCache();

        // 1. Current read on active owners for this company
        $ownerUserIds = self::lockActiveOwnerUserIds($companyId);

        // 2. Current read on company_department pivot rows and direct departments for this company
        $candidateLayer3Ids = self::lockCandidateLayer3DepartmentIds($companyId);

        // 3. Current read on ONLY the candidate Layer 3 departments and their Layer 2 & Layer 1 ancestors
        $validLayer3DeptIds = $candidateLayer3Ids !== []
            ? self::lockValidLayer3DepartmentIds($companyId, $candidateLayer3Ids, $supervision)
            : [];

        if ($ownerUserIds === [] && $validLayer3DeptIds === []) {
            return collect();
        }

        // 4. Current read on candidate employees (without unlocked eager-load)
        $employees = self::lockCandidateEmployees($ownerUserIds, $validLayer3DeptIds);
        if ($employees->isEmpty()) {
            return collect();
        }

        // 5. Current read on employee_details for matched employees
        $employeeIds = Layer3CompanySupervisionService::normalizeIds($employees->pluck('id')->all());
        $detailsByEmployeeId = self::lockEmployeeDetails($employeeIds);

        // 6. Current read on users for matched employees
        $userIds = Layer3CompanySupervisionService::normalizeIds($employees->pluck('user_id')->all());
        $activeUsersById = self::lockActiveUsers($userIds);

        return self::assembleEligibleClaimants($employees, $detailsByEmployeeId, $activeUsersById);
    }

    /**
     * @return list<int>
     */
    private static function lockActiveOwnerUserIds(int $companyId): array
    {
        $ownerUserIds = Owner::query()
            ->where('company_id', $companyId)
            ->where('status', GeneralStatus::ACTIVE->value)
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->sharedLock()
            ->pluck('user_id')
            ->all();

        return Layer3CompanySupervisionService::normalizeIds($ownerUserIds);
    }

    /**
     * @return list<int>
     */
    private static function lockCandidateLayer3DepartmentIds(int $companyId): array
    {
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

        return Layer3CompanySupervisionService::normalizeIds(
            array_merge($pivotDeptIds, $directDeptIds)
        );
    }

    /**
     * @param  list<int>  $candidateLayer3Ids
     * @return list<int>
     */
    private static function lockValidLayer3DepartmentIds(
        int $companyId,
        array $candidateLayer3Ids,
        Layer3CompanySupervisionService $supervision,
    ): array {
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

        $validLayer3DeptIds = [];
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

        return $validLayer3DeptIds;
    }

    /**
     * @param  list<int>  $ownerUserIds
     * @param  list<int>  $validLayer3DeptIds
     * @return Collection<int, Employee>
     */
    private static function lockCandidateEmployees(array $ownerUserIds, array $validLayer3DeptIds): Collection
    {
        return Employee::query()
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
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, EmployeeDetail>
     */
    private static function lockEmployeeDetails(array $employeeIds): Collection
    {
        return EmployeeDetail::query()
            ->whereIn('employee_id', $employeeIds)
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'employee_id', 'nationality'])
            ->keyBy('employee_id');
    }

    /**
     * @param  list<int>  $userIds
     * @return Collection<int, User>
     */
    private static function lockActiveUsers(array $userIds): Collection
    {
        return User::query()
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
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<int, EmployeeDetail>  $detailsByEmployeeId
     * @param  Collection<int, User>  $activeUsersById
     * @return Collection<int, Employee>
     */
    private static function assembleEligibleClaimants(
        Collection $employees,
        Collection $detailsByEmployeeId,
        Collection $activeUsersById,
    ): Collection {
        $matchedByUserId = [];
        $matchedByEmployeeId = [];

        foreach ($employees as $employee) {
            $uid = (int) $employee->user_id;
            if (isset($matchedByUserId[$uid])) {
                continue;
            }

            $user = $activeUsersById->get($uid);
            $detail = $detailsByEmployeeId->get((int) $employee->id);
            $employee->setRelation('details', $detail);

            if (! RenewalDepartmentScopeService::isPreloadedClaimantEligible($user, $detail?->nationality)) {
                continue;
            }

            $employee->setRelation('user', $user);
            $matchedByUserId[$uid] = true;
            $matchedByEmployeeId[(int) $employee->id] = $employee;
        }

        return collect(array_values($matchedByEmployeeId));
    }
}
