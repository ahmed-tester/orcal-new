<?php

namespace App\Services;

use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Departments\DepartmentHierarchyService;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only audit/inventory preview for Layer 3 company supervision.
 * Performs ZERO database writes.
 */
class Layer3SupervisionAuditService
{
    /**
     * Build a pre-activation inventory preview of Layer 3 departments, members,
     * eligibility, covered companies, Layer 1 managers, and open renewal requests.
     *
     * @return array{
     *     layer3_departments: list<array<string, mixed>>,
     *     totals: array<string, int>
     * }
     */
    public static function buildAuditPreview(?Layer3CompanySupervisionService $supervision = null): array
    {
        $service = $supervision ?? app(Layer3CompanySupervisionService::class);
        $hasPivot = Schema::hasTable('company_department');
        $hasDetails = Schema::hasTable('employee_details');

        $departmentsQuery = Department::query()
            ->whereNotNull('parent_id')
            ->whereHas('parent', fn ($q) => $q->whereNotNull('parent_id'))
            ->orderBy('id');

        if ($hasPivot) {
            $departmentsQuery->with('companies:id,trade_name');
        }

        $departments = $departmentsQuery->get();
        $employeesQuery = Employee::query()
            ->whereIn('department_id', $departments->pluck('id')->all());

        if ($hasDetails) {
            $employeesQuery->with(['user', 'details']);
        } else {
            $employeesQuery->with('user');
        }

        $employees = $employeesQuery->get()->groupBy('department_id');

        $saudiIds = $hasDetails
            ? Employee::query()
                ->nonTemporary()
                ->saudi()
                ->with(['user:id,user_type', 'details:id,employee_id,nationality'])
                ->whereIn('department_id', $departments->pluck('id')->all())
                ->get()
                ->filter(function (Employee $emp): bool {
                    if ($emp->user?->user_type === UserType::EMPLOYEE) {
                        return Layer3CompanySupervisionService::isSaudiNationality($emp->details?->nationality);
                    }

                    return true;
                })
                ->pluck('id')
                ->flip()
                ->all()
            : Employee::query()
                ->nonTemporary()
                ->whereHas('user', fn ($u) => $u->whereIn('user_type', [
                    UserType::SAUDI_EMPLOYEE,
                    UserType::OWNER,
                ]))
                ->whereIn('department_id', $departments->pluck('id')->all())
                ->pluck('id')
                ->flip()
                ->all();

        $departmentRows = [];
        $coveredCompanyIds = [];
        $eligibleUserIds = [];
        $ineligibleCount = 0;
        $validDepartmentsCount = 0;
        $invalidDepartmentsCount = 0;
        $missingManagerDepartmentsCount = 0;

        foreach ($departments as $department) {
            $chain = $service->validateDepartmentChain($department);
            $managerResolution = DepartmentManagerResolverService::resolveForDepartment($department);

            if ($chain['ok']) {
                $validDepartmentsCount++;
                foreach ($chain['company_ids'] as $cid) {
                    $coveredCompanyIds[$cid] = $cid;
                }
            } else {
                $invalidDepartmentsCount++;
            }

            if (! $managerResolution['ok']) {
                $missingManagerDepartmentsCount++;
            }

            $eligibleMembers = [];
            $ineligibleMembers = [];

            foreach ($employees->get($department->id, collect()) as $employee) {
                $user = $employee->user;
                $reasons = [];

                if (! $user instanceof User) {
                    $reasons[] = 'missing_user';
                } else {
                    if (! Layer3CompanySupervisionService::isActiveStatus($user->status)) {
                        $reasons[] = 'user_inactive';
                    }
                    if (! Layer3CompanySupervisionService::isActiveStatus($employee->status) || $employee->trashed()) {
                        $reasons[] = 'employee_inactive';
                    }
                    if (! isset($saudiIds[(int) $employee->id])) {
                        $reasons[] = 'non_saudi_or_temporary';
                    }
                }

                $entry = [
                    'employee_id' => (int) $employee->id,
                    'user_id' => $user?->id ? (int) $user->id : null,
                    'name' => $user?->name ?? ('#'.$employee->id),
                ];

                if ($reasons === [] && $chain['ok']) {
                    $eligibleMembers[] = $entry;
                    if ($user?->id) {
                        $eligibleUserIds[(int) $user->id] = (int) $user->id;
                    }
                } else {
                    if (! $chain['ok']) {
                        $reasons[] = $chain['error'];
                    }
                    $entry['reasons'] = array_values(array_unique(array_filter($reasons)));
                    $ineligibleMembers[] = $entry;
                    $ineligibleCount++;
                }
            }

            $departmentRows[] = [
                'department_id' => (int) $department->id,
                'department_code' => $department->department_code,
                'name' => $department->name,
                'level' => DepartmentHierarchyService::levelOf($department),
                'chain_valid' => $chain['ok'],
                'chain_error' => $chain['error'],
                'company_ids' => $chain['company_ids'],
                'layer1_manager_ok' => $managerResolution['ok'],
                'layer1_manager_error' => $managerResolution['error'],
                'layer1_manager_user_id' => $managerResolution['manager_user']?->id,
                'eligible_supervisors' => $eligibleMembers,
                'ineligible_members' => $ineligibleMembers,
            ];
        }

        $openRenewalsCount = 0;
        $overlappingRenewalsCount = 0;
        if (Schema::hasTable('unified_deficiency_tasks')) {
            $openStatuses = [
                UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
                UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
                UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
                UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
            ];

            $openRenewals = UnifiedDeficiencyTask::query()
                ->documentRenewals()
                ->whereIn('status', $openStatuses)
                ->get(['id', 'company_id']);

            $openRenewalsCount = $openRenewals->count();
            $overlappingRenewalsCount = $openRenewals
                ->filter(fn (UnifiedDeficiencyTask $t): bool => isset($coveredCompanyIds[(int) $t->company_id]))
                ->count();
        }

        $ownersInventory = self::buildOwnersInventory($hasDetails);

        return [
            'layer3_departments' => $departmentRows,
            'owners_inventory' => $ownersInventory,
            'totals' => [
                'departments_count' => count($departmentRows),
                'valid_departments_count' => $validDepartmentsCount,
                'invalid_departments_count' => $invalidDepartmentsCount,
                'eligible_supervisors_count' => count($eligibleUserIds),
                'ineligible_members_count' => $ineligibleCount,
                'covered_companies_count' => count($coveredCompanyIds),
                'missing_layer1_manager_departments_count' => $missingManagerDepartmentsCount,
                'open_renewal_requests_count' => $openRenewalsCount,
                'overlapping_open_renewal_requests_count' => $overlappingRenewalsCount,
                'active_owners_count' => $ownersInventory['active_owners_count'],
                'inactive_owners_count' => $ownersInventory['inactive_owners_count'],
                'null_status_owners_count' => $ownersInventory['null_status_owners_count'],
                'active_owners_without_eligible_employee_count' => $ownersInventory['active_owners_without_eligible_employee_count'],
            ],
        ];
    }

    /**
     * Read-only inventory of owner records: active vs inactive vs NULL status,
     * and active owners lacking an eligible non-temporary Saudi employee profile.
     *
     * @return array{
     *     active_owners_count: int,
     *     inactive_owners_count: int,
     *     null_status_owners_count: int,
     *     null_status_owner_records: list<array<string, mixed>>,
     *     active_owners_without_eligible_employee_count: int,
     *     active_owners_without_eligible_employee: list<array<string, mixed>>
     * }
     */
    protected static function buildOwnersInventory(bool $hasDetails): array
    {
        if (! Schema::hasTable('owners')) {
            return [
                'active_owners_count' => 0,
                'inactive_owners_count' => 0,
                'null_status_owners_count' => 0,
                'null_status_owner_records' => [],
                'active_owners_without_eligible_employee_count' => 0,
                'active_owners_without_eligible_employee' => [],
            ];
        }

        $relations = ['user', 'company:id,trade_name'];
        if (Schema::hasTable('employees')) {
            $relations[] = $hasDetails ? 'user.employee.details' : 'user.employee';
        }

        $owners = Owner::query()->with($relations)->orderBy('id')->get();
        $activeCount = 0;
        $inactiveCount = 0;
        $nullRecords = [];
        $activeOwnersWithoutEligibleEmployee = [];
        $seenIneligibleUserCompany = [];

        foreach ($owners as $owner) {
            $rawStatus = $owner->getRawOriginal('status');

            if ($rawStatus === null || $rawStatus === '') {
                $nullRecords[] = [
                    'owner_id' => (int) $owner->id,
                    'user_id' => $owner->user_id ? (int) $owner->user_id : null,
                    'user_name' => $owner->user?->name,
                    'company_id' => $owner->company_id ? (int) $owner->company_id : null,
                    'company_name' => $owner->company?->trade_name,
                ];

                continue;
            }

            if ((string) $rawStatus !== GeneralStatus::ACTIVE->value) {
                $inactiveCount++;

                continue;
            }

            $activeCount++;

            $user = $owner->user;
            if (! $user instanceof User || ! Layer3CompanySupervisionService::isActiveStatus($user->status)) {
                continue;
            }

            $employee = $user->employee;
            $reason = null;
            if (! $employee instanceof Employee) {
                $reason = 'missing_employee_profile';
            } elseif ($employee->trashed() || ! Layer3CompanySupervisionService::isActiveStatus($employee->status)) {
                $reason = 'employee_inactive_or_trashed';
            } elseif (! EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee)) {
                $reason = 'employee_temporary_or_non_saudi';
            }

            if ($reason !== null) {
                $dedupKey = ((int) $user->id).':'.((int) ($owner->company_id ?? 0));
                if (! isset($seenIneligibleUserCompany[$dedupKey])) {
                    $seenIneligibleUserCompany[$dedupKey] = true;
                    $activeOwnersWithoutEligibleEmployee[] = [
                        'owner_id' => (int) $owner->id,
                        'user_id' => (int) $user->id,
                        'user_name' => $user->name,
                        'company_id' => $owner->company_id ? (int) $owner->company_id : null,
                        'company_name' => $owner->company?->trade_name,
                        'reason' => $reason,
                    ];
                }
            }
        }

        return [
            'active_owners_count' => $activeCount,
            'inactive_owners_count' => $inactiveCount,
            'null_status_owners_count' => count($nullRecords),
            'null_status_owner_records' => $nullRecords,
            'active_owners_without_eligible_employee_count' => count($activeOwnersWithoutEligibleEmployee),
            'active_owners_without_eligible_employee' => $activeOwnersWithoutEligibleEmployee,
        ];
    }
}
