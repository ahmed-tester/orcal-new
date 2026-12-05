<?php

namespace Tests\Feature;

use App\Enums\GeneralStatus;
use App\Enums\InstallmentCategory;
use App\Enums\UserType;
use App\Filament\Resources\Installments\Pages\CreateInstallment;
use App\Filament\Resources\Installments\Pages\EditInstallment;
use App\Filament\Resources\InstallmentTypes\InstallmentTypeResource;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentType;
use App\Models\User;
use App\Services\Installments\InstallmentTypeService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InstallmentTypeQuickManageTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private Employee $employeeA;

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
        InstallmentTypeService::clearCache();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->companyA = Company::create([
            'trade_name' => 'Company A',
            'status' => 'active',
        ]);

        $this->companyB = Company::create([
            'trade_name' => 'Company B',
            'status' => 'active',
        ]);

        $empUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        $this->employeeA = Employee::create([
            'user_id' => $empUser->id,
            'company_id' => $this->companyA->id,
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

    public function test_installment_type_resource_is_hidden_from_sidebar_and_standalone_write_routes_are_disabled(): void
    {
        $this->assertFalse(InstallmentTypeResource::shouldRegisterNavigation());
        $this->assertSame(['index'], array_keys(InstallmentTypeResource::getPages()));
    }

    public function test_options_do_not_fallback_to_other_companies_or_opposite_transaction_categories(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        InstallmentType::create([
            'company_id' => $this->companyB->id,
            'category' => InstallmentCategory::DEBTS->value,
            'name' => 'Company B Debt',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        InstallmentType::create([
            'company_id' => $this->companyA->id,
            'category' => InstallmentCategory::ADVANCES->value,
            'name' => 'Company A Advance',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $options = InstallmentTypeService::optionsForTransaction('installment', $this->companyA->id);
        $this->assertSame([], $options);
    }

    public function test_super_admin_can_quick_create_and_edit_installment_types_and_preserves_form_data(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $component = Livewire::test(CreateInstallment::class)
            ->fillForm([
                'transaction_type' => 'advance',
                'beneficiary_type' => 'internal',
                'company_id' => $this->companyA->id,
                'employee_id' => $this->employeeA->id,
                'total_amount' => 3000,
                'months_count' => 3,
            ])
            ->mountAction(TestAction::make('createOption')->schemaComponent('installment_type_id'))
            ->setActionData([
                'company_id' => $this->companyA->id,
                'category' => InstallmentCategory::ADVANCES->value,
                'name' => 'Personal Advance',
                'status' => GeneralStatus::ACTIVE->value,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $type = InstallmentType::where('name', 'Personal Advance')->first();
        $this->assertNotNull($type);
        $this->assertSame($this->companyA->id, (int) $type->company_id);

        $component
            ->assertSet('data.installment_type_id', $type->id)
            ->assertSet('data.total_amount', 3000)
            ->mountAction(TestAction::make('edit_installment_type')->schemaComponent('installment_type_id'))
            ->setActionData([
                'company_id' => $this->companyA->id,
                'category' => InstallmentCategory::ADVANCES->value,
                'name' => 'Personal Advance Updated',
                'status' => GeneralStatus::ACTIVE->value,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.installment_type_id', $type->id);

        $this->assertSame('Personal Advance Updated', $type->fresh()->name);
    }

    public function test_switching_transaction_type_or_company_clears_incompatible_selection_and_validation_rejects_mismatch(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $advanceType = InstallmentType::create([
            'company_id' => $this->companyA->id,
            'category' => InstallmentCategory::ADVANCES->value,
            'name' => 'Salary Advance',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        Livewire::test(CreateInstallment::class)
            ->set('data.transaction_type', 'advance')
            ->set('data.company_id', $this->companyA->id)
            ->set('data.installment_type_id', $advanceType->id)
            ->set('data.transaction_type', 'installment')
            ->assertSet('data.installment_type_id', null);

        Livewire::test(CreateInstallment::class)
            ->set('data.transaction_type', 'advance')
            ->set('data.company_id', $this->companyA->id)
            ->set('data.installment_type_id', $advanceType->id)
            ->set('data.company_id', $this->companyB->id)
            ->assertSet('data.installment_type_id', null);

        Livewire::test(CreateInstallment::class)
            ->fillForm([
                'transaction_type' => 'installment',
                'beneficiary_type' => 'internal',
                'company_id' => $this->companyA->id,
                'employee_id' => $this->employeeA->id,
                'installment_type_id' => $advanceType->id,
                'total_amount' => 1200,
                'months_count' => 2,
                'installment_date' => '2026-12-01',
            ])
            ->call('create')
            ->assertHasFormErrors(['installment_type_id']);
    }

    public function test_non_super_admin_cannot_manage_global_or_other_company_types_and_unauthorized_user_is_blocked(): void
    {
        $globalType = InstallmentType::create([
            'company_id' => null,
            'category' => InstallmentCategory::OTHERS->value,
            'name' => 'Global Installment',
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $companyAType = InstallmentType::create([
            'company_id' => $this->companyA->id,
            'category' => InstallmentCategory::OTHERS->value,
            'name' => 'Company A Installment',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $staff = $this->createStaffForCompany($this->companyA, [
            'view_any_installment',
            'create_installment',
            'create_installment_type',
            'update_installment_type',
        ]);
        $this->actingAs($staff);

        Livewire::test(CreateInstallment::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.installment_type_id', $globalType->id)
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('installment_type_id'))
            ->assertActionHidden(TestAction::make('edit_installment_type')->schemaComponent('installment_type_id'))
            ->set('data.installment_type_id', $companyAType->id)
            ->assertActionVisible(TestAction::make('edit_installment_type')->schemaComponent('installment_type_id'));

        try {
            InstallmentTypeService::create([
                'company_id' => null,
                'category' => InstallmentCategory::OTHERS->value,
                'name' => 'Unauthorized Global',
            ]);
            $this->fail('Expected non-super-admin global create to throw AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertFalse(InstallmentType::where('name', 'Unauthorized Global')->exists());
        }

        try {
            InstallmentTypeService::update($globalType, ['name' => 'Hacked']);
            $this->fail('Expected non-super-admin global update to throw AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertSame('Global Installment', $globalType->fresh()->name);
        }

        $noTypePermStaff = $this->createStaffForCompany($this->companyA, [
            'view_any_installment',
            'create_installment',
        ]);
        $this->actingAs($noTypePermStaff);

        Livewire::test(CreateInstallment::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.installment_type_id', $companyAType->id)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('installment_type_id'))
            ->assertActionHidden(TestAction::make('edit_installment_type')->schemaComponent('installment_type_id'));

        $this->expectException(AuthorizationException::class);
        InstallmentTypeService::create([
            'company_id' => $this->companyA->id,
            'category' => InstallmentCategory::OTHERS->value,
            'name' => 'Blocked Type',
        ]);
    }

    public function test_company_and_category_change_guards_and_suspended_and_inactive_retention(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $type = InstallmentType::create([
            'company_id' => $this->companyA->id,
            'category' => InstallmentCategory::ADVANCES->value,
            'name' => 'Linked Advance',
            'status' => GeneralStatus::INACTIVE->value,
        ]);

        $installment = Installment::create([
            'transaction_type' => 'advance',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->employeeA->id,
            'installment_type_id' => $type->id,
            'installment_date' => '2026-11-01',
            'total_amount' => 1000,
            'down_payment' => 0,
            'months_count' => 2,
            'monthly_amount' => 500,
            'paid_amount' => 0,
            'remaining_amount' => 1000,
            'status' => 'open',
        ]);

        try {
            InstallmentTypeService::update($type, ['company_id' => $this->companyB->id]);
            $this->fail('Expected conflicting company change to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
        }

        try {
            InstallmentTypeService::update($type, ['category' => InstallmentCategory::DEBTS->value]);
            $this->fail('Expected conflicting category change to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('category', $e->errors());
        }

        // Preserve GeneralStatus::SUSPENDED on quick update.
        InstallmentTypeService::update($type, ['status' => GeneralStatus::SUSPENDED->value]);
        $this->assertSame(GeneralStatus::SUSPENDED, $type->fresh()->status);

        // Existing installment retains saved non-active type on EditInstallment.
        Livewire::test(EditInstallment::class, ['record' => $installment->getRouteKey()])
            ->assertSet('data.installment_type_id', $type->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($type->id, (int) $installment->fresh()->installment_type_id);

        // Model-level updating hook also blocks direct Eloquent conflicting updates.
        try {
            $type->fresh()->update(['company_id' => $this->companyB->id]);
            $this->fail('Expected direct model company update to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
        }

        try {
            $type->fresh()->update(['category' => InstallmentCategory::DEBTS->value]);
            $this->fail('Expected direct model category update to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('category', $e->errors());
        }
    }

    public function test_existing_legacy_mismatched_installment_can_still_be_edited_while_new_mismatch_is_rejected(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        // Simulate a legacy installment in Company A linked to an advance type belonging to Company B.
        $legacyMismatchedType = InstallmentType::create([
            'company_id' => $this->companyB->id,
            'category' => InstallmentCategory::ADVANCES->value,
            'name' => 'Legacy Company B Advance',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $legacyInstallment = Installment::create([
            'transaction_type' => 'installment',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->employeeA->id,
            'installment_type_id' => $legacyMismatchedType->id,
            'installment_date' => '2026-10-01',
            'total_amount' => 1500,
            'down_payment' => 0,
            'months_count' => 3,
            'monthly_amount' => 500,
            'paid_amount' => 0,
            'remaining_amount' => 1500,
            'status' => 'open',
        ]);

        Livewire::test(EditInstallment::class, ['record' => $legacyInstallment->getRouteKey()])
            ->assertSet('data.installment_type_id', $legacyMismatchedType->id)
            ->fillForm([
                'notification_notes' => 'Updated note on legacy installment',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $legacyInstallment->refresh();
        $this->assertSame($legacyMismatchedType->id, (int) $legacyInstallment->installment_type_id);
        $this->assertSame('Updated note on legacy installment', $legacyInstallment->notification_notes);

        // Switching beneficiary_type from internal to external must drop the legacy retention exception.
        Livewire::test(EditInstallment::class, ['record' => $legacyInstallment->getRouteKey()])
            ->fillForm([
                'beneficiary_type' => 'external',
                'external_name' => 'External Party',
                'external_national_id' => '1010101010',
                'external_phone' => '0501234567',
                'installment_type_id' => $legacyMismatchedType->id,
            ])
            ->call('save')
            ->assertHasFormErrors(['installment_type_id']);

        // Creating a new installment with that mismatched type is still blocked.
        $this->assertFalse(
            InstallmentTypeService::isValidSelectionForInstallment(
                $legacyMismatchedType->id,
                'installment',
                $this->companyA->id,
            )
        );
    }
}
