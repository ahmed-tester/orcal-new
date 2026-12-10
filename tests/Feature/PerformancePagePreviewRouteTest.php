<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\SupervisionShift;
use App\Models\User;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PerformancePagePreviewRouteTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        Role::findOrCreate(UserType::SUPER_ADMIN->value, 'web');
        $admin = User::factory()->create([
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => 'active',
        ]);
        $admin->assignRole(UserType::SUPER_ADMIN->value);

        return $admin;
    }

    public function test_guest_and_non_super_admin_cannot_access_preview_route(): void
    {
        $target = User::factory()->create(['status' => 'active']);
        $url = route('system.performance-preview', ['userId' => $target->id]);

        $this->get($url)
            ->assertRedirect(Filament::getPanel('admin')->getLoginUrl());

        $this->getJson($url)
            ->assertUnauthorized();

        $owner = User::factory()->create([
            'user_type' => UserType::OWNER->value,
            'status' => 'active',
        ]);
        $this->actingAs($owner)->getJson($url)->assertForbidden();

        $employee = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'status' => 'active',
        ]);
        $this->actingAs($employee)->getJson($url)->assertForbidden();
    }

    public function test_missing_user_returns_404_json(): void
    {
        $admin = $this->createSuperAdmin();

        $this->actingAs($admin)
            ->getJson(route('system.performance-preview', ['userId' => 999999]))
            ->assertNotFound()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('user_id', 999999);
    }

    public function test_super_admin_can_preview_owner_scope_tabs_and_session_remains_unchanged(): void
    {
        $admin = $this->createSuperAdmin();
        $companyA = Company::create(['trade_name' => 'Alpha Co']);
        $companyB = Company::create(['trade_name' => 'Beta Co']);

        Permission::findOrCreate('view_any_task_assignment', 'web');
        Permission::findOrCreate('view_any_payroll_record', 'web');
        Permission::findOrCreate('view_any_violation', 'web');

        $owner = User::factory()->create([
            'user_type' => UserType::OWNER->value,
            'status' => 'active',
        ]);
        Owner::create([
            'company_id' => $companyA->id,
            'user_id' => $owner->id,
        ]);
        $owner->givePermissionTo([
            'view_any_task_assignment',
            'view_any_payroll_record',
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('system.performance-preview', ['userId' => $owner->id]));

        $response->assertOk()
            ->assertJsonPath('user.id', $owner->id)
            ->assertJsonPath('access.can_access_performance_page', true)
            ->assertJsonPath('access.viewer_mode', 'owner')
            ->assertJsonPath('scope.authorized_company_ids', [$companyA->id])
            ->assertJsonPath('tabs.summary.visible', true)
            ->assertJsonPath('tabs.operations.visible', true)
            ->assertJsonPath('tabs.financial.visible', true)
            ->assertJsonPath('tabs.financial.sub_sections.payroll', true)
            ->assertJsonPath('tabs.financial.sub_sections.treasury', true)
            ->assertJsonPath('tabs.violations.visible', true)
            ->assertJsonPath('tabs.tickets.visible', true);

        $authorizedNames = collect($response->json('scope.authorized_companies'))->pluck('trade_name')->all();
        $this->assertSame(['Alpha Co'], $authorizedNames);
        $this->assertNotContains($companyB->id, $response->json('scope.authorized_company_ids'));

        $summaryCompanyIds = collect($response->json('data.operations.companies_summary'))->pluck('company_id')->all();
        $this->assertSame([$companyA->id], $summaryCompanyIds);

        $this->assertSame($admin->id, auth()->id());
    }

    public function test_super_admin_can_preview_supervisor_scope_and_restrictions(): void
    {
        $admin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'Supervisor Co']);
        $department = Department::create(['company_id' => $company->id, 'name' => 'Ops Dept']);

        Permission::findOrCreate(EmployeePerformanceAccessService::SUPERVISE_PERMISSION, 'web');
        Permission::findOrCreate('view_any_task_assignment', 'web');
        Permission::findOrCreate('view_any_violation', 'web');
        Permission::findOrCreate('view_any_treasury_transaction', 'web');
        Permission::findOrCreate('view_any_payroll_record', 'web');

        $supervisorUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'status' => 'active',
        ]);
        $supervisorUser->givePermissionTo([
            EmployeePerformanceAccessService::SUPERVISE_PERMISSION,
            'view_any_task_assignment',
            'view_any_violation',
            'view_any_treasury_transaction',
            'view_any_payroll_record',
        ]);
        $supervisorEmp = Employee::create([
            'user_id' => $supervisorUser->id,
            'company_id' => $company->id,
            'department_id' => $department->id,
            'status' => 'active',
            'is_temporary' => false,
        ]);

        $memberUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'status' => 'active',
        ]);
        $memberEmp = Employee::create([
            'user_id' => $memberUser->id,
            'company_id' => $company->id,
            'department_id' => $department->id,
            'status' => 'active',
            'is_temporary' => false,
        ]);

        SupervisionShift::create([
            'company_id' => $company->id,
            'supervisor_id' => $supervisorEmp->id,
            'type' => 'supervision',
            'status' => 'active',
            'assigned_employees' => [$memberEmp->id],
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('system.performance-preview', ['userId' => $supervisorUser->id]));

        $response->assertOk()
            ->assertJsonPath('access.can_access_performance_page', true)
            ->assertJsonPath('access.viewer_mode', 'supervisor')
            ->assertJsonPath('scope.supervisor_scope.is_supervisor_viewer', true)
            ->assertJsonPath('tabs.workforce.visible', false)
            ->assertJsonPath('tabs.compliance.visible', false)
            ->assertJsonPath('tabs.violations.visible', false)
            ->assertJsonPath('tabs.tickets.visible', false)
            ->assertJsonPath('tabs.financial.visible', true)
            ->assertJsonPath('tabs.financial.sub_sections.treasury', false)
            ->assertJsonPath('tabs.financial.sub_sections.treasury_hidden_reason', 'supervisor_viewer')
            ->assertJsonPath('tabs.financial.sub_sections.payroll_team_scoped', true);

        $teamIds = $response->json('scope.supervisor_scope.team_employee_ids');
        $this->assertEqualsCanonicalizing([$memberEmp->id, $supervisorEmp->id], $teamIds);
    }

    public function test_regular_employee_and_inactive_user_return_no_access_and_null_data(): void
    {
        $admin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'General Co']);

        $regularUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $regularUser->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);

        $this->actingAs($admin)
            ->getJson(route('system.performance-preview', ['userId' => $regularUser->id]))
            ->assertOk()
            ->assertJsonPath('access.can_access_performance_page', false)
            ->assertJsonPath('access.viewer_mode', 'no_access')
            ->assertJsonPath('visible_tabs', [])
            ->assertJsonPath('data', null);

        $inactiveOwner = User::factory()->create([
            'user_type' => UserType::OWNER->value,
            'status' => 'inactive',
        ]);
        Owner::create([
            'company_id' => $company->id,
            'user_id' => $inactiveOwner->id,
        ]);

        $inactiveResponse = $this->actingAs($admin)
            ->getJson(route('system.performance-preview', ['userId' => $inactiveOwner->id]))
            ->assertOk()
            ->assertJsonPath('access.can_access_performance_page', false)
            ->assertJsonPath('access.can_access_panel', false)
            ->assertJsonPath('visible_tabs', [])
            ->assertJsonPath('data', null);

        $this->assertContains('inactive_user', $inactiveResponse->json('access.reasons'));
    }

    public function test_include_data_false_skips_heavy_data_payload(): void
    {
        $admin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'Meta Only Co']);
        $owner = User::factory()->create([
            'user_type' => UserType::OWNER->value,
            'status' => 'active',
        ]);
        Owner::create([
            'company_id' => $company->id,
            'user_id' => $owner->id,
        ]);

        $this->actingAs($admin)
            ->getJson(route('system.performance-preview', ['userId' => $owner->id, 'include_data' => 0]))
            ->assertOk()
            ->assertJsonPath('access.can_access_performance_page', true)
            ->assertJsonPath('scope.authorized_company_ids', [$company->id])
            ->assertJsonPath('tabs.summary.visible', true)
            ->assertJsonPath('filters.include_data', false)
            ->assertJsonPath('data', null);
    }

    public function test_employee_route_previews_linked_user_and_returns_404_when_missing(): void
    {
        $admin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'Employee Lookup Co']);

        $employeeUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'status' => 'active',
        ]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);

        $this->actingAs($admin)
            ->getJson(route('system.performance-preview.employee', ['employeeId' => $employee->id, 'include_data' => 0]))
            ->assertOk()
            ->assertJsonPath('lookup.resolved_by', 'employee_id')
            ->assertJsonPath('lookup.requested_id', $employee->id)
            ->assertJsonPath('lookup.resolved_user_id', $employeeUser->id)
            ->assertJsonPath('lookup.resolved_employee_id', $employee->id)
            ->assertJsonPath('user.id', $employeeUser->id);

        $this->actingAs($admin)
            ->getJson(route('system.performance-preview.employee', ['employeeId' => 999999]))
            ->assertNotFound()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('employee_id', 999999);
    }

    public function test_default_route_falls_back_to_employee_id_when_user_id_is_absent(): void
    {
        $admin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'Fallback Co']);

        $employeeUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'status' => 'active',
        ]);

        $employee = new Employee([
            'user_id' => $employeeUser->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);
        $employee->id = 777;
        $employee->save();

        $this->actingAs($admin)
            ->getJson(route('system.performance-preview', ['userId' => 777, 'include_data' => 0]))
            ->assertOk()
            ->assertJsonPath('lookup.resolved_by', 'employee_id_fallback')
            ->assertJsonPath('lookup.requested_id', 777)
            ->assertJsonPath('lookup.resolved_user_id', $employeeUser->id)
            ->assertJsonPath('lookup.resolved_employee_id', 777)
            ->assertJsonPath('user.id', $employeeUser->id);
    }

    public function test_default_route_warns_when_different_employee_shares_same_numeric_id(): void
    {
        $admin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'Collision Co']);

        $userWithId = User::factory()->create([
            'user_type' => UserType::OWNER->value,
            'status' => 'active',
        ]);
        Owner::create([
            'company_id' => $company->id,
            'user_id' => $userWithId->id,
        ]);

        $otherUser = User::factory()->create([
            'name' => 'Other Colliding Employee',
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'status' => 'active',
        ]);
        $collidingEmployee = new Employee([
            'user_id' => $otherUser->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);
        $collidingEmployee->id = $userWithId->id;
        $collidingEmployee->save();

        $this->actingAs($admin)
            ->getJson(route('system.performance-preview', ['userId' => $userWithId->id, 'include_data' => 0]))
            ->assertOk()
            ->assertJsonPath('lookup.resolved_by', 'user_id')
            ->assertJsonPath('lookup.resolved_user_id', $userWithId->id)
            ->assertJsonPath('lookup.different_employee_with_same_id.employee_id', $collidingEmployee->id)
            ->assertJsonPath('lookup.different_employee_with_same_id.user_id', $otherUser->id)
            ->assertJsonPath('lookup.different_employee_with_same_id.name', 'Other Colliding Employee')
            ->assertJsonPath(
                'lookup.different_employee_with_same_id.employee_preview_url',
                route('system.performance-preview.employee', ['employeeId' => $collidingEmployee->id])
            );
    }

    public function test_preview_routes_and_test_route_file_are_disabled_in_production(): void
    {
        $admin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'Production Guard Co']);
        $employee = Employee::create([
            'user_id' => $admin->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);

        $userUrl = route('system.performance-preview', ['userId' => $admin->id]);
        $employeeUrl = route('system.performance-preview.employee', ['employeeId' => $employee->id]);

        $this->app->instance('env', 'production');

        $this->actingAs($admin)->getJson($userUrl)->assertNotFound();
        $this->actingAs($admin)->getJson($employeeUrl)->assertNotFound();

        $originalRoutes = Route::getRoutes();
        Route::setRoutes(new RouteCollection);

        try {
            require base_path('routes/test.php');
            $this->assertSame(0, Route::getRoutes()->count());
        } finally {
            Route::setRoutes($originalRoutes);
        }
    }
}
