<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\LeaveStatus;
use App\Enums\PerformanceEscalationStatus;
use App\Enums\TicketCategory;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\UserType;
use App\Filament\Pages\CompanyDepartmentPerformance;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Owner;
use App\Models\PerformanceEscalation;
use App\Models\Ticket;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Panel\DashboardAccessService;
use App\Services\Performance\CompanyCompliancePerformanceService;
use App\Services\Performance\CompanyTicketsPerformanceService;
use App\Services\Performance\PerformanceEscalationService;
use App\Services\Performance\SupervisorPerformanceService;
use App\Services\Reports\Types\UsersReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Phase2EReportsDashboardPerformanceAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'view_any_company',
            'view_any_branch',
            'view_any_owner',
            'view_any_saudi_employee',
            'view_any_foreign_employee',
            'view_any_leave',
            'view_any_invoice',
            'view_any_ticket',
            'manage_tickets',
            'view_any_performance_escalation',
            'resolve_performance_escalation',
            'view_supervisor_performance_report',
            'view_general_reports',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    public function test_tickets_compliance_and_escalations_do_not_leak_non_managed_company_a(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $supervisor, $layer3Dept] = $this->createCompanyABSupervisorScenario();

        $empA = $this->createEmployee($companyA, $branchA, 'Emp A');
        $empB = $this->createEmployee($companyB, $branchB, 'Emp B');

        Ticket::query()->create([
            'ticket_number' => 'TKT-A-'.Str::random(4),
            'user_id' => $empA->user_id,
            'company_id' => $companyA->id,
            'subject' => 'Ticket A',
            'description' => 'Desc A',
            'category' => TicketCategory::TECHNICAL->value,
            'priority' => TicketPriority::HIGH->value,
            'status' => TicketStatus::OPEN->value,
        ]);

        Ticket::query()->create([
            'ticket_number' => 'TKT-B-'.Str::random(4),
            'user_id' => $empB->user_id,
            'company_id' => $companyB->id,
            'subject' => 'Ticket B',
            'description' => 'Desc B',
            'category' => TicketCategory::TECHNICAL->value,
            'priority' => TicketPriority::HIGH->value,
            'status' => TicketStatus::OPEN->value,
        ]);

        $escalationA = PerformanceEscalation::query()->create([
            'company_id' => $companyA->id,
            'subject_type' => PerformanceEscalation::SUBJECT_DEPARTMENT,
            'subject_id' => $layer3Dept->id,
            'rule_key' => PerformanceEscalationService::RULE_DEPARTMENT_OPERATIONAL,
            'status' => PerformanceEscalationStatus::OPEN->value,
            'score_at_open' => 50,
            'threshold' => 70,
            'rules_version' => 1,
            'opened_at' => now(),
        ]);

        $escalationB = PerformanceEscalation::query()->create([
            'company_id' => $companyB->id,
            'subject_type' => PerformanceEscalation::SUBJECT_DEPARTMENT,
            'subject_id' => $layer3Dept->id,
            'rule_key' => PerformanceEscalationService::RULE_DEPARTMENT_OPERATIONAL,
            'status' => PerformanceEscalationStatus::OPEN->value,
            'score_at_open' => 50,
            'threshold' => 70,
            'rules_version' => 1,
            'opened_at' => now(),
        ]);

        $this->actingAs($supervisor);

        // 1. CompanyDepartmentPerformance page & SupervisorPerformanceService
        $this->assertTrue(CompanyDepartmentPerformance::canAccess());
        $this->assertSame([$companyB->id], SupervisorPerformanceService::authorizedCompanyIds($supervisor));
        $this->assertTrue(SupervisorPerformanceService::canViewReport($supervisor));

        // 2. Tickets performance stats must include ONLY Company B (not Company A)
        $ticketStats = CompanyTicketsPerformanceService::getStats([]);
        $this->assertSame(1, (int) $ticketStats['totals']['all']);

        // 3. Compliance performance stats: licenses & employees from Company B only
        $complianceStats = CompanyCompliancePerformanceService::getStats([]);
        $this->assertTrue($complianceStats['has_data']);
        $this->assertSame(1, (int) ($complianceStats['licenses']['municipality']['unspecified'] ?? 0));

        // 4. Escalations: allowed for B, denied for A
        $this->assertSame([$companyB->id], PerformanceEscalationService::authorizedEscalationCompanyIds($supervisor));
        $this->assertTrue(Gate::forUser($supervisor)->allows('view', $escalationB));
        $this->assertFalse(Gate::forUser($supervisor)->allows('view', $escalationA));

        // 5. Revoking supervision immediately removes access without manual cache clear
        $layer3Dept->companies()->sync([]);
        app(CompanyAuthorizationService::class)->invalidateCache();

        $this->assertFalse(CompanyTicketsPerformanceService::canView($supervisor));
        $this->assertSame([], PerformanceEscalationService::authorizedEscalationCompanyIds($supervisor));
        $this->assertFalse(Gate::forUser($supervisor)->allows('view', $escalationB));
        $this->assertFalse(SupervisorPerformanceService::canViewReport($supervisor));
    }

    public function test_users_report_stats_scope_each_source_and_reflect_revocation(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $supervisor, $layer3Dept] = $this->createCompanyABSupervisorScenario();

        $empA = $this->createEmployee($companyA, $branchA, 'Report Emp A');
        $empB = $this->createEmployee($companyB, $branchB, 'Report Emp B');

        $leaveType = LeaveType::query()->create([
            'name' => 'Annual',
            'name_en' => 'Annual',
            'days_per_year' => 21,
            'is_paid' => true,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        Leave::query()->create([
            'employee_id' => $empA->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'days_count' => 2,
            'status' => LeaveStatus::PENDING->value,
        ]);

        Leave::query()->create([
            'employee_id' => $empB->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'days_count' => 2,
            'status' => LeaveStatus::PENDING->value,
        ]);

        Invoice::query()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'invoice_number' => 'INV-A-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 1000,
            'paid_amount' => 0,
            'remaining_amount' => 1000,
            'payment_status' => 'unpaid',
        ]);

        Invoice::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'invoice_number' => 'INV-B-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 250,
            'paid_amount' => 0,
            'remaining_amount' => 250,
            'payment_status' => 'unpaid',
        ]);

        $this->actingAs($supervisor);

        $report = new UsersReport;
        $stats = $report->getStats();

        // Only Company B's employee (1), pending leave (1), and unpaid invoice (250.00)
        $this->assertSame(1, $stats[0]['value']);
        $this->assertSame(1, $stats[1]['value']);
        $this->assertStringStartsWith('250.00', $stats[2]['value']);

        // After revoking supervision, supervisor has no explicit permissions -> 0 everywhere
        $layer3Dept->companies()->sync([]);
        app(CompanyAuthorizationService::class)->invalidateCache();

        $revokedStats = $report->getStats();
        $this->assertSame(0, $revokedStats[0]['value']);
        $this->assertSame(0, $revokedStats[1]['value']);
        $this->assertStringStartsWith('0.00', $revokedStats[2]['value']);
    }

    public function test_dashboard_access_service_matches_owner_and_supervisor_and_protects_view_any_owner(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $supervisor] = $this->createCompanyABSupervisorScenario();

        $ownerUser = User::query()->create([
            'name' => 'Owner B',
            'email' => 'owner-b-'.Str::random(5).'@example.test',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER->value,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        Owner::query()->create([
            'user_id' => $ownerUser->id,
            'company_id' => $companyB->id,
            'ownership_percentage' => 100,
        ]);

        $dashboard = app(DashboardAccessService::class);

        $ownerBranchScope = $dashboard->resolveSourceScope($ownerUser, 'view_any_branch', true);
        $supervisorBranchScope = $dashboard->resolveSourceScope($supervisor, 'view_any_branch', true);

        $this->assertTrue($ownerBranchScope['allowed']);
        $this->assertTrue($supervisorBranchScope['allowed']);
        $this->assertSame([$companyB->id], $ownerBranchScope['company_ids']);
        $this->assertSame([$companyB->id], $supervisorBranchScope['company_ids']);
        $this->assertNull($supervisorBranchScope['branch_id']);

        // Decision #4: view_any_owner is NOT delegated by supervision
        $supervisorOwnerScope = $dashboard->resolveSourceScope($supervisor, 'view_any_owner', false);
        $this->assertFalse($supervisorOwnerScope['allowed']);
    }

    /**
     * @return array{0: Company, 1: Branch, 2: Company, 3: Branch, 4: User, 5: Department}
     */
    private function createCompanyABSupervisorScenario(): array
    {
        $companyA = Company::query()->create([
            'trade_name' => 'Company A '.Str::random(4),
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $branchA = Branch::query()->create([
            'company_id' => $companyA->id,
            'name' => 'Branch A1',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $companyB = Company::query()->create([
            'trade_name' => 'Company B '.Str::random(4),
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $branchB = Branch::query()->create([
            'company_id' => $companyB->id,
            'name' => 'Branch B1',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $layer1 = Department::query()->create([
            'name' => 'Group Admin '.Str::random(4),
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $layer2 = Department::query()->create([
            'name' => 'Main Dept '.Str::random(4),
            'parent_id' => $layer1->id,
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $layer3 = Department::query()->create([
            'name' => 'Sub Dept B '.Str::random(4),
            'parent_id' => $layer2->id,
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $layer3->companies()->sync([$companyB->id]);

        $supervisor = User::query()->create([
            'name' => 'Supervisor B',
            'email' => 'sup-'.Str::random(5).'@example.test',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $supEmployee = Employee::query()->create([
            'user_id' => $supervisor->id,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'department_id' => $layer3->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        EmployeeDetail::query()->create([
            'employee_id' => $supEmployee->id,
            'nationality' => 'سعودي',
            'national_id' => '10'.random_int(10000000, 99999999),
        ]);

        return [$companyA, $branchA, $companyB, $branchB, $supervisor, $layer3];
    }

    private function createEmployee(Company $company, Branch $branch, string $name): Employee
    {
        $user = User::query()->create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(5).'@example.test',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'branch_id' => $branch->id,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        EmployeeDetail::query()->create([
            'employee_id' => $employee->id,
            'nationality' => 'سعودي',
            'national_id' => '10'.random_int(10000000, 99999999),
        ]);

        return $employee;
    }
}
