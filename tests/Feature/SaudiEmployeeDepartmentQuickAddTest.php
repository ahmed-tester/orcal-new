<?php

namespace Tests\Feature;

use App\Enums\DepartmentScope;
use App\Enums\UserType;
use App\Filament\Resources\SaudiEmployees\Pages\CreateSaudiEmployee;
use App\Filament\Resources\SaudiEmployees\Pages\EditSaudiEmployee;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\User;
use App\Services\Employees\SaudiEmployeeDepartmentQuickAddService;
use App\Services\Employees\SaudiEmployeeRoleAccessService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SaudiEmployeeDepartmentQuickAddTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'view_any_saudi_employee',
            'create_saudi_employee',
            'update_saudi_employee',
            'update_admin',
            'create_department',
        ] as $permissionName) {
            Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
        }

        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
        $user->assignRole('Super Admin');

        return $user;
    }

    public function test_super_admin_can_quick_add_administration_main_and_sub_departments_in_create_saudi_employee_and_save_employee(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'شركة الاختبار الأولى', 'status' => 'active']);
        $legacySub = Department::create([
            'name' => 'قسم قديم',
            'company_id' => $company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $legacySub->companies()->sync([$company->id]);

        $this->actingAs($superAdmin);

        $component = Livewire::test(CreateSaudiEmployee::class)
            ->fillForm([
                'user_name' => 'سالم الدوسري',
                'national_id' => '1098765432',
                'user_phone' => '0551234567',
                'company_id' => $company->id,
                'basic_salary' => 6000,
                'department_id' => $legacySub->id,
            ])
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('administration_id'))
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('main_department_id'))
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('department_id'))
            ->assertActionDisabled(TestAction::make('createOption')->schemaComponent('department_id'));

        // 1. Add Administration (Layer 1)
        $component->callAction(
            TestAction::make('createOption')->schemaComponent('administration_id'),
            [
                'name' => 'إدارة العمليات',
                'description' => 'إدارة عامة',
            ]
        );

        $admin = Department::query()->where('name', 'إدارة العمليات')->firstOrFail();
        $this->assertNull($admin->parent_id);
        $this->assertTrue($admin->is_global);
        $this->assertNull($admin->company_id);
        $this->assertStringStartsWith('DEP1-', $admin->department_code);

        $component
            ->assertSchemaComponentStateSet('administration_id', $admin->id)
            ->assertSchemaComponentStateSet('main_department_id', null)
            ->assertSchemaComponentStateSet('department_id', null)
            ->assertSchemaComponentStateSet('user_name', 'سالم الدوسري')
            ->assertSchemaComponentStateSet('national_id', '1098765432')
            ->assertSchemaComponentStateSet('company_id', $company->id)
            ->assertActionEnabled(TestAction::make('createOption')->schemaComponent('department_id'));

        // Select an existing department before creating a Main Department to verify it gets cleared
        $component->fillForm(['department_id' => $legacySub->id]);

        // 2. Add Main Department (Layer 2) under the selected Administration
        $component->callAction(
            TestAction::make('createOption')->schemaComponent('main_department_id'),
            [
                'name' => 'قسم الموارد البشرية',
            ]
        );

        $main = Department::query()->where('name', 'قسم الموارد البشرية')->firstOrFail();
        $this->assertSame($admin->id, $main->parent_id);
        $this->assertTrue($main->is_global);
        $this->assertNull($main->company_id);
        $this->assertStringStartsWith('DEP2-', $main->department_code);

        $component
            ->assertSchemaComponentStateSet('administration_id', $admin->id)
            ->assertSchemaComponentStateSet('main_department_id', $main->id)
            ->assertSchemaComponentStateSet('department_id', null)
            ->assertActionEnabled(TestAction::make('createOption')->schemaComponent('department_id'));

        // 3. Add Sub-Department (Layer 3) under the fixed Main Department
        $component->callAction(
            TestAction::make('createOption')->schemaComponent('department_id'),
            [
                'name' => 'شؤون الموظفين',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $company->id,
            ]
        );

        $sub = Department::query()->where('name', 'شؤون الموظفين')->firstOrFail();
        $this->assertSame($main->id, $sub->parent_id);
        $this->assertFalse($sub->is_global);
        $this->assertSame($company->id, $sub->company_id);
        $this->assertSame([$company->id], $sub->companies()->pluck('companies.id')->all());
        $this->assertStringStartsWith('DEP3-', $sub->department_code);

        $component
            ->assertSchemaComponentStateSet('administration_id', $admin->id)
            ->assertSchemaComponentStateSet('main_department_id', $main->id)
            ->assertSchemaComponentStateSet('department_id', $sub->id)
            ->assertSchemaComponentStateSet('user_name', 'سالم الدوسري')
            ->assertSchemaComponentStateSet('national_id', '1098765432')
            ->assertSee($company->trade_name)
            ->call('create')
            ->assertHasNoFormErrors();

        $employee = Employee::query()->whereHas('details', fn ($q) => $q->where('national_id', '1098765432'))->firstOrFail();
        $this->assertSame($sub->id, $employee->department_id);
        $this->assertSame($company->id, $employee->company_id);
    }

    public function test_sub_department_quick_add_from_administration_requires_layer_2_child_and_shows_path(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $companyA = Company::create(['trade_name' => 'شركة أ', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'شركة ب', 'status' => 'active']);

        $emptyAdmin = Department::create(['name' => 'إدارة بلا أقسام', 'is_global' => true, 'status' => 'active']);
        $admin = Department::create(['name' => 'إدارة الدعم', 'is_global' => true, 'status' => 'active']);
        $main = Department::create([
            'name' => 'التقنية',
            'parent_id' => $admin->id,
            'is_global' => true,
            'status' => 'active',
        ]);

        $this->actingAs($superAdmin);

        // Administration with no Layer 2 main department cannot submit sub-department
        $this->assertFalse(SaudiEmployeeDepartmentQuickAddService::canSubmitQuickSubDepartment($emptyAdmin->id));

        $component = Livewire::test(CreateSaudiEmployee::class)
            ->fillForm(['administration_id' => $emptyAdmin->id])
            ->mountAction(TestAction::make('createOption')->schemaComponent('department_id'))
            ->assertActionMounted(TestAction::make('createOption')->schemaComponent('department_id'))
            ->assertSchemaComponentVisible('sub_department_no_main_children', 'mountedActionSchema0');

        $mountedAction = $component->instance()->getMountedAction();
        $this->assertNotNull($mountedAction);
        $this->assertNull($mountedAction->getModalSubmitAction());
        $this->assertStringContainsString(
            __('employees.role_access.quick_add_sub_no_main_children'),
            $component->instance()->getSchema('mountedActionSchema0')->toHtml()
        );

        $component->unmountAction();

        try {
            SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment([
                'name' => 'مرفوض',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $companyA->id,
            ], $emptyAdmin->id);
            $this->fail('Should not create sub-department under an administration without main departments.');
        } catch (ValidationException) {
            $this->assertNull(Department::query()->where('name', 'مرفوض')->first());
        }

        // Administration with active Layer 2 allows picking that Layer 2 child and creating shared Layer 3
        $component->fillForm(['administration_id' => $admin->id])
            ->callAction(
                TestAction::make('createOption')->schemaComponent('department_id'),
                [
                    'parent_id' => $main->id,
                    'name' => 'الدعم الفني المشترك',
                    'department_scope' => DepartmentScope::SHARED->value,
                    'companies' => [$companyA->id, $companyB->id],
                ]
            );

        $sharedSub = Department::query()->where('name', 'الدعم الفني المشترك')->firstOrFail();
        $this->assertSame($main->id, $sharedSub->parent_id);
        $this->assertTrue($sharedSub->is_global);
        $this->assertEqualsCanonicalizing(
            [$companyA->id, $companyB->id],
            $sharedSub->companies()->pluck('companies.id')->all()
        );

        $component
            ->assertSchemaComponentStateSet('administration_id', $admin->id)
            ->assertSchemaComponentStateSet('department_id', $sharedSub->id);

        $options = SaudiEmployeeRoleAccessService::getSubDepartmentOptions($admin->id);
        $this->assertSame('التقنية / الدعم الفني المشترك', $options[$sharedSub->id]);
    }

    public function test_quick_add_works_in_edit_saudi_employee_and_preserves_changes(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'شركة التعديل', 'status' => 'active']);
        $admin = Department::create(['name' => 'الإدارة العليا', 'is_global' => true, 'status' => 'active']);
        $main = Department::create(['name' => 'المالية', 'parent_id' => $admin->id, 'is_global' => true, 'status' => 'active']);
        $oldSub = Department::create([
            'name' => 'المراجعة',
            'parent_id' => $main->id,
            'company_id' => $company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $oldSub->companies()->sync([$company->id]);

        $employeeUser = User::factory()->create([
            'name' => 'خالد الحربي',
            'phone' => '0559988776',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'company_id' => $company->id,
            'department_id' => $oldSub->id,
            'basic_salary' => 5000,
            'status' => 'active',
        ]);
        EmployeeDetail::create([
            'employee_id' => $employee->id,
            'nationality' => 'saudi',
            'national_id' => '1022334455',
        ]);

        $this->actingAs($superAdmin);

        Livewire::test(EditSaudiEmployee::class, ['record' => $employee->id])
            ->assertSchemaComponentStateSet('administration_id', $admin->id)
            ->assertSchemaComponentStateSet('main_department_id', $main->id)
            ->assertSchemaComponentStateSet('department_id', $oldSub->id)
            ->fillForm(['user_name' => 'خالد الحربي المعدل'])
            ->callAction(
                TestAction::make('createOption')->schemaComponent('department_id'),
                [
                    'name' => 'الخزينة',
                    'department_scope' => DepartmentScope::SINGLE->value,
                    'company_id' => $company->id,
                ]
            )
            ->assertSchemaComponentStateSet('user_name', 'خالد الحربي المعدل')
            ->call('save')
            ->assertHasNoFormErrors();

        $newSub = Department::query()->where('name', 'الخزينة')->firstOrFail();
        $this->assertSame($main->id, $newSub->parent_id);
        $this->assertSame($newSub->id, $employee->fresh()->department_id);
        $this->assertSame('خالد الحربي المعدل', $employeeUser->fresh()->name);
    }

    public function test_layer_3_authorized_staff_can_create_sub_department_only_for_authorized_companies(): void
    {
        $companyA = Company::create(['trade_name' => 'شركة أ', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'شركة ب', 'status' => 'active']);
        $companyC = Company::create(['trade_name' => 'شركة غير مصرح بها', 'status' => 'active']);

        $admin = Department::create(['name' => 'إدارة المجموعة', 'is_global' => true, 'status' => 'active']);
        $main = Department::create(['name' => 'العمليات', 'parent_id' => $admin->id, 'is_global' => true, 'status' => 'active']);
        $staffSharedDept = Department::create(['name' => 'الإدارة المشتركة', 'parent_id' => $main->id, 'is_global' => true, 'status' => 'active']);
        $staffSharedDept->companies()->sync([$companyA->id, $companyB->id]);

        $staffUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $staffUser->givePermissionTo([
            'view_any_saudi_employee',
            'create_saudi_employee',
            'update_admin',
            'create_department',
        ]);
        $staffEmployee = Employee::create([
            'user_id' => $staffUser->id,
            'company_id' => $companyA->id,
            'department_id' => $staffSharedDept->id,
            'status' => 'active',
        ]);

        $this->actingAs($staffUser);

        $this->assertFalse(SaudiEmployeeDepartmentQuickAddService::canQuickCreateMainDepartment());
        $this->assertTrue(SaudiEmployeeDepartmentQuickAddService::canQuickCreateSubDepartment());

        Livewire::test(CreateSaudiEmployee::class)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('administration_id'))
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('main_department_id'))
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('department_id'))
            ->fillForm(['main_department_id' => $main->id])
            ->callAction(
                TestAction::make('createOption')->schemaComponent('department_id'),
                [
                    'name' => 'قسم التشغيل الميداني',
                    'department_scope' => DepartmentScope::SHARED->value,
                    'companies' => [$companyA->id, $companyB->id],
                ]
            );

        $created = Department::query()->where('name', 'قسم التشغيل الميداني')->firstOrFail();
        $this->assertSame($main->id, $created->parent_id);
        $this->assertEqualsCanonicalizing(
            [$companyA->id, $companyB->id],
            $created->companies()->pluck('companies.id')->all()
        );

        // Unauthorized company must be rejected
        try {
            SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment([
                'name' => 'قسم متجاوز',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $companyC->id,
            ], $main->id);
            $this->fail('Unauthorized company should fail.');
        } catch (AuthorizationException) {
            $this->assertNull(Department::query()->where('name', 'قسم متجاوز')->first());
        }

        // Main department creation by non-super-admin must be rejected
        try {
            SaudiEmployeeDepartmentQuickAddService::quickCreateMainDepartment([
                'creation_type' => 'administration',
                'name' => 'إدارة غير مصرح بها',
            ]);
            $this->fail('Non-super-admin should not create main department.');
        } catch (AuthorizationException) {
            $this->assertNull(Department::query()->where('name', 'إدارة غير مصرح بها')->first());
        }

        $this->assertNotNull($staffEmployee);
    }

    public function test_locked_user_and_user_without_authorized_companies_cannot_quick_add(): void
    {
        $company = Company::create(['trade_name' => 'شركة', 'status' => 'active']);
        $admin = Department::create(['name' => 'إدارة', 'is_global' => true, 'status' => 'active']);
        $main = Department::create(['name' => 'رئيسي', 'parent_id' => $admin->id, 'is_global' => true, 'status' => 'active']);

        $lockedUser = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        $lockedUser->givePermissionTo(['view_any_saudi_employee', 'create_saudi_employee', 'create_department']);

        $this->actingAs($lockedUser);
        $this->assertFalse(SaudiEmployeeDepartmentQuickAddService::canQuickCreateMainDepartment());
        $this->assertFalse(SaudiEmployeeDepartmentQuickAddService::canQuickCreateSubDepartment());

        Livewire::test(CreateSaudiEmployee::class)
            ->assertActionDoesNotExist(TestAction::make('createOption')->schemaComponent('administration_id'))
            ->assertActionDoesNotExist(TestAction::make('createOption')->schemaComponent('main_department_id'))
            ->assertActionDoesNotExist(TestAction::make('createOption')->schemaComponent('department_id'));

        $noCompaniesStaff = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        $noCompaniesStaff->givePermissionTo([
            'view_any_saudi_employee',
            'create_saudi_employee',
            'update_admin',
            'create_department',
        ]);

        $this->actingAs($noCompaniesStaff);
        $this->assertFalse(SaudiEmployeeDepartmentQuickAddService::canQuickCreateSubDepartment());

        Livewire::test(CreateSaudiEmployee::class)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('administration_id'))
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('main_department_id'))
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('department_id'));

        try {
            SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment([
                'name' => 'بلا شركات',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $company->id,
            ], $main->id);
            $this->fail('Staff without authorized companies should be rejected.');
        } catch (AuthorizationException) {
            $this->assertNull(Department::query()->where('name', 'بلا شركات')->first());
        }
    }

    public function test_rejects_invalid_or_out_of_context_parent_and_canceling_preserves_inputs(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'شركة', 'status' => 'active']);
        $adminA = Department::create(['name' => 'إدارة أ', 'is_global' => true, 'status' => 'active']);
        $adminB = Department::create(['name' => 'إدارة ب', 'is_global' => true, 'status' => 'active']);
        $mainA = Department::create(['name' => 'رئيسي أ', 'parent_id' => $adminA->id, 'is_global' => true, 'status' => 'active']);
        $mainB = Department::create(['name' => 'رئيسي ب', 'parent_id' => $adminB->id, 'is_global' => true, 'status' => 'active']);
        $inactiveMain = Department::create(['name' => 'رئيسي معطل', 'parent_id' => $adminA->id, 'is_global' => true, 'status' => 'inactive']);
        $subA = Department::create([
            'name' => 'فرعي أ',
            'parent_id' => $mainA->id,
            'company_id' => $company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $subA->companies()->sync([$company->id]);

        $this->actingAs($superAdmin);

        $beforeCount = Department::query()->count();

        // Null main department
        $this->assertThrowsValidation(
            fn () => SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment([
                'name' => 'مرفوض 1',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $company->id,
            ], null)
        );

        // Tampered parent_id different from fixed Layer 2 main department
        $this->assertThrowsValidation(
            fn () => SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment([
                'parent_id' => $mainB->id,
                'name' => 'مرفوض 2',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $company->id,
            ], $mainA->id)
        );

        // Layer 2 belonging to a different administration when adminA is selected
        $this->assertThrowsValidation(
            fn () => SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment([
                'parent_id' => $mainB->id,
                'name' => 'مرفوض 3',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $company->id,
            ], $adminA->id)
        );

        // Inactive Layer 2 under adminA
        $this->assertThrowsValidation(
            fn () => SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment([
                'parent_id' => $inactiveMain->id,
                'name' => 'مرفوض 4',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $company->id,
            ], $adminA->id)
        );

        // Layer 3 selected as context
        $this->assertThrowsValidation(
            fn () => SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment([
                'name' => 'مرفوض 5',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $company->id,
            ], $subA->id)
        );

        // Main department creation targeting Layer 2 parent (would create Layer 3 without company)
        $this->assertThrowsValidation(
            fn () => SaudiEmployeeDepartmentQuickAddService::quickCreateMainDepartment([
                'creation_type' => 'main',
                'parent_id' => $mainA->id,
                'name' => 'مرفوض 6',
            ]),
            'parent_id',
            __('organization.departments.hierarchy.errors.max_depth_exceeded'),
        );

        // Main department creation targeting deactivated Layer 1 administration shows clear unavailable message
        $inactiveAdmin = Department::create(['name' => 'إدارة معطلة', 'is_global' => true, 'status' => 'inactive']);
        $legacyLocalRoot = Department::create([
            'name' => 'قسم قديم غير مصنف',
            'company_id' => $company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $legacyLocalRoot->companies()->sync([$company->id]);

        $adminOptions = SaudiEmployeeDepartmentQuickAddService::getAdministrationOptions();
        $this->assertArrayHasKey($adminA->id, $adminOptions);
        $this->assertArrayHasKey($adminB->id, $adminOptions);
        $this->assertArrayNotHasKey($mainA->id, $adminOptions);
        $this->assertArrayNotHasKey($subA->id, $adminOptions);
        $this->assertArrayNotHasKey($inactiveAdmin->id, $adminOptions);
        $this->assertArrayNotHasKey($legacyLocalRoot->id, $adminOptions);

        $beforeCount = Department::query()->count();
        $this->assertThrowsValidation(
            fn () => SaudiEmployeeDepartmentQuickAddService::quickCreateMainDepartment([
                'creation_type' => 'main',
                'parent_id' => $inactiveAdmin->id,
                'name' => 'مرفوض 7',
            ]),
            'parent_id',
            __('employees.role_access.quick_add_main_parent_unavailable'),
        );
        $this->assertThrowsValidation(
            fn () => SaudiEmployeeDepartmentQuickAddService::quickCreateMainDepartment([
                'creation_type' => 'main',
                'parent_id' => $legacyLocalRoot->id,
                'name' => 'مرفوض 8',
            ]),
            'parent_id',
            __('employees.role_access.quick_add_main_parent_unavailable'),
        );

        // Canceling / unmounting modal keeps outer form state intact
        Livewire::test(CreateSaudiEmployee::class)
            ->fillForm([
                'user_name' => 'أحمد القحطاني',
                'administration_id' => $adminA->id,
                'main_department_id' => $mainA->id,
                'department_id' => $subA->id,
            ])
            ->mountAction(TestAction::make('createOption')->schemaComponent('department_id'))
            ->unmountAction()
            ->assertSchemaComponentStateSet('user_name', 'أحمد القحطاني')
            ->assertSchemaComponentStateSet('administration_id', $adminA->id)
            ->assertSchemaComponentStateSet('main_department_id', $mainA->id)
            ->assertSchemaComponentStateSet('department_id', $subA->id);

        $this->assertSame($beforeCount, Department::query()->count());
    }

    public function test_legacy_parent_company_restriction_filters_quick_add_company_options_and_default_selection(): void
    {
        $companyA = Company::create(['trade_name' => 'شركة أ', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'شركة ب', 'status' => 'active']);

        $admin = Department::create(['name' => 'إدارة المجموعة', 'is_global' => true, 'status' => 'active']);
        $legacyRestrictedMain = Department::withoutEvents(function () use ($admin, $companyA): Department {
            return Department::create([
                'name' => 'قسم رئيسي مقيد بشركة أ',
                'parent_id' => $admin->id,
                'company_id' => $companyA->id,
                'is_global' => false,
                'status' => 'active',
                'department_code' => 'DEP2-0099',
            ]);
        });
        $legacyRestrictedMain->companies()->sync([$companyA->id]);

        $staffMain = Department::create(['name' => 'قسم عام للموظف', 'parent_id' => $admin->id, 'is_global' => true, 'status' => 'active']);
        $staffSharedDept = Department::create(['name' => 'نطاق الموظف', 'parent_id' => $staffMain->id, 'is_global' => true, 'status' => 'active']);
        $staffSharedDept->companies()->sync([$companyA->id, $companyB->id]);

        $staffUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $staffUser->givePermissionTo([
            'view_any_saudi_employee',
            'create_saudi_employee',
            'update_admin',
            'create_department',
        ]);
        Employee::create([
            'user_id' => $staffUser->id,
            'company_id' => $companyB->id,
            'department_id' => $staffSharedDept->id,
            'status' => 'active',
        ]);

        $this->actingAs($staffUser);

        $options = SaudiEmployeeDepartmentQuickAddService::getAuthorizedCompanyOptions($legacyRestrictedMain->id);
        $this->assertSame([$companyA->id => 'شركة أ'], $options);
        $this->assertSame(
            $companyA->id,
            SaudiEmployeeDepartmentQuickAddService::resolveDefaultCompanyIdForQuickDepartment($companyB->id, $legacyRestrictedMain->id)
        );

        $component = Livewire::test(CreateSaudiEmployee::class)
            ->fillForm([
                'company_id' => $companyB->id,
                'main_department_id' => $legacyRestrictedMain->id,
            ])
            ->mountAction(TestAction::make('createOption')->schemaComponent('department_id'))
            ->assertActionMounted(TestAction::make('createOption')->schemaComponent('department_id'));

        $modalSchema = $component->instance()->getSchema('mountedActionSchema0');
        $modalCompanyField = $modalSchema->getComponent('company_id');
        $this->assertNotNull($modalCompanyField);
        $this->assertSame([$companyA->id => 'شركة أ'], $modalCompanyField->getOptions());
        $this->assertSame($companyA->id, $modalCompanyField->getState());
        $component->unmountAction();

        // Attempting to force company B under legacyRestrictedMain must be rejected
        $this->assertThrowsValidation(
            fn () => SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment([
                'name' => 'فرعي خارج نطاق الأب',
                'department_scope' => DepartmentScope::SINGLE->value,
                'company_id' => $companyB->id,
            ], $legacyRestrictedMain->id),
            'parent_id',
            __('organization.departments.hierarchy.errors.companies_outside_parent'),
        );
    }

    public function test_sub_department_field_only_lists_layer_3_options_matching_selected_hierarchy(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $company = Company::create(['trade_name' => 'شركة الاختبار', 'status' => 'active']);

        $adminA = Department::create(['name' => 'إدارة أ', 'is_global' => true, 'status' => 'active']);
        $adminB = Department::create(['name' => 'إدارة ب', 'is_global' => true, 'status' => 'active']);

        $mainWithSub = Department::create(['name' => 'رئيسي بفروع', 'parent_id' => $adminA->id, 'is_global' => true, 'status' => 'active']);
        $emptyMain = Department::create(['name' => 'رئيسي بلا فروع', 'parent_id' => $adminA->id, 'is_global' => true, 'status' => 'active']);
        $mainUnderB = Department::create(['name' => 'رئيسي ب', 'parent_id' => $adminB->id, 'is_global' => true, 'status' => 'active']);

        $subA = Department::create([
            'name' => 'فرعي أ',
            'parent_id' => $mainWithSub->id,
            'company_id' => $company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $subA->companies()->sync([$company->id]);

        $subB = Department::create([
            'name' => 'فرعي ب',
            'parent_id' => $mainUnderB->id,
            'company_id' => $company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $subB->companies()->sync([$company->id]);

        $this->actingAs($superAdmin);

        $component = Livewire::test(CreateSaudiEmployee::class);
        $getSubOptions = fn (): array => $component->instance()->getSchema('form')->getComponent('department_id')->getOptions();

        // 1. No administration or main department selected -> only Layer 3 options across hierarchy
        $this->assertSame([
            $subA->id => 'إدارة أ / رئيسي بفروع / فرعي أ',
            $subB->id => 'إدارة ب / رئيسي ب / فرعي ب',
        ], $getSubOptions());

        // 2. Administration selected without main department -> only Layer 3 options under that administration
        $component->fillForm(['administration_id' => $adminA->id]);
        $this->assertSame([
            $subA->id => 'رئيسي بفروع / فرعي أ',
        ], $getSubOptions());

        // 3. Main department without sub-departments -> empty options (never returns itself)
        $component->fillForm(['main_department_id' => $emptyMain->id]);
        $this->assertSame([], $getSubOptions());

        // 4. Main department with sub-department -> only its Layer 3 children
        $component->fillForm(['main_department_id' => $mainWithSub->id]);
        $this->assertSame([
            $subA->id => 'فرعي أ',
        ], $getSubOptions());
    }

    private function assertThrowsValidation(callable $callback, ?string $expectedKey = null, ?string $expectedMessage = null): void
    {
        try {
            $callback();
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            if ($expectedKey !== null) {
                $this->assertArrayHasKey($expectedKey, $exception->errors());
                if ($expectedMessage !== null) {
                    $this->assertSame($expectedMessage, $exception->errors()[$expectedKey][0] ?? null);
                }
            }
            $this->assertTrue(true);
        }
    }
}
