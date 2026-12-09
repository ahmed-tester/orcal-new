<?php

namespace Tests\Feature;

use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\InvoiceTypes\InvoiceTypeResource;
use App\Filament\Resources\InvoiceTypes\Pages\CreateInvoiceType;
use App\Filament\Resources\InvoiceTypes\Pages\EditInvoiceType;
use App\Filament\Resources\InvoiceTypes\Pages\ListInvoiceTypes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\InvoiceType;
use App\Models\User;
use App\Services\Invoices\InvoiceTypeService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InvoiceTypeQuickManageTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    public function createApplication()
    {
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = ':memory:';
        $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_SERVER['DB_DATABASE'] = ':memory:';

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        InvoiceTypeService::clearCache();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->companyA = Company::create([
            'trade_name' => 'شركة أ',
            'status' => 'active',
        ]);

        $this->companyB = Company::create([
            'trade_name' => 'شركة ب',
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

    public function test_invoice_type_resource_is_hidden_from_sidebar_and_list_invoices_has_top_nav_button(): void
    {
        $this->assertFalse(InvoiceTypeResource::shouldRegisterNavigation());
        $this->assertSame(['index', 'create', 'edit'], array_keys(InvoiceTypeResource::getPages()));

        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $this->assertFalse(InvoiceTypeResource::shouldRegisterNavigation());

        Livewire::test(ListInvoices::class)
            ->assertActionVisible('navInvoiceTypes')
            ->assertActionHasUrl('navInvoiceTypes', InvoiceTypeResource::getUrl('index'));
    }

    public function test_catalog_respects_company_scope_and_keeps_global_types_read_only_for_staff(): void
    {
        $branch = Branch::create(['name' => 'Branch A', 'company_id' => $this->companyA->id]);
        $staff = $this->createStaffForCompany($this->companyA, [
            'view_any_invoice_type', 'create_invoice_type', 'update_invoice_type', 'delete_invoice_type',
        ]);
        $staff->employee()->update(['branch_id' => $branch->id]);
        $this->actingAs($staff);
        $this->assertFalse($staff->canAccessAllBranches());

        $global = InvoiceType::create(['name' => 'Global type', 'status' => 'active']);
        $foreign = InvoiceType::create(['name' => 'Other company type', 'status' => 'active', 'company_id' => $this->companyB->id]);

        Livewire::test(CreateInvoiceType::class)
            ->fillForm(['name' => 'Company type', 'company_id' => null])
            ->call('create')
            ->assertHasFormErrors(['company_id' => 'required'])
            ->fillForm(['company_id' => $this->companyA->id])
            ->call('create')
            ->assertHasNoFormErrors();

        $own = InvoiceType::where('name', 'Company type')->firstOrFail();
        $this->assertSame($this->companyA->id, (int) $own->company_id);
        $this->assertFalse(InvoiceTypeResource::canEdit($global));
        $this->assertFalse(InvoiceTypeResource::canEdit($foreign));

        Livewire::test(ListInvoiceTypes::class)
            ->assertCanSeeTableRecords([$own, $global])
            ->assertCanNotSeeTableRecords([$foreign]);

        Livewire::test(EditInvoiceType::class, ['record' => $own->id])
            ->fillForm(['name' => 'Updated company type'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Updated company type', $own->fresh()->name);
        $this->assertSame('Global type', $global->fresh()->name);
    }

    public function test_super_admin_can_quick_create_and_edit_company_and_global_invoice_types(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $component = Livewire::test(CreateInvoice::class)
            ->fillForm([
                'company_id' => $this->companyA->id,
                'issue_date' => '2026-12-01',
                'notes' => 'ملاحظة الفاتورة',
            ])
            ->mountAction(TestAction::make('createOption')->schemaComponent('invoice_type_id'))
            ->setActionData([
                'company_id' => $this->companyA->id,
                'name' => 'فواتير استشارات',
                'code' => 'CONS',
                'status' => GeneralStatus::ACTIVE->value,
                'description' => 'خدمات استشارية',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $companyType = InvoiceType::where('name', 'فواتير استشارات')->first();
        $this->assertNotNull($companyType);
        $this->assertSame($this->companyA->id, (int) $companyType->company_id);

        $component
            ->assertSet('data.invoice_type_id', $companyType->id)
            ->assertSet('data.notes', 'ملاحظة الفاتورة')
            ->mountAction(TestAction::make('edit_invoice_type')->schemaComponent('invoice_type_id'))
            ->setActionData([
                'company_id' => $this->companyA->id,
                'name' => 'فواتير استشارات محدثة',
                'code' => 'CONS-2',
                'status' => GeneralStatus::ACTIVE->value,
                'description' => 'وصف محدث',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.invoice_type_id', $companyType->id)
            ->mountAction(TestAction::make('createOption')->schemaComponent('invoice_type_id'))
            ->setActionData([
                'company_id' => null,
                'name' => 'نوع عام للكل',
                'code' => 'GLOBAL',
                'status' => GeneralStatus::ACTIVE->value,
                'description' => '',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $globalType = InvoiceType::where('name', 'نوع عام للكل')->first();
        $this->assertNotNull($globalType);
        $this->assertNull($globalType->company_id);

        $component->assertSet('data.invoice_type_id', $globalType->id);
    }

    public function test_non_super_admin_can_select_global_type_but_cannot_edit_or_create_global_or_other_company_type(): void
    {
        $globalType = InvoiceType::create([
            'company_id' => null,
            'name' => 'نوع عام',
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $companyAType = InvoiceType::create([
            'company_id' => $this->companyA->id,
            'name' => 'نوع شركة أ',
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $companyBType = InvoiceType::create([
            'company_id' => $this->companyB->id,
            'name' => 'نوع شركة ب',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $staff = $this->createStaffForCompany($this->companyA, [
            'view_any_invoice',
            'create_invoice',
            'create_invoice_type',
            'update_invoice_type',
        ]);
        $this->actingAs($staff);

        Livewire::test(CreateInvoice::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.invoice_type_id', $globalType->id)
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('invoice_type_id'))
            ->assertActionHidden(TestAction::make('edit_invoice_type')->schemaComponent('invoice_type_id'))
            ->set('data.invoice_type_id', $companyAType->id)
            ->assertActionVisible(TestAction::make('edit_invoice_type')->schemaComponent('invoice_type_id'));

        try {
            InvoiceTypeService::create([
                'company_id' => null,
                'name' => 'محاولة عام',
                'status' => GeneralStatus::ACTIVE->value,
            ]);
            $this->fail('Expected non-super-admin global create to be rejected.');
        } catch (AuthorizationException) {
            $this->assertFalse(InvoiceType::where('name', 'محاولة عام')->exists());
        }

        try {
            InvoiceTypeService::update($globalType, ['name' => 'تعديل غير مصرح']);
            $this->fail('Expected non-super-admin global update to be rejected.');
        } catch (AuthorizationException) {
            $this->assertSame('نوع عام', $globalType->fresh()->name);
        }

        try {
            InvoiceTypeService::create([
                'company_id' => $this->companyB->id,
                'name' => 'نوع شركة غير مصرحة',
                'status' => GeneralStatus::ACTIVE->value,
            ]);
            $this->fail('Expected out-of-scope company create to be rejected.');
        } catch (AuthorizationException) {
            $this->assertFalse(InvoiceType::where('name', 'نوع شركة غير مصرحة')->exists());
        }

        Livewire::test(CreateInvoice::class)
            ->fillForm([
                'company_id' => $this->companyA->id,
                'invoice_type_id' => $companyBType->id,
                'issue_date' => '2026-12-01',
            ])
            ->call('create')
            ->assertHasFormErrors(['invoice_type_id']);
    }

    public function test_changing_company_clears_invoice_type_and_disabling_type_clears_on_create(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $typeA = InvoiceType::create([
            'company_id' => $this->companyA->id,
            'name' => 'نوع أ',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        Livewire::test(CreateInvoice::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.invoice_type_id', $typeA->id)
            ->set('data.company_id', $this->companyB->id)
            ->assertSet('data.invoice_type_id', null);

        Livewire::test(CreateInvoice::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.invoice_type_id', $typeA->id)
            ->mountAction(TestAction::make('edit_invoice_type')->schemaComponent('invoice_type_id'))
            ->setActionData([
                'company_id' => $this->companyA->id,
                'name' => 'نوع أ معطل',
                'code' => '',
                'status' => GeneralStatus::INACTIVE->value,
                'description' => '',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.invoice_type_id', null);

        $this->assertSame(GeneralStatus::INACTIVE, $typeA->fresh()->status);
    }

    public function test_existing_invoice_retains_saved_inactive_type_on_edit_and_field_stays_optional(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $inactiveType = InvoiceType::create([
            'company_id' => $this->companyA->id,
            'name' => 'نوع مؤرشف',
            'status' => GeneralStatus::INACTIVE->value,
        ]);

        $invoice = Invoice::create([
            'company_id' => $this->companyA->id,
            'invoice_type_id' => $inactiveType->id,
            'issue_date' => '2026-11-01',
            'total_amount' => 100,
            'paid_amount' => 0,
            'remaining_amount' => 100,
            'status' => 'active',
            'notes' => 'فاتورة قديمة',
        ]);

        Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
            ->assertSet('data.invoice_type_id', $inactiveType->id)
            ->fillForm([
                'notes' => 'فاتورة قديمة محدثة',
                'invoice_type_id' => $inactiveType->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $invoice->refresh();
        $this->assertSame($inactiveType->id, (int) $invoice->invoice_type_id);
        $this->assertSame('فاتورة قديمة محدثة', $invoice->notes);

        $optionsForNew = InvoiceTypeService::optionsForCompany($this->companyA->id);
        $this->assertArrayNotHasKey($inactiveType->id, $optionsForNew);

        $this->assertTrue(InvoiceTypeService::isValidSelectionForInvoice(null, $this->companyA->id));
    }

    public function test_unauthorized_user_cannot_see_or_execute_invoice_type_quick_actions(): void
    {
        $typeA = InvoiceType::create([
            'company_id' => $this->companyA->id,
            'name' => 'نوع أ',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $staff = $this->createStaffForCompany($this->companyA, [
            'view_any_invoice',
            'create_invoice',
        ]);
        $this->actingAs($staff);

        Livewire::test(CreateInvoice::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.invoice_type_id', $typeA->id)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('invoice_type_id'))
            ->assertActionHidden(TestAction::make('edit_invoice_type')->schemaComponent('invoice_type_id'));

        try {
            InvoiceTypeService::create([
                'company_id' => $this->companyA->id,
                'name' => 'غير مصرح',
            ]);
            $this->fail('Expected create to throw AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertFalse(InvoiceType::where('name', 'غير مصرح')->exists());
        }

        $this->expectException(AuthorizationException::class);
        InvoiceTypeService::update($typeA, ['name' => 'تعديل غير مصرح']);
    }

    public function test_cannot_change_invoice_type_company_when_existing_invoices_would_become_incompatible(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $typeA = InvoiceType::create([
            'company_id' => $this->companyA->id,
            'name' => 'نوع شركة أ',
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        Invoice::create([
            'company_id' => $this->companyA->id,
            'invoice_type_id' => $typeA->id,
            'issue_date' => '2026-11-15',
            'total_amount' => 250,
            'paid_amount' => 0,
            'remaining_amount' => 250,
            'status' => 'active',
        ]);

        try {
            InvoiceTypeService::update($typeA, ['company_id' => $this->companyB->id]);
            $this->fail('Expected incompatible company move to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
            $this->assertSame($this->companyA->id, (int) $typeA->fresh()->company_id);
        }

        $this->assertThrows(
            fn () => $typeA->fresh()->update(['company_id' => $this->companyB->id]),
            ValidationException::class,
        );
        $this->assertSame($this->companyA->id, (int) $typeA->fresh()->company_id);

        // Widening to global (null) remains compatible with existing Company A invoices.
        InvoiceTypeService::update($typeA, ['company_id' => null]);
        $this->assertNull($typeA->fresh()->company_id);

        // Narrowing from global to Company B conflicts with the Company A invoice.
        try {
            InvoiceTypeService::update($typeA->fresh(), ['company_id' => $this->companyB->id]);
            $this->fail('Expected incompatible narrowing to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
            $this->assertNull($typeA->fresh()->company_id);
        }

        // Narrowing back to Company A is compatible with Company A's invoice.
        InvoiceTypeService::update($typeA->fresh(), ['company_id' => $this->companyA->id]);
        $this->assertSame($this->companyA->id, (int) $typeA->fresh()->company_id);
    }

    public function test_quick_type_writes_require_permission_on_the_hosting_invoice(): void
    {
        $staff = $this->createStaffForCompany($this->companyA, [
            'view_any_invoice',
            'create_invoice_type',
            'update_invoice_type',
        ]);
        $this->actingAs($staff);

        $type = InvoiceType::create([
            'company_id' => $this->companyA->id,
            'name' => 'نوع قائم',
            'status' => GeneralStatus::ACTIVE->value,
        ]);
        $invoice = Invoice::create([
            'company_id' => $this->companyA->id,
            'invoice_type_id' => $type->id,
            'issue_date' => '2026-12-01',
        ]);

        $this->assertThrows(fn () => InvoiceTypeService::create([
            'company_id' => $this->companyA->id,
            'name' => 'نوع غير مصرح',
        ]), AuthorizationException::class);
        $this->assertThrows(
            fn () => InvoiceTypeService::update($type, ['name' => 'تعديل غير مصرح'], $invoice),
            AuthorizationException::class,
        );

        $staff->givePermissionTo(Permission::findOrCreate('update_invoice', 'web'));

        Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
            ->mountAction(TestAction::make('edit_invoice_type')->schemaComponent('invoice_type_id'))
            ->setActionData(['name' => 'نوع محدث'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('نوع محدث', $type->fresh()->name);
    }

    public function test_suspended_general_status_is_preserved_on_quick_create_and_edit(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        Livewire::test(CreateInvoice::class)
            ->set('data.company_id', $this->companyA->id)
            ->mountAction(TestAction::make('createOption')->schemaComponent('invoice_type_id'))
            ->setActionData([
                'company_id' => $this->companyA->id,
                'name' => 'نوع موقوف',
                'code' => 'SUSP',
                'status' => GeneralStatus::SUSPENDED->value,
                'description' => '',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.invoice_type_id', null);

        $suspendedType = InvoiceType::where('name', 'نوع موقوف')->first();
        $this->assertNotNull($suspendedType);
        $this->assertSame(GeneralStatus::SUSPENDED, $suspendedType->status);

        InvoiceTypeService::update($suspendedType, ['name' => 'نوع موقوف محدث']);
        $suspendedType->refresh();
        $this->assertSame('نوع موقوف محدث', $suspendedType->name);
        $this->assertSame(GeneralStatus::SUSPENDED, $suspendedType->status);
    }
}
