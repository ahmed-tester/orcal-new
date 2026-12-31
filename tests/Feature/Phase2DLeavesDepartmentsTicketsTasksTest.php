<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\LeaveStatus;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Filament\Resources\Directives\DirectiveResource;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directives\Directive;
use App\Models\Directives\DirectiveCategory;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Owner;
use App\Models\SupervisionShift;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Attendance\SaudiAttendancePeriodReportService;
use App\Services\CompanyAuthorizationService;
use App\Services\Departments\DepartmentHierarchyService;
use App\Services\Leaves\LeaveBalanceService;
use App\Services\Leaves\LeaveSummaryService;
use App\Services\Tasks\TaskAssignmentItemReviewService;
use App\Services\Tasks\TaskAssignmentStatusResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Phase2DLeavesDepartmentsTicketsTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'override_leave_balance',
            'change_leave_status',
            'view_any_payroll_record',
            'view_any_saudi_employee',
            'update_department',
            'create_department',
            'update_saudi_employee',
            'manage_tickets',
            'review_task_assignment',
            'extend_task_assignment_due_date',
            'supervise_task_team',
            'view_any_directive',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrgFixture(): array
    {
        $companyA = Company::create(['trade_name' => 'Company A', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Company B', 'status' => 'active']);

        $branchA1 = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A1', 'status' => 'active']);
        $branchA2 = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A2', 'status' => 'active']);
        $branchB2 = Branch::create(['company_id' => $companyB->id, 'name' => 'Branch B2', 'status' => 'active']);

        $layer1 = Department::create(['name' => 'Group Mgmt', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'General Mgmt', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3B = Department::create(['name' => 'Supervision B', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $layer3B->companies()->sync([$companyB->id]);

        $layer3AB = Department::create(['name' => 'Supervision AB', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $layer3AB->companies()->sync([$companyA->id, $companyB->id]);

        return compact('companyA', 'companyB', 'branchA1', 'branchA2', 'branchB2', 'layer1', 'layer2', 'layer3B', 'layer3AB');
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    private function createSaudiEmployee(
        Company $company,
        Branch $branch,
        ?Department $department = null,
        string $name = 'Employee',
    ): array {
        $user = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'department_id' => $department?->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        EmployeeDetail::create([
            'employee_id' => $employee->id,
            'nationality' => 'Saudi',
        ]);

        return [$user, $employee];
    }

    private function createOwnerUser(array $companies, string $name = 'Owner'): User
    {
        $owner = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);

        foreach ($companies as $company) {
            Owner::create([
                'user_id' => $owner->id,
                'company_id' => $company->id,
                'status' => 'active',
            ]);
        }

        return $owner;
    }

    private function createPendingReviewItem(TaskAssignment $assignment, Task $task): TaskAssignmentItem
    {
        $item = TaskAssignmentItem::create([
            'task_assignment_id' => $assignment->id,
            'task_id' => $task->id,
            'requires_review' => true,
            'status' => TaskStatus::PENDING->value,
        ]);

        DB::table('task_assignment_items')
            ->where('id', $item->id)
            ->update(['status' => TaskStatus::PENDING_REVIEW->value]);

        return $item->refresh();
    }

    private function assertThrowsAuthorization(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_leaves_and_attendance_financial_details_are_scoped_per_company_and_branch(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser([$org['companyB']], 'Owner B');
        [$supervisorB] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], $org['layer3B'], 'Supervisor B');
        $supervisorB->givePermissionTo('view_any_saudi_employee');

        [$staffA1] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Leave Staff A1');
        $staffA1->givePermissionTo(['override_leave_balance', 'change_leave_status']);

        [, $empA1] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Emp A1');
        [, $empA2] = $this->createSaudiEmployee($org['companyA'], $org['branchA2'], null, 'Emp A2');
        [, $empB2] = $this->createSaudiEmployee($org['companyB'], $org['branchB2'], null, 'Emp B2');

        $leaveType = LeaveType::create(['name' => 'Annual', 'company_id' => null, 'default_days' => 21, 'status' => 'active']);
        $leaveA1 = Leave::create(['company_id' => $org['companyA']->id, 'employee_id' => $empA1->id, 'leave_type_id' => $leaveType->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-02', 'days' => 2, 'status' => LeaveStatus::PENDING->value]);
        $leaveA2 = Leave::create(['company_id' => $org['companyA']->id, 'employee_id' => $empA2->id, 'leave_type_id' => $leaveType->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-02', 'days' => 2, 'status' => LeaveStatus::PENDING->value]);
        $leaveB2 = Leave::create(['company_id' => $org['companyB']->id, 'employee_id' => $empB2->id, 'leave_type_id' => $leaveType->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-02', 'days' => 2, 'status' => LeaveStatus::PENDING->value]);

        foreach ([$ownerB, $supervisorB] as $manager) {
            $this->actingAs($manager);
            $this->assertTrue(LeaveBalanceService::canUserOverrideLeaveBalance($manager, $org['companyB']->id, $org['branchB2']->id));
            $this->assertFalse(LeaveBalanceService::canUserOverrideLeaveBalance($manager, $org['companyA']->id, $org['branchA1']->id));
            $this->assertTrue(LeaveSummaryService::canChangeStatus($leaveB2));
            $this->assertFalse(LeaveSummaryService::canChangeStatus($leaveA1));
        }

        $this->actingAs($staffA1);
        $this->assertTrue(LeaveSummaryService::canChangeStatus($leaveA1));
        $this->assertFalse(LeaveSummaryService::canChangeStatus($leaveA2));

        // Attendance period report: supervisor sees A1 and B2 attendance, financial details ONLY for B2.
        Attendance::create(['company_id' => $org['companyA']->id, 'employee_id' => $empA1->id, 'date' => '2026-12-05', 'status' => 'present']);
        Attendance::create(['company_id' => $org['companyB']->id, 'employee_id' => $empB2->id, 'date' => '2026-12-05', 'status' => 'present']);

        $this->actingAs($supervisorB);
        $report = SaudiAttendancePeriodReportService::buildReport([
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-10',
        ], $supervisorB);

        $rowsByEmp = $report['rows']->keyBy('employee_id');
        $this->assertFalse($rowsByEmp[$empA1->id]['can_view_financial']);
        $this->assertNull($rowsByEmp[$empA1->id]['salary_reference']);
        $this->assertTrue($rowsByEmp[$empB2->id]['can_view_financial']);

        $detailsA1 = SaudiAttendancePeriodReportService::buildEmployeePeriodDetails($empA1, '2026-12-01', '2026-12-10', $supervisorB);
        $detailsB2 = SaudiAttendancePeriodReportService::buildEmployeePeriodDetails($empB2, '2026-12-01', '2026-12-10', $supervisorB);
        $this->assertFalse($detailsA1['can_view_financial']);
        $this->assertTrue($detailsB2['can_view_financial']);
    }

    public function test_department_assignment_blocks_supervisor_self_assignment_and_partial_coverage(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser([$org['companyB']], 'Owner B');
        $ownerAB = $this->createOwnerUser([$org['companyA'], $org['companyB']], 'Owner AB');
        [$supervisorB, $supervisorEmp] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], $org['layer3B'], 'Supervisor B');
        [, $targetEmp] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Target Emp');

        // Supervisor alone cannot modify department links.
        $this->actingAs($supervisorB);
        $this->assertThrowsAuthorization(fn () => DepartmentHierarchyService::authorizeAssignment(
            $org['layer2']->id,
            [$org['companyB']->id],
            $org['layer3B'],
        ));

        // Self-assignment blocked even for full-rights user.
        $this->actingAs($ownerAB);
        $supervisorEmp->department_id = $org['layer3AB']->id;
        // Use supervisor themselves as actor.
        $this->actingAs($supervisorB);
        $this->assertThrowsAuthorization(fn () => $supervisorEmp->save());
        $supervisorEmp->department_id = $org['layer3B']->id;

        // Partial owner (B only) cannot assign employee to shared A+B department.
        $this->actingAs($ownerB);
        $targetEmp->department_id = $org['layer3AB']->id;
        $this->assertThrowsAuthorization(fn () => $targetEmp->save());

        // Full owner (A+B) succeeds.
        $this->actingAs($ownerAB);
        $targetEmp->department_id = $org['layer3AB']->id;
        $targetEmp->save();
        $this->assertSame($org['layer3AB']->id, $targetEmp->fresh()->department_id);
    }

    public function test_ticket_paths_unify_company_management_and_personal_ticket_access(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser([$org['companyB']], 'Owner B');
        [$supervisorB] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], $org['layer3B'], 'Supervisor B');
        [$userA1] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'User A1');
        [$userB2] = $this->createSaudiEmployee($org['companyB'], $org['branchB2'], null, 'User B2');

        $ticketA = Ticket::create(['user_id' => $userA1->id, 'company_id' => $org['companyA']->id, 'subject' => 'Ticket A', 'description' => 'Desc A', 'status' => 'open']);
        $ticketB = Ticket::create(['user_id' => $userB2->id, 'company_id' => $org['companyB']->id, 'subject' => 'Ticket B', 'description' => 'Desc B', 'status' => 'open']);

        foreach ([$ownerB, $supervisorB] as $manager) {
            $visibleIds = Ticket::query()->accessibleBy($manager)->pluck('id')->all();
            $this->assertSame([$ticketB->id], $visibleIds);
            $this->assertTrue($ticketB->canBeManagedBy($manager));
            $this->assertFalse($ticketA->canBeManagedBy($manager));
            $this->assertTrue(Gate::forUser($manager)->allows('update', $ticketB));
            $this->assertFalse(Gate::forUser($manager)->allows('update', $ticketA));
        }

        // Ordinary user sees and replies to own ticket only, cannot manage or update others.
        $this->assertSame([$ticketA->id], Ticket::query()->accessibleBy($userA1)->pluck('id')->all());
        $this->assertTrue(Gate::forUser($userA1)->allows('view', $ticketA));
        $this->assertTrue(Gate::forUser($userA1)->allows('reply', $ticketA));
        $this->assertFalse(Gate::forUser($userA1)->allows('update', $ticketA));
        $this->assertFalse(Gate::forUser($userA1)->allows('view', $ticketB));
    }

    public function test_tasks_and_directives_preserve_management_scope_and_independent_supervision(): void
    {
        $org = $this->createOrgFixture();
        [$supervisor, $supervisorEmp] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], $org['layer3B'], 'Sup B Leader A');
        $supervisor->givePermissionTo(['supervise_task_team', 'review_task_assignment']);
        [, $teamMemberA] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Member A');
        [, $empB2] = $this->createSaudiEmployee($org['companyB'], $org['branchB2'], null, 'Emp B2');

        SupervisionShift::create([
            'company_id' => $org['companyA']->id,
            'title' => 'Shift A',
            'supervisor_id' => $supervisorEmp->id,
            'assigned_employees' => [$teamMemberA->id],
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'status' => 'active',
        ]);

        $task = Task::create(['name' => 'Review Task', 'default_weight' => 10, 'status' => 'active']);
        $assignA = TaskAssignment::create(['company_id' => $org['companyA']->id, 'employee_id' => $teamMemberA->id, 'assignment_date' => now()->toDateString()]);
        $assignB = TaskAssignment::create(['company_id' => $org['companyB']->id, 'employee_id' => $empB2->id, 'assignment_date' => now()->toDateString()]);
        $assignSelf = TaskAssignment::create(['company_id' => $org['companyB']->id, 'employee_id' => $supervisorEmp->id, 'assignment_date' => now()->toDateString()]);

        $itemA = $this->createPendingReviewItem($assignA, $task);
        $itemB = $this->createPendingReviewItem($assignB, $task);
        $itemSelf = $this->createPendingReviewItem($assignSelf, $task);

        $this->assertTrue(TaskAssignmentItemReviewService::canReview($supervisor, $itemA));
        $this->assertTrue(TaskAssignmentItemReviewService::canReview($supervisor, $itemB));
        $this->assertFalse(TaskAssignmentItemReviewService::canReview($supervisor, $itemSelf));

        // Revoking supervise_task_team removes shift A access without affecting managed company B.
        $supervisor->revokePermissionTo('supervise_task_team');
        app(CompanyAuthorizationService::class)->invalidateCache($supervisor->id);
        $this->assertFalse(TaskAssignmentItemReviewService::canReview($supervisor, $itemA));
        $this->assertTrue(TaskAssignmentItemReviewService::canReview($supervisor, $itemB));

        // Postpone follows managed company.
        $this->assertTrue((new TaskAssignmentStatusResolver($supervisor, $itemB, $assignB))->canPostpone());
        $this->assertFalse((new TaskAssignmentStatusResolver($supervisor, $itemA, $assignA))->canPostpone());

        // Directives: supervisor sees company B directive and own created directive, NOT company A directive.
        $otherCreator = $this->createOwnerUser([$org['companyA']], 'Owner A');
        $cat = DirectiveCategory::create(['name_ar' => 'عام', 'name_en' => 'General', 'slug' => 'general-'.Str::random(5)]);
        $dirA = Directive::create(['title' => 'Dir A', 'category_id' => $cat->id, 'description' => 'x', 'target_type' => Directive::TARGET_SELECTED, 'created_by' => $otherCreator->id]);
        $dirA->recipients()->create(['user_id' => $teamMemberA->user_id, 'employee_id' => $teamMemberA->id]);
        $dirB = Directive::create(['title' => 'Dir B', 'category_id' => $cat->id, 'description' => 'y', 'target_type' => Directive::TARGET_SELECTED, 'created_by' => $otherCreator->id]);
        $dirB->recipients()->create(['user_id' => $empB2->user_id, 'employee_id' => $empB2->id]);
        $dirOwn = Directive::create(['title' => 'Dir Own', 'category_id' => $cat->id, 'description' => 'z', 'target_type' => Directive::TARGET_SELECTED, 'created_by' => $supervisor->id]);

        $this->actingAs($supervisor);
        $visibleDirectives = DirectiveResource::getEloquentQuery()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$dirB->id, $dirOwn->id], $visibleDirectives);
        $this->assertNotContains($dirA->id, $visibleDirectives);
    }
}
