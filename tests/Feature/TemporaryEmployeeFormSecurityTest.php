<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Filament\Resources\TemporaryEmployees\Pages\CreateTemporaryEmployee;
use App\Filament\Resources\TemporaryEmployees\Pages\EditTemporaryEmployee;
use App\Filament\Resources\TemporaryEmployees\Schemas\TemporaryEmployeeForm;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class TemporaryEmployeeFormSecurityTest extends TestCase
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
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->companyA = Company::create(['trade_name' => 'Company A', 'status' => 'active']);
        $this->companyB = Company::create(['trade_name' => 'Company B', 'status' => 'active']);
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

    public function test_authorized_queries_isolate_owners_and_saudi_employees_by_company(): void
    {
        $ownerUserA = User::factory()->create(['user_type' => UserType::OWNER, 'status' => 'active']);
        $ownerUserB = User::factory()->create(['user_type' => UserType::OWNER, 'status' => 'active']);
        $ownerA = Owner::create(['user_id' => $ownerUserA->id, 'company_id' => $this->companyA->id, 'national_id' => '1011111111', 'status' => 'active']);
        $ownerB = Owner::create(['user_id' => $ownerUserB->id, 'company_id' => $this->companyB->id, 'national_id' => '1022222222', 'status' => 'active']);

        $saudiUserA = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        $saudiUserB = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        $saudiA = Employee::create(['user_id' => $saudiUserA->id, 'company_id' => $this->companyA->id, 'status' => 'active']);
        $saudiB = Employee::create(['user_id' => $saudiUserB->id, 'company_id' => $this->companyB->id, 'status' => 'active']);

        $staffA = $this->createStaffForCompany($this->companyA, ['view_any_temporary_employee', 'create_temporary_employee']);
        $this->actingAs($staffA);

        $ownerIds = TemporaryEmployeeForm::authorizedOwnerQuery()->pluck('id')->all();
        $this->assertContains($ownerA->id, $ownerIds);
        $this->assertNotContains($ownerB->id, $ownerIds);

        $saudiIds = TemporaryEmployeeForm::authorizedSaudiEmployeeQuery()->pluck('id')->all();
        $this->assertContains($saudiA->id, $saudiIds);
        $this->assertNotContains($saudiB->id, $saudiIds);

        // Unauthenticated fails closed.
        auth()->logout();
        $this->assertSame([], TemporaryEmployeeForm::authorizedOwnerQuery()->pluck('id')->all());
        $this->assertSame([], TemporaryEmployeeForm::authorizedSaudiEmployeeQuery()->pluck('id')->all());
    }

    public function test_viewing_roles_does_not_permit_changing_roles_or_passwords(): void
    {
        Role::firstOrCreate(['name' => 'Accountant', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);

        $this->assertSame(['Accountant'], TemporaryEmployeeForm::sanitizeEditableRoles(['Accountant', 'Super Admin', 'NonExistent']));

        $staff = $this->createStaffForCompany($this->companyA, [
            'view_any_temporary_employee',
            'create_temporary_employee',
            'update_temporary_employee',
            'view_any_role',
        ]);
        $this->actingAs($staff);

        Livewire::test(CreateTemporaryEmployee::class)
            ->assertFormFieldIsDisabled('roles')
            ->assertFormFieldIsDisabled('user_password')
            ->fillForm([
                'user_name' => 'Temp Worker',
                'national_id' => '1098765432',
                'user_phone' => '0551234567',
                'basic_salary' => -100,
                'company_id' => $this->companyA->id,
                'annual_leave_days' => 21,
                'status' => 'active',
            ])
            ->call('create')
            ->assertHasFormErrors(['basic_salary' => 'min']);

        // Registration source is hidden on EditTemporaryEmployee.
        $tempUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
            'phone' => '0551234568',
        ]);
        $tempUser->assignRole('Accountant');

        $tempEmp = Employee::create([
            'user_id' => $tempUser->id,
            'company_id' => $this->companyA->id,
            'employment_type' => 'temporary',
            'status' => 'active',
        ]);

        Livewire::test(EditTemporaryEmployee::class, ['record' => $tempEmp->getRouteKey()])
            ->assertFormFieldIsHidden('registration_source')
            ->assertFormFieldIsDisabled('roles')
            ->assertFormFieldIsDisabled('user_password')
            ->fillForm(['national_id' => '1098765433', 'basic_salary' => 100])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals(100, $tempEmp->fresh()->basic_salary);
        $this->assertSame($tempUser->password, $tempUser->fresh()->password);
        $this->assertSame(['Accountant'], $tempUser->fresh()->getRoleNames()->all());
    }

    public function test_creating_temporary_employee_preserves_the_linked_accounts_super_admin_role(): void
    {
        Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        Role::create(['name' => 'Accountant', 'guard_name' => 'web']);

        $ownerUser = User::factory()->create([
            'user_type' => UserType::OWNER,
            'status' => 'active',
            'phone' => '0551234569',
        ]);
        $ownerUser->assignRole('Super Admin');
        $owner = Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $this->companyA->id,
            'national_id' => '1098765434',
            'status' => 'active',
        ]);

        $this->actingAs($this->createStaffForCompany($this->companyA, [
            'view_any_temporary_employee',
            'create_temporary_employee',
            'update_role',
        ]));

        Livewire::test(CreateTemporaryEmployee::class)
            ->assertFormFieldIsEnabled('roles')
            ->assertFormFieldIsEnabled('user_password')
            ->set('data.registration_source', 'from_owner')
            ->set('data.selected_owner_id', $owner->id)
            ->fillForm(['roles' => ['Accountant']])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('employees', [
            'user_id' => $ownerUser->id,
            'company_id' => $this->companyA->id,
            'employment_type' => 'temporary',
        ]);
        $ownerUser->refresh();
        $this->assertEqualsCanonicalizing(['Super Admin', 'Accountant'], $ownerUser->getRoleNames()->all());
    }
}
