<?php

namespace App\Services\Performance;

use App\Filament\Pages\CompanyDepartmentPerformance;
use App\Filament\Pages\SupervisorPerformance;
use App\Filament\Resources\Attendance\Pages\AttendanceSummary;
use App\Filament\Resources\Leaves\Pages\LeavesSummary;
use App\Filament\Resources\ServiceTransactions\ServiceTransactionResource;
use App\Filament\Resources\Violations\Pages\ViolationsSummary;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\Payroll\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Models\TaskAssignment;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Models\Violation;
use App\Services\Attendance\AttendanceSummaryService;
use App\Services\Leaves\LeaveSummaryService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Read-only diagnostic service that evaluates what a given user will see
 * on the CompanyDepartmentPerformance page without mutating the auth session.
 */
class PerformancePagePreviewService
{
    /**
     * Inspect access, scopes, tabs, and optionally data for the target user.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function inspectForUser(
        User $targetUser,
        array $filters = [],
        ?int $departmentId = null,
        bool $includeData = true,
        ?array $report = null,
    ): array {
        $targetUser->loadMissing([
            'roles.permissions',
            'permissions',
            'employee.department',
            'employee.branch',
            'owners',
        ]);

        $normalizedFilters = self::normalizeFilters($filters);
        $previousUser = auth()->user();

        auth()->setUser($targetUser);

        try {
            return PerformanceDashboardReadContext::run(
                function () use ($targetUser, $normalizedFilters, $departmentId, $includeData, $report): array {
                    $loadTotals = $includeData && ! isset($report['section']);
                    $preview = self::buildInspection($targetUser, $normalizedFilters, $departmentId, $loadTotals);

                    return $report === null ? $preview : PerformanceAccessReport::build($targetUser, $preview, $report, $includeData);
                }
            );
        } finally {
            if ($previousUser !== null) {
                auth()->setUser($previousUser);
            } else {
                auth()->forgetUser();
            }
        }
    }

    /**
     * Normalize filter inputs using the same defaults as CompanyDepartmentPerformance::mount().
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function normalizeFilters(array $filters): array
    {
        $companyIds = $filters['company_id'] ?? null;
        if (is_string($companyIds)) {
            $companyIds = explode(',', $companyIds);
        }

        $normalizedCompanies = array_values(array_unique(array_filter(
            array_map('intval', (array) ($companyIds ?? [])),
            fn (int $id): bool => $id > 0,
        )));

        $branchId = filled($filters['branch_id'] ?? null) ? (int) $filters['branch_id'] : null;

        return [
            'search' => trim((string) ($filters['search'] ?? '')),
            'company_id' => $normalizedCompanies !== [] ? $normalizedCompanies : null,
            'branch_id' => ($branchId !== null && $branchId > 0) ? $branchId : null,
            'date_from' => filled($filters['date_from'] ?? null)
                ? (string) $filters['date_from']
                : now()->startOfMonth()->format('Y-m-d'),
            'date_to' => filled($filters['date_to'] ?? null)
                ? (string) $filters['date_to']
                : now()->endOfMonth()->format('Y-m-d'),
            'status' => null,
            'quick_filter' => null,
        ];
    }

    /**
     * Build the full diagnostic payload while $targetUser is set on the auth guard.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function buildInspection(
        User $targetUser,
        array $filters,
        ?int $departmentId,
        bool $includeData,
    ): array {
        [$startDate, $endDate] = CompanyDepartmentPerformanceService::resolveDateRange($filters);
        $authorizedCompanyIds = CompanyDepartmentPerformanceService::getAuthorizedCompanyIds($targetUser);

        $access = self::buildAccessSummary($targetUser, $authorizedCompanyIds);
        $canAccessPage = $access['can_access_performance_page'];
        $isSupervisor = $access['is_supervisor_viewer'];

        $scope = self::buildScopeSummary($targetUser, $filters, $authorizedCompanyIds, $startDate, $endDate, $isSupervisor);
        $abilities = self::buildModelAbilities($targetUser);
        $tabs = self::buildTabsVisibility($canAccessPage, $isSupervisor, $scope['branch_scope']['effective_branch_id'], $abilities);

        $visibleTabs = array_keys(array_filter(
            $tabs,
            fn (array $tab): bool => (bool) ($tab['visible'] ?? false),
        ));

        $warnings = [];
        $data = null;

        if ($canAccessPage && $includeData) {
            $data = self::buildPageData(
                $filters,
                $authorizedCompanyIds,
                $departmentId,
                $startDate,
                $endDate,
                $scope['branch_scope']['effective_branch_id'],
                $isSupervisor,
                $scope['supervisor_scope']['team_employee_ids'],
                $tabs,
                $warnings,
            );
        }

        return [
            'filters' => [
                ...$filters,
                'resolved_start_date' => $startDate,
                'resolved_end_date' => $endDate,
                'department_id' => $departmentId,
                'include_data' => $includeData,
            ],
            'user' => self::buildUserSummary($targetUser),
            'employee' => self::buildEmployeeSummary($targetUser->employee),
            'access' => $access,
            'scope' => $scope,
            'visible_tabs' => $visibleTabs,
            'tabs' => $tabs,
            'model_abilities' => $abilities,
            'warnings' => $warnings,
            'data' => $data,
        ];
    }

    /**
     * Summarize user identity and role metadata.
     *
     * @return array<string, mixed>
     */
    private static function buildUserSummary(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->status,
            'user_type' => $user->user_type instanceof BackedEnum ? $user->user_type->value : $user->user_type,
            'roles' => $user->roles->pluck('name')->values()->all(),
            'has_supervise_permission' => $user->can(EmployeePerformanceAccessService::SUPERVISE_PERMISSION),
        ];
    }

    /**
     * Summarize the linked employee record if present.
     *
     * @return array<string, mixed>|null
     */
    private static function buildEmployeeSummary(?Employee $employee): ?array
    {
        if (! $employee) {
            return null;
        }

        $status = $employee->status instanceof BackedEnum ? $employee->status->value : $employee->status;
        $employmentType = $employee->employment_type instanceof BackedEnum
            ? $employee->employment_type->value
            : $employee->employment_type;

        return [
            'id' => $employee->id,
            'employee_number' => $employee->employee_number,
            'company_id' => $employee->company_id,
            'branch_id' => $employee->branch_id,
            'branch_name' => $employee->branch?->name,
            'department_id' => $employee->department_id,
            'department_name' => $employee->department?->name,
            'status' => $status,
            'is_temporary' => (bool) $employee->is_temporary,
            'employment_type' => $employmentType,
            'is_eligible_saudi_task_employee' => EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee),
        ];
    }

    /**
     * Determine panel/page access flags, viewer mode, and diagnostic reasons.
     *
     * @param  array<int>  $authorizedCompanyIds
     * @return array<string, mixed>
     */
    private static function buildAccessSummary(User $user, array $authorizedCompanyIds): array
    {
        $canAccessPanel = $user->canAccessPanel(Filament::getPanel('admin'));
        $pageCanAccessRaw = CompanyDepartmentPerformance::canAccess();
        $canAccessPage = $canAccessPanel && $pageCanAccessRaw;
        $isSuperAdmin = $user->isSuperAdmin();
        $isOwner = $user->isOwner();
        $isSupervisor = CompanyDepartmentPerformanceService::isSupervisorViewer($user);
        $isFormerSupervisor = EmployeePerformanceAccessService::isFormerOrRevokedSupervisor($user);

        $viewerMode = match (true) {
            ! $canAccessPage => 'no_access',
            $isSuperAdmin => 'super_admin',
            $isOwner => 'owner',
            $isSupervisor => 'supervisor',
            default => 'no_access',
        };

        $reasons = self::resolveAccessReasons(
            $user,
            $authorizedCompanyIds,
            $canAccessPanel,
            $isSuperAdmin,
            $isOwner,
            $isSupervisor,
            $isFormerSupervisor,
        );

        return [
            'can_access_panel' => $canAccessPanel,
            'page_can_access_raw' => $pageCanAccessRaw,
            'can_access_performance_page' => $canAccessPage,
            'can_access_supervisor_performance_page' => $canAccessPanel && SupervisorPerformance::canAccess(),
            'is_super_admin' => $isSuperAdmin,
            'is_owner' => $isOwner,
            'is_supervisor_viewer' => $isSupervisor,
            'is_former_or_revoked_supervisor' => $isFormerSupervisor,
            'viewer_mode' => $viewerMode,
            'reasons' => $reasons,
        ];
    }

    /**
     * Collect machine-readable reason codes explaining why access is granted or denied.
     *
     * @param  array<int>  $authorizedCompanyIds
     * @return array<int, string>
     */
    private static function resolveAccessReasons(
        User $user,
        array $authorizedCompanyIds,
        bool $canAccessPanel,
        bool $isSuperAdmin,
        bool $isOwner,
        bool $isSupervisor,
        bool $isFormerSupervisor,
    ): array {
        $reasons = [];

        if ($user->status !== 'active') {
            $reasons[] = 'inactive_user';
        }

        if (! $canAccessPanel && $user->status === 'active'
            && ! $user->employee()->exists()
            && $user->employee()->withTrashed()->exists()) {
            $reasons[] = 'soft_deleted_employee';
        }

        if ($isSuperAdmin) {
            $reasons[] = 'super_admin';

            return $reasons;
        }

        if ($isOwner) {
            $reasons[] = $authorizedCompanyIds !== [] ? 'owner_with_companies' : 'owner_without_companies';

            return $reasons;
        }

        if ($isSupervisor) {
            $reasons[] = 'active_supervisor';

            return $reasons;
        }

        if ($isFormerSupervisor) {
            $reasons[] = 'former_or_revoked_supervisor';
        }

        $hasSupervisePerm = $user->can(EmployeePerformanceAccessService::SUPERVISE_PERMISSION);
        if (! $hasSupervisePerm) {
            $reasons[] = 'missing_supervise_permission';
        } elseif (! EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($user->employee)) {
            $reasons[] = 'not_eligible_saudi_employee';
        }

        $reasons[] = 'no_performance_role';

        return array_values(array_unique($reasons));
    }

    /**
     * Compute authorized companies, branch restrictions, and supervisor team windows.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<int>  $authorizedCompanyIds
     * @return array<string, mixed>
     */
    private static function buildScopeSummary(
        User $user,
        array $filters,
        array $authorizedCompanyIds,
        string $startDate,
        string $endDate,
        bool $isSupervisor,
    ): array {
        $companies = $authorizedCompanyIds === []
            ? []
            : Company::query()
                ->whereIn('id', $authorizedCompanyIds)
                ->orderBy('trade_name')
                ->get(['id', 'trade_name', 'trade_name_en', 'company_number'])
                ->map(fn (Company $company): array => [
                    'id' => $company->id,
                    'trade_name' => $company->trade_name,
                    'trade_name_en' => $company->trade_name_en,
                    'company_number' => $company->company_number,
                ])
                ->values()
                ->all();

        $restrictedBranchId = CompanyDepartmentPerformanceService::resolveBranchId([], $user);
        $effectiveBranchId = CompanyDepartmentPerformanceService::resolveBranchId($filters, $user);

        $branchCompanyIds = $authorizedCompanyIds;
        if (filled($filters['company_id'] ?? null)) {
            $branchCompanyIds = array_values(array_intersect($branchCompanyIds, (array) $filters['company_id']));
        }

        $branchOptions = $branchCompanyIds === []
            ? []
            : Branch::query()
                ->whereIn('company_id', $branchCompanyIds)
                ->when($restrictedBranchId !== null, fn ($query) => $query->whereKey($restrictedBranchId))
                ->orderBy('id')
                ->pluck('name', 'id')
                ->map(fn ($name, $id): array => ['id' => (int) $id, 'label' => $name])
                ->values()
                ->all();

        $teamWindows = $isSupervisor
            ? EmployeePerformanceAccessService::teamWindows(
                $user,
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            )
            : [];

        $teamIds = $isSupervisor
            ? CompanyDepartmentPerformanceService::supervisorTeamIds($user, $startDate, $endDate)
            : [];

        $teamEmployees = $teamIds === []
            ? []
            : Employee::query()
                ->with('user:id,name')
                ->whereIn('id', $teamIds)
                ->orderBy('id')
                ->get(['id', 'user_id', 'employee_number', 'company_id', 'department_id'])
                ->map(fn (Employee $employee): array => [
                    'id' => $employee->id,
                    'name' => $employee->user?->name,
                    'employee_number' => $employee->employee_number,
                    'company_id' => $employee->company_id,
                    'department_id' => $employee->department_id,
                ])
                ->values()
                ->all();

        return [
            'authorized_company_ids' => $authorizedCompanyIds,
            'authorized_companies' => $companies,
            'branch_scope' => [
                'can_access_all_branches' => $user->canAccessAllBranches(),
                'restricted_branch_id' => $restrictedBranchId,
                'effective_branch_id' => $effectiveBranchId,
                'branch_filter_options' => $branchOptions,
            ],
            'supervisor_scope' => [
                'is_supervisor_viewer' => $isSupervisor,
                'is_former_or_revoked_supervisor' => EmployeePerformanceAccessService::isFormerOrRevokedSupervisor($user),
                'team_windows' => $teamWindows,
                'team_employee_ids' => $teamIds,
                'team_employees' => $teamEmployees,
            ],
        ];
    }

    /**
     * Evaluate Gate::allows('viewAny', ...) for every model checked on the performance page.
     *
     * @return array<string, bool>
     */
    private static function buildModelAbilities(User $user): array
    {
        return [
            'attendance' => Gate::allows('viewAny', Attendance::class),
            'company' => Gate::allows('viewAny', Company::class),
            'debt' => Gate::allows('viewAny', Debt::class),
            'employee' => Gate::allows('viewAny', Employee::class),
            'leave' => Gate::allows('viewAny', Leave::class),
            'payroll_record' => Gate::allows('viewAny', PayrollRecord::class),
            'service_transaction' => Gate::allows('viewAny', ServiceTransaction::class),
            'task_assignment' => Gate::allows('viewAny', TaskAssignment::class),
            'treasury_transaction' => Gate::allows('viewAny', TreasuryTransaction::class),
            'violation' => Gate::allows('viewAny', Violation::class),
            'tickets_can_view' => CompanyTicketsPerformanceService::canView($user),
        ];
    }

    /**
     * Mirror exact tab and sub-section visibility rules from CompanyDepartmentPerformance.
     *
     * @param  array<string, bool>  $abilities
     * @return array<string, array<string, mixed>>
     */
    private static function buildTabsVisibility(
        bool $canAccessPage,
        bool $isSupervisor,
        ?int $effectiveBranchId,
        array $abilities,
    ): array {
        $canTasks = $abilities['task_assignment'];
        $canServices = $abilities['service_transaction'];
        $canPayroll = $abilities['payroll_record'];
        $canDebts = ! $isSupervisor && $abilities['debt'];
        $canViolations = ! $isSupervisor && ViolationsSummary::canAccess();
        $canEmployeeCompliance = $abilities['employee'];
        $canCompanyCompliance = ! $isSupervisor && $abilities['company'];
        $canAttendance = AttendanceSummary::canAccess();
        $canLeaves = LeavesSummary::canAccess();
        $canTreasury = CompanyFinancialPerformanceService::canViewTreasury();
        $canWorkflow = ServiceTransactionResource::canViewAny();

        $treasuryHiddenReason = match (true) {
            ! $canTreasury => 'no_permission',
            $isSupervisor => 'supervisor_viewer',
            $effectiveBranchId !== null => 'branch_restricted_or_filtered',
            default => null,
        };

        return [
            'summary' => [
                'visible' => $canAccessPage,
                'cards_visibility' => [
                    'tasks_deficiencies' => $canAccessPage && ($canTasks || $canServices),
                    'collection_debts' => $canAccessPage && ($canPayroll || $canDebts),
                    'violations' => $canAccessPage && ! $isSupervisor && $canViolations,
                    'payroll' => $canAccessPage && $canPayroll,
                    'compliance' => $canAccessPage && ($canEmployeeCompliance || $canCompanyCompliance),
                    'on_time' => $canAccessPage && $canServices,
                ],
            ],
            'operations' => [
                'visible' => $canAccessPage,
                'statements_visibility' => [
                    'services' => $canAccessPage && $canServices,
                    'deficiencies' => $canAccessPage && $canServices,
                    'tasks' => $canAccessPage && $canTasks,
                ],
            ],
            'workforce' => [
                'visible' => $canAccessPage && ($canAttendance || $canLeaves),
                'sub_sections' => [
                    'attendance' => $canAccessPage && $canAttendance,
                    'leaves' => $canAccessPage && $canLeaves,
                ],
            ],
            'compliance' => [
                'visible' => $canAccessPage && CompanyCompliancePerformanceService::canView(),
                'sub_sections' => [
                    'employee_documents' => $canAccessPage && $canEmployeeCompliance,
                    'company_licenses_and_subscriptions' => $canAccessPage && $canCompanyCompliance,
                ],
            ],
            'violations' => [
                'visible' => $canAccessPage && $canViolations,
            ],
            'financial' => [
                'visible' => $canAccessPage && CompanyFinancialPerformanceService::canView(),
                'sub_sections' => [
                    'treasury' => $canAccessPage && ! $isSupervisor && $canTreasury && $effectiveBranchId === null,
                    'treasury_hidden_reason' => $treasuryHiddenReason,
                    'receipts_and_custody' => $canAccessPage && ! $isSupervisor && $canWorkflow,
                    'settlements' => $canAccessPage && ! $isSupervisor && $canWorkflow,
                    'payroll' => $canAccessPage && $canPayroll,
                    'payroll_team_scoped' => $isSupervisor,
                    'collection' => $canAccessPage && $canPayroll,
                    'collection_team_scoped' => $isSupervisor,
                    'debts' => $canAccessPage && $canDebts,
                ],
            ],
            'tickets' => [
                'visible' => $canAccessPage && $abilities['tickets_can_view'],
            ],
        ];
    }

    /**
     * Execute the visible performance dashboard services in read-only mode.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<int>  $authorizedCompanyIds
     * @param  array<int>  $teamEmployeeIds
     * @param  array<string, array<string, mixed>>  $tabs
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>
     */
    private static function buildPageData(
        array $filters,
        array $authorizedCompanyIds,
        ?int $departmentId,
        string $startDate,
        string $endDate,
        ?int $effectiveBranchId,
        bool $isSupervisor,
        array $teamEmployeeIds,
        array $tabs,
        array &$warnings,
    ): array {
        /** @var Collection<int, object> $departmentsOverview */
        $departmentsOverview = CompanyDepartmentPerformanceService::getDepartmentsOverview($filters);

        $validSummaryDepartmentId = null;
        if ($departmentId !== null) {
            if ($departmentsOverview->contains('department_id', $departmentId)) {
                $validSummaryDepartmentId = $departmentId;
            } else {
                $warnings[] = 'requested_department_not_in_scope';
            }
        }

        $workforceData = null;
        if ($tabs['workforce']['visible']) {
            $workforceCompanyIds = $authorizedCompanyIds;
            if (filled($filters['company_id'] ?? null)) {
                $workforceCompanyIds = array_values(array_intersect($workforceCompanyIds, (array) $filters['company_id']));
            }

            $wfFilters = [
                'company_id' => $workforceCompanyIds ?: [0],
                'branch_id' => $effectiveBranchId,
            ];
            $employeeIds = $isSupervisor ? $teamEmployeeIds : null;
            $month = substr($startDate, 0, 7);
            $year = (int) substr($startDate, 0, 4);

            $workforceData = [
                'month' => $month,
                'year' => $year,
                'attendance' => $tabs['workforce']['sub_sections']['attendance']
                    ? AttendanceSummaryService::getStats($wfFilters + ['month' => $month], $employeeIds)
                    : null,
                'leaves' => $tabs['workforce']['sub_sections']['leaves']
                    ? LeaveSummaryService::getOverviewStats($wfFilters + ['year' => $year], $employeeIds)
                    : null,
            ];
        }

        return [
            'summary' => CompanySummaryOverviewService::build($filters, $authorizedCompanyIds, $validSummaryDepartmentId),
            'operations' => [
                'overall_stats' => CompanyDepartmentPerformanceService::getOverallStats($filters),
                'performance_score' => PerformanceScoreService::getScore($filters),
                'companies_summary' => CompanyDepartmentPerformanceService::getCompaniesSummary($filters)->values()->all(),
                'departments_overview' => $departmentsOverview->values()->all(),
            ],
            'workforce' => $workforceData,
            'compliance' => $tabs['compliance']['visible']
                ? CompanyCompliancePerformanceService::getStats($filters)
                : null,
            'violations' => $tabs['violations']['visible']
                ? CompanyViolationsPerformanceService::getStats($filters)
                : null,
            'financial' => $tabs['financial']['visible']
                ? CompanyFinancialPerformanceService::overview($filters, $authorizedCompanyIds)
                : null,
            'tickets' => $tabs['tickets']['visible']
                ? CompanyTicketsPerformanceService::getStats($filters)
                : null,
        ];
    }
}
