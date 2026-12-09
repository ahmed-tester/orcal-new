<?php

namespace Tests\Feature;

use App\Enums\GeneralStatus;
use App\Enums\JobTitleScope;
use App\Enums\UserType;
use App\Filament\Resources\JobTitles\JobTitleResource;
use App\Filament\Resources\JobTitles\Pages\ListJobTitles;
use App\Filament\Resources\SaudiEmployees\Pages\CreateSaudiEmployee;
use App\Filament\Resources\TemporaryEmployees\Pages\CreateTemporaryEmployee;
use App\Filament\Resources\TemporaryEmployees\Pages\EditTemporaryEmployee;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\TemporaryEmployee;
use App\Models\User;
use App\Services\Employees\JobTitleService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class JobTitleQuickManageTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    public function createApplication()
    {
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = ':memory:';

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        JobTitleService::clearCache();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->companyA = Company::create([
            'trade_name' => 'Company A',
            'status' => 'active',
        ]);

        $this->companyB = Company::create([
            'trade_name' => 'Company B',
            'status' => 'active',
        ]);
    }

    private function createSuperAdmin(): User
    {
        return User::factory()->create([
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
    }

    private function createStaffForCompany(Company $company, array $permissions): User
    {
        $user = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $user->givePermissionTo($permissions);

        Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);

        return $user;
    }

    public function test_job_title_resource_is_hidden_from_sidebar_and_standalone_write_routes_are_disabled(): void
    {
        $this->assertFalse(JobTitleResource::shouldRegisterNavigation());
        $this->assertSame(['index'], array_keys(JobTitleResource::getPages()));
    }

    public function test_super_admin_can_quick_create_and_edit_company_and_global_job_titles(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $component = Livewire::test(CreateTemporaryEmployee::class)
            ->set('data.company_id', $this->companyA->id)
            ->mountAction(TestAction::make('createOption')->schemaComponent('job_title_id'))
            ->setActionData([
                'title_scope' => JobTitleScope::COMPANY->value,
                'company_id' => $this->companyA->id,
                'name' => 'Project Coordinator',
                'job_code' => 'PC-01',
                'sort_order' => 1,
                'status' => GeneralStatus::ACTIVE->value,
                'job_description' => 'Coordinates projects',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $title = JobTitle::where('name', 'Project Coordinator')->first();
        $this->assertNotNull($title);
        $this->assertSame($this->companyA->id, (int) $title->company_id);
        $this->assertFalse($title->is_global);

        $component
            ->assertSet('data.job_title_id', $title->id)
            ->mountAction(TestAction::make('edit_job_title')->schemaComponent('job_title_id'))
            ->setActionData([
                'title_scope' => JobTitleScope::COMPANY->value,
                'company_id' => $this->companyA->id,
                'name' => 'Senior Project Coordinator',
                'job_code' => 'PC-01',
                'sort_order' => 2,
                'status' => GeneralStatus::ACTIVE->value,
                'job_description' => 'Updated',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.job_title_id', $title->id)
            ->mountAction(TestAction::make('createOption')->schemaComponent('job_title_id'))
            ->setActionData([
                'title_scope' => JobTitleScope::GLOBAL->value,
                'name' => 'Group Executive',
                'job_code' => 'GE-01',
                'sort_order' => 0,
                'status' => GeneralStatus::ACTIVE->value,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $globalTitle = JobTitle::where('name', 'Group Executive')->first();
        $this->assertNotNull($globalTitle);
        $this->assertTrue($globalTitle->is_global);
        $this->assertNull($globalTitle->company_id);
        $component->assertSet('data.job_title_id', $globalTitle->id);
    }

    public function test_non_super_admin_cannot_manage_global_or_other_company_titles_and_unauthorized_user_is_blocked(): void
    {
        $globalTitle = JobTitle::create([
            'is_global' => true,
            'company_id' => null,
            'name' => 'Group Director',
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $companyATitle = JobTitle::create([
            'is_global' => false,
            'company_id' => $this->companyA->id,
            'name' => 'Accountant A',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $staff = $this->createStaffForCompany($this->companyA, [
            'view_any_temporary_employee',
            'create_temporary_employee',
            'create_job_title',
            'update_job_title',
        ]);
        $this->actingAs($staff);

        Livewire::test(CreateTemporaryEmployee::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.job_title_id', $globalTitle->id)
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('job_title_id'))
            ->assertActionHidden(TestAction::make('edit_job_title')->schemaComponent('job_title_id'))
            ->set('data.job_title_id', $companyATitle->id)
            ->assertActionVisible(TestAction::make('edit_job_title')->schemaComponent('job_title_id'));

        try {
            JobTitleService::create([
                'title_scope' => JobTitleScope::GLOBAL->value,
                'name' => 'Unauthorized Global',
            ], TemporaryEmployee::class);
            $this->fail('Expected non-super-admin global create to throw AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertFalse(JobTitle::where('name', 'Unauthorized Global')->exists());
        }

        try {
            JobTitleService::update($globalTitle, ['name' => 'Hacked'], TemporaryEmployee::class);
            $this->fail('Expected non-super-admin global update to throw AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertSame('Group Director', $globalTitle->fresh()->name);
        }

        $foreignOnlyStaff = $this->createStaffForCompany($this->companyA, [
            'view_any_foreign_employee',
            'create_foreign_employee',
            'create_job_title',
        ]);
        $this->actingAs($foreignOnlyStaff);

        try {
            JobTitleService::create([
                'company_id' => $this->companyA->id,
                'name' => 'Foreign Only Blocked',
            ], TemporaryEmployee::class);
            $this->fail('Expected foreign-only staff to be blocked on TemporaryEmployee job title create.');
        } catch (AuthorizationException) {
            $this->assertFalse(JobTitle::where('name', 'Foreign Only Blocked')->exists());
        }

        $noTitlePermStaff = $this->createStaffForCompany($this->companyA, [
            'view_any_temporary_employee',
            'create_temporary_employee',
        ]);
        $this->actingAs($noTitlePermStaff);

        Livewire::test(CreateTemporaryEmployee::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.job_title_id', $companyATitle->id)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('job_title_id'))
            ->assertActionHidden(TestAction::make('edit_job_title')->schemaComponent('job_title_id'));

        $this->expectException(AuthorizationException::class);
        JobTitleService::create([
            'company_id' => $this->companyA->id,
            'name' => 'Blocked Title',
        ], TemporaryEmployee::class);
    }

    public function test_model_guards_prevent_conflicting_company_move_parent_cycles_and_linked_deletion_and_preserve_suspended(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $parent = JobTitle::create([
            'company_id' => $this->companyA->id,
            'is_global' => false,
            'name' => 'Department Lead',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $child = JobTitle::create([
            'company_id' => $this->companyA->id,
            'is_global' => false,
            'parent_id' => $parent->id,
            'name' => 'Specialist',
            'status' => GeneralStatus::INACTIVE->value,
        ]);

        $empUser = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        $employee = Employee::create([
            'user_id' => $empUser->id,
            'company_id' => $this->companyA->id,
            'job_title_id' => $child->id,
            'employment_type' => 'temporary',
            'status' => 'active',
        ]);

        // Company move blocked when employees exist in another company.
        try {
            $child->fresh()->update(['company_id' => $this->companyB->id]);
            $this->fail('Expected conflicting company move to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
        }

        // Circular parent blocked.
        try {
            $parent->fresh()->update(['parent_id' => $child->id]);
            $this->fail('Expected circular parent_id to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parent_id', $e->errors());
        }

        // Deletion blocked by policy for staff and by model guard for all users (including super admin).
        $staff = $this->createStaffForCompany($this->companyA, ['delete_job_title']);
        $this->assertFalse($staff->can('delete', $child));
        $this->assertFalse($staff->can('delete', $parent));

        try {
            $child->fresh()->delete();
            $this->fail('Expected deleting job title with employees to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }

        try {
            $parent->fresh()->delete();
            $this->fail('Expected deleting job title with children to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }

        // Preserve GeneralStatus::SUSPENDED.
        $this->actingAs($admin);
        JobTitleService::update($child->fresh(), ['status' => GeneralStatus::SUSPENDED->value], TemporaryEmployee::class);
        $this->assertSame(GeneralStatus::SUSPENDED, $child->fresh()->status);

        // Existing employee retains saved non-active job title on EditTemporaryEmployee.
        Livewire::test(EditTemporaryEmployee::class, ['record' => $employee->getRouteKey()])
            ->assertSet('data.job_title_id', $child->id);

        $this->assertArrayNotHasKey($child->id, JobTitleService::optionsForCompany($this->companyA->id));
        $this->assertArrayHasKey($child->id, JobTitleService::optionsForCompany($this->companyA->id, includeId: $child->id));
    }

    public function test_archived_employees_and_child_titles_block_job_title_archiving(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $titleWithEmployee = JobTitle::create(['name' => 'Employee title', 'company_id' => $this->companyA->id]);
        $titleWithChild = JobTitle::create(['name' => 'Parent title', 'company_id' => $this->companyA->id]);
        $child = JobTitle::create([
            'name' => 'Archived child title',
            'company_id' => $this->companyA->id,
            'parent_id' => $titleWithChild->id,
        ]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'company_id' => $this->companyA->id,
            'job_title_id' => $titleWithEmployee->id,
            'status' => 'active',
        ]);

        JobTitle::whereKey($child->id)->update(['deleted_at' => now()]);
        Employee::whereKey($employee->id)->update(['deleted_at' => now()]);

        Livewire::test(ListJobTitles::class)
            ->assertActionHidden(TestAction::make('delete')->table($titleWithEmployee))
            ->assertActionHidden(TestAction::make('delete')->table($titleWithChild));

        $staff = $this->createStaffForCompany($this->companyA, ['delete_job_title']);
        foreach ([$titleWithEmployee, $titleWithChild] as $title) {
            $this->assertFalse($staff->can('delete', $title));

            try {
                $title->delete();
                $this->fail('Expected archived dependencies to block archiving the job title.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('name', $e->errors());
            }

            $this->assertNotSoftDeleted($title);
        }
    }

    public function test_temporary_employee_keeps_the_selected_title_when_changing_company(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $companyTitle = JobTitle::create([
            'name' => 'Company A specialist',
            'company_id' => $this->companyA->id,
            'status' => GeneralStatus::ACTIVE,
        ]);
        $globalTitle = JobTitle::create([
            'name' => 'Group specialist',
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE,
        ]);
        $employee = TemporaryEmployee::create([
            'user_id' => User::factory()->create(['phone' => '0551234590'])->id,
            'company_id' => $this->companyA->id,
            'job_title_id' => $companyTitle->id,
            'employment_type' => 'temporary',
            'basic_salary' => 1000,
            'annual_leave_days' => 21,
            'status' => 'active',
        ]);

        $component = Livewire::test(EditTemporaryEmployee::class, ['record' => $employee->id])
            ->fillForm(['national_id' => '1098765401'])
            ->set('data.company_id', $this->companyB->id)
            ->assertSet('data.job_title_id', $companyTitle->id);

        $select = $component->instance()->getSchema('form')->getComponent('job_title_id');
        $this->assertSame($companyTitle->formatted_name_with_scope, $select->getOptionLabel());
        $this->assertArrayNotHasKey($companyTitle->id, $select->getOptions());

        $component->call('save')->assertHasFormErrors([
            'job_title_id' => __('organization.job_titles.quick_actions.invalid_for_company'),
        ]);
        $this->assertEquals($this->companyA->id, $employee->fresh()->company_id);
        $this->assertEquals($companyTitle->id, $employee->fresh()->job_title_id);

        $component->set('data.job_title_id', $globalTitle->id)
            ->call('save')
            ->assertHasNoFormErrors()
            ->set('data.company_id', $this->companyA->id)
            ->assertSet('data.job_title_id', $globalTitle->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals($this->companyA->id, $employee->fresh()->company_id);
        $this->assertEquals($globalTitle->id, $employee->fresh()->job_title_id);
    }

    public function test_parent_and_department_scope_and_soft_deleted_job_code_uniqueness_are_enforced(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $deptA = Department::create([
            'company_id' => $this->companyA->id,
            'name' => 'Dept A',
            'status' => 'active',
        ]);

        $deptB = Department::create([
            'company_id' => $this->companyB->id,
            'name' => 'Dept B',
            'status' => 'active',
        ]);

        $globalTitle = JobTitle::create([
            'is_global' => true,
            'company_id' => null,
            'name' => 'Global Chief',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $titleA = JobTitle::create([
            'is_global' => false,
            'company_id' => $this->companyA->id,
            'department_id' => $deptA->id,
            'name' => 'Lead A',
            'job_code' => 'DUP-01',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $titleB = JobTitle::create([
            'is_global' => false,
            'company_id' => $this->companyB->id,
            'name' => 'Lead B',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        // Parent options do not leak unauthorized companies when companyId is null.
        $staffA = $this->createStaffForCompany($this->companyA, [
            'view_any_temporary_employee',
            'create_temporary_employee',
            'create_job_title',
        ]);
        $this->actingAs($staffA);

        $parentOptions = app(JobTitleService::class)->getParentTitleOptions(null, null, $staffA, false);
        $this->assertTrue($parentOptions->has($titleA->id));
        $this->assertTrue($parentOptions->has($globalTitle->id));
        $this->assertFalse($parentOptions->has($titleB->id));

        // Global parent options only include global titles.
        $globalParentOptions = app(JobTitleService::class)->getParentTitleOptions(null, null, $admin, true);
        $this->assertTrue($globalParentOptions->has($globalTitle->id));
        $this->assertFalse($globalParentOptions->has($titleA->id));
        $this->assertFalse($globalParentOptions->has($titleB->id));

        // Cross-company department_id is rejected.
        try {
            JobTitleService::create([
                'company_id' => $this->companyA->id,
                'department_id' => $deptB->id,
                'name' => 'Bad Dept Title',
            ], TemporaryEmployee::class);
            $this->fail('Expected cross-company department_id to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('department_id', $e->errors());
        }

        // Cross-company parent_id is rejected.
        try {
            JobTitleService::create([
                'company_id' => $this->companyA->id,
                'parent_id' => $titleB->id,
                'name' => 'Bad Parent Title',
            ], TemporaryEmployee::class);
            $this->fail('Expected cross-company parent_id to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parent_id', $e->errors());
        }

        // Company-specific parent_id for a global title is rejected.
        $this->actingAs($admin);
        try {
            JobTitleService::create([
                'title_scope' => JobTitleScope::GLOBAL->value,
                'parent_id' => $titleA->id,
                'name' => 'Global With Company Parent',
            ], TemporaryEmployee::class);
            $this->fail('Expected company parent_id on global title to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parent_id', $e->errors());
        }

        // Direct model conversion to global clears department_id as well as company_id.
        $titleA->update(['is_global' => true]);
        $this->assertNull($titleA->fresh()->company_id);
        $this->assertNull($titleA->fresh()->department_id);

        // Soft-deleted job_code in same company still triggers duplicate validation instead of SQL 1062.
        $softDeleted = JobTitle::create([
            'is_global' => false,
            'company_id' => $this->companyA->id,
            'name' => 'Old Role',
            'job_code' => 'SOFT-01',
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $softDeleted->delete();

        try {
            JobTitleService::create([
                'company_id' => $this->companyA->id,
                'name' => 'Reused Code Role',
                'job_code' => 'SOFT-01',
            ], TemporaryEmployee::class);
            $this->fail('Expected soft-deleted job_code collision to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('job_code', $e->errors());
        }

        // Blank name is rejected at service level.
        try {
            JobTitleService::create([
                'company_id' => $this->companyA->id,
                'name' => '   ',
            ], TemporaryEmployee::class);
            $this->fail('Expected blank name to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }

        // Moving a parent title to a company conflicting with its children is blocked.
        JobTitle::create([
            'is_global' => false,
            'company_id' => $this->companyB->id,
            'parent_id' => $globalTitle->id,
            'name' => 'Child Under Global',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        try {
            $globalTitle->fresh()->update([
                'is_global' => false,
                'company_id' => $this->companyA->id,
            ]);
            $this->fail('Expected parent company move conflicting with children to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
        }

        // Unauthenticated optionsForCompany fails closed.
        auth()->logout();
        $this->assertSame([], JobTitleService::optionsForCompany(null));
        $this->assertSame([], JobTitleService::optionsForCompany($this->companyA->id));
    }

    public function test_saudi_employee_form_respects_role_access_and_job_title_permissions(): void
    {
        $companyATitle = JobTitle::create([
            'is_global' => false,
            'company_id' => $this->companyA->id,
            'name' => 'Saudi Coordinator',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        // Super admin can manage job titles from CreateSaudiEmployee.
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        Livewire::test(CreateSaudiEmployee::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.job_title_id', $companyATitle->id)
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('job_title_id'))
            ->assertActionVisible(TestAction::make('edit_job_title')->schemaComponent('job_title_id'));

        // Staff with saudi + job_title permissions but without role-access management cannot manage job titles on Saudi form.
        $lockedStaff = $this->createStaffForCompany($this->companyA, [
            'view_any_saudi_employee',
            'create_saudi_employee',
            'create_job_title',
            'update_job_title',
        ]);
        $this->actingAs($lockedStaff);

        Livewire::test(CreateSaudiEmployee::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.job_title_id', $companyATitle->id)
            ->assertFormFieldIsDisabled('job_title_id')
            ->assertActionDoesNotExist(TestAction::make('createOption')->schemaComponent('job_title_id'))
            ->assertActionHidden(TestAction::make('edit_job_title')->schemaComponent('job_title_id'));
    }
}
