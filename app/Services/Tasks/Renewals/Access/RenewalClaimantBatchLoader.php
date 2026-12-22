<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\User;
use App\Services\Layer3CompanySupervisionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class RenewalClaimantBatchLoader
{
    /**
     * Request-scoped, zero-N+1 batch resolver for v2 eligible claimants across companies.
     * Preloads active owners, valid Layer 3 department chains, and eligible Saudi employees once.
     *
     * @return \Closure(int, string): Collection<int, Employee>
     */
    public static function buildResolver(): \Closure
    {
        [$ownerUsersByCompany, $candidateUserIds] = self::loadActiveOwnersIndex();
        [$validLayer3CompaniesByDept, $validLayer3DeptsByCompany] = self::loadValidLayer3DepartmentsIndex();
        [$employeesByUserId, $employeesByDeptId] = self::loadEligibleEmployeesIndex(
            array_keys($candidateUserIds),
            $validLayer3CompaniesByDept,
        );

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

            return $memo[$companyId] = self::matchCompanyClaimants(
                $companyId,
                $ownerUsersByCompany,
                $validLayer3DeptsByCompany,
                $employeesByUserId,
                $employeesByDeptId,
            );
        };
    }

    /**
     * @return array{0: array<int, array<int, true>>, 1: array<int, true>}
     */
    private static function loadActiveOwnersIndex(): array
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

        return [$ownerUsersByCompany, $candidateUserIds];
    }

    /**
     * @return array{0: array<int, list<int>>, 1: array<int, array<int, true>>}
     */
    private static function loadValidLayer3DepartmentsIndex(): array
    {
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

        return [$validLayer3CompaniesByDept, $validLayer3DeptsByCompany];
    }

    /**
     * @param  list<int>  $ownerUserList
     * @param  array<int, list<int>>  $validLayer3CompaniesByDept
     * @return array{0: array<int, Employee>, 1: array<int, list<Employee>>}
     */
    private static function loadEligibleEmployeesIndex(array $ownerUserList, array $validLayer3CompaniesByDept): array
    {
        $validDeptIds = array_keys($validLayer3CompaniesByDept);
        if ($validDeptIds === [] && $ownerUserList === []) {
            return [[], []];
        }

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

        $employeesByUserId = [];
        $employeesByDeptId = [];

        foreach ($employees as $employee) {
            if (! RenewalDepartmentScopeService::isPreloadedClaimantEligible($employee->user, $employee->details?->nationality)) {
                continue;
            }

            /** @var User $user */
            $user = $employee->user;
            $employeesByUserId[(int) $user->id] = $employee;
            if ($employee->department_id && isset($validLayer3CompaniesByDept[(int) $employee->department_id])) {
                $employeesByDeptId[(int) $employee->department_id][] = $employee;
            }
        }

        return [$employeesByUserId, $employeesByDeptId];
    }

    /**
     * @param  array<int, array<int, true>>  $ownerUsersByCompany
     * @param  array<int, array<int, true>>  $validLayer3DeptsByCompany
     * @param  array<int, Employee>  $employeesByUserId
     * @param  array<int, list<Employee>>  $employeesByDeptId
     * @return Collection<int, Employee>
     */
    private static function matchCompanyClaimants(
        int $companyId,
        array $ownerUsersByCompany,
        array $validLayer3DeptsByCompany,
        array $employeesByUserId,
        array $employeesByDeptId,
    ): Collection {
        if ($companyId <= 0) {
            return collect();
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

        return collect(array_values($matchedByEmployeeId));
    }
}
