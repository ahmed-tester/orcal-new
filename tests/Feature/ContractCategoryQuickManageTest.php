<?php

namespace Tests\Feature;

use App\Enums\OfferStatus;
use App\Enums\OfferType;
use App\Enums\UserType;
use App\Filament\Resources\ContractCategories\ContractCategoryResource;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Filament\Resources\Offers\Pages\EditOffer;
use App\Models\Company;
use App\Models\ContractCategory;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Offer;
use App\Models\User;
use App\Services\Offers\ContractCategoryService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ContractCategoryQuickManageTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private Customer $customer;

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
        ContractCategoryService::clearCache();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->companyA = Company::create([
            'trade_name' => 'Company A',
            'status' => 'active',
        ]);

        $this->companyB = Company::create([
            'trade_name' => 'Company B',
            'status' => 'active',
        ]);

        $this->customer = Customer::create([
            'name' => 'Test Customer',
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

    public function test_contract_category_resource_is_hidden_from_sidebar_and_standalone_write_routes_are_disabled(): void
    {
        $this->assertFalse(ContractCategoryResource::shouldRegisterNavigation());
        $this->assertSame(['index'], array_keys(ContractCategoryResource::getPages()));
    }

    public function test_super_admin_can_quick_create_and_edit_contract_category_without_overwriting_saved_offer_terms(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $component = Livewire::test(CreateOffer::class)
            ->fillForm([
                'company_id' => $this->companyA->id,
                'customer_id' => $this->customer->id,
                'subject' => 'Maintenance Offer',
            ])
            ->mountAction(TestAction::make('createOption')->schemaComponent('contract_category_id'))
            ->setActionData([
                'company_id' => $this->companyA->id,
                'name' => 'Maintenance Contracts',
                'sort_order' => 2,
                'is_active' => true,
                'default_template' => '<p>Initial template</p>',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $category = ContractCategory::where('name', 'Maintenance Contracts')->first();
        $this->assertNotNull($category);
        $this->assertSame($this->companyA->id, (int) $category->company_id);

        $savedOffer = Offer::create([
            'company_id' => $this->companyA->id,
            'contract_category_id' => $category->id,
            'offer_type' => OfferType::UNIFIED_CONTRACT->value,
            'customer_id' => $this->customer->id,
            'subject' => 'Saved Offer',
            'status' => OfferStatus::DRAFT->value,
            'offer_date' => '2026-11-01',
            'terms_and_conditions' => '<p>Original saved terms</p>',
            'created_by' => $admin->id,
        ]);

        $component
            ->assertSet('data.contract_category_id', $category->id)
            ->assertSet('data.subject', 'Maintenance Offer')
            ->mountAction(TestAction::make('edit_contract_category')->schemaComponent('contract_category_id'))
            ->setActionData([
                'company_id' => $this->companyA->id,
                'name' => 'Maintenance Contracts Updated',
                'sort_order' => 1,
                'is_active' => true,
                'default_template' => '<p>Updated template</p>',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.contract_category_id', $category->id);

        $this->assertSame('Maintenance Contracts Updated', $category->fresh()->name);
        $this->assertSame('<p>Original saved terms</p>', $savedOffer->fresh()->terms_and_conditions);
    }

    public function test_quotation_category_code_and_active_status_are_protected(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $quotation = ContractCategory::create([
            'company_id' => null,
            'name' => 'Price Quotation',
            'code' => ContractCategory::PROTECTED_QUOTATION_CODE,
            'is_active' => true,
            'sort_order' => 0,
        ]);

        try {
            ContractCategoryService::update($quotation, ['is_active' => false]);
            $this->fail('Expected disabling QUOTATION to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('is_active', $e->errors());
            $this->assertTrue($quotation->fresh()->is_active);
        }

        try {
            $quotation->fresh()->update(['code' => 'OTHER']);
            $this->fail('Expected changing QUOTATION code to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('code', $e->errors());
            $this->assertSame(ContractCategory::PROTECTED_QUOTATION_CODE, $quotation->fresh()->code);
        }

        try {
            ContractCategoryService::update($quotation->fresh(), ['company_id' => $this->companyA->id]);
            $this->fail('Expected restricting global QUOTATION to a company to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
            $this->assertNull($quotation->fresh()->company_id);
        }

        $staff = $this->createStaffForCompany($this->companyA, ['manage_contract_categories']);
        $this->assertFalse($staff->can('delete', $quotation));

        try {
            $quotation->fresh()->delete();
            $this->fail('Expected deleting QUOTATION to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
            $this->assertDatabaseHas('contract_categories', ['id' => $quotation->id]);
        }

        $linked = ContractCategory::create([
            'company_id' => $this->companyA->id,
            'name' => 'Linked Category',
            'is_active' => true,
        ]);

        Offer::create([
            'company_id' => $this->companyA->id,
            'contract_category_id' => $linked->id,
            'offer_type' => OfferType::UNIFIED_CONTRACT->value,
            'customer_id' => $this->customer->id,
            'subject' => 'Linked Offer',
            'status' => OfferStatus::DRAFT->value,
            'offer_date' => '2026-11-01',
            'created_by' => $admin->id,
        ]);

        $this->assertFalse($staff->can('delete', $linked));

        try {
            $linked->delete();
            $this->fail('Expected deleting a category with offers to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
            $this->assertDatabaseHas('contract_categories', ['id' => $linked->id]);
        }
    }

    public function test_non_super_admin_cannot_manage_global_or_other_company_categories_and_unauthorized_user_is_blocked(): void
    {
        $globalQuotation = ContractCategory::create([
            'company_id' => null,
            'name' => 'Global Quotation',
            'code' => ContractCategory::PROTECTED_QUOTATION_CODE,
            'is_active' => true,
        ]);
        $companyACat = ContractCategory::create([
            'company_id' => $this->companyA->id,
            'name' => 'Company A Category',
            'is_active' => true,
        ]);

        $staff = $this->createStaffForCompany($this->companyA, [
            'view_any_offer',
            'create_offer',
            'manage_contract_categories',
        ]);
        $this->actingAs($staff);

        Livewire::test(CreateOffer::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.contract_category_id', $globalQuotation->id)
            ->assertActionVisible(TestAction::make('createOption')->schemaComponent('contract_category_id'))
            ->assertActionHidden(TestAction::make('edit_contract_category')->schemaComponent('contract_category_id'))
            ->set('data.contract_category_id', $companyACat->id)
            ->assertActionVisible(TestAction::make('edit_contract_category')->schemaComponent('contract_category_id'));

        try {
            ContractCategoryService::create(['company_id' => null, 'name' => 'Unauthorized Global']);
            $this->fail('Expected non-super-admin global create to throw AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertFalse(ContractCategory::where('name', 'Unauthorized Global')->exists());
        }

        try {
            ContractCategoryService::update($globalQuotation, ['name' => 'Hacked']);
            $this->fail('Expected non-super-admin global update to throw AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertSame('Global Quotation', $globalQuotation->fresh()->name);
        }

        $noManageStaff = $this->createStaffForCompany($this->companyA, [
            'view_any_offer',
            'create_offer',
        ]);
        $this->actingAs($noManageStaff);

        Livewire::test(CreateOffer::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.contract_category_id', $companyACat->id)
            ->assertActionHidden(TestAction::make('createOption')->schemaComponent('contract_category_id'))
            ->assertActionHidden(TestAction::make('edit_contract_category')->schemaComponent('contract_category_id'));

        $this->expectException(AuthorizationException::class);
        ContractCategoryService::create(['company_id' => $this->companyA->id, 'name' => 'Blocked']);
    }

    public function test_company_change_guard_and_inactive_retention_on_existing_offer(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $inactiveCategory = ContractCategory::create([
            'company_id' => $this->companyA->id,
            'name' => 'Archived Category',
            'is_active' => false,
            'sort_order' => 5,
        ]);

        $offer = Offer::create([
            'company_id' => $this->companyA->id,
            'contract_category_id' => $inactiveCategory->id,
            'offer_type' => OfferType::UNIFIED_CONTRACT->value,
            'customer_id' => $this->customer->id,
            'subject' => 'Old Offer',
            'status' => OfferStatus::DRAFT->value,
            'offer_date' => '2026-10-01',
            'created_by' => $admin->id,
        ]);

        try {
            ContractCategoryService::update($inactiveCategory, ['company_id' => $this->companyB->id]);
            $this->fail('Expected conflicting company move to fail validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
        }

        Livewire::test(EditOffer::class, ['record' => $offer->getRouteKey()])
            ->assertSet('data.contract_category_id', $inactiveCategory->id)
            ->fillForm(['subject' => 'Old Offer Updated'])
            ->call('save')
            ->assertHasNoFormErrors();

        $offer->refresh();
        $this->assertSame('Old Offer Updated', $offer->subject);
        $this->assertSame($inactiveCategory->id, (int) $offer->contract_category_id);

        // Switching company on CreateOffer clears incompatible category.
        $activeA = ContractCategory::create([
            'company_id' => $this->companyA->id,
            'name' => 'Active A',
            'is_active' => true,
        ]);

        Livewire::test(CreateOffer::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.contract_category_id', $activeA->id)
            ->set('data.company_id', $this->companyB->id)
            ->assertSet('data.contract_category_id', null);
    }

    public function test_changing_category_or_company_discards_only_automatic_terms(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $template = '<p>Company A terms</p>';
        $category = ContractCategory::create([
            'company_id' => $this->companyA->id,
            'name' => 'Company A category',
            'is_active' => true,
            'default_template' => $template,
        ]);
        $categoryWithoutTemplate = ContractCategory::create([
            'name' => 'Category without terms',
            'is_active' => true,
        ]);

        Livewire::test(CreateOffer::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.contract_category_id', $category->id)
            ->assertSet('data.terms_and_conditions', fn ($terms) => RichContentRenderer::make($terms)->toHtml() === $template)
            ->set('data.contract_category_id', $categoryWithoutTemplate->id)
            ->assertSet('data.terms_and_conditions', fn ($terms) => blank(RichContentRenderer::make($terms)->toText()))
            ->set('data.contract_category_id', $category->id)
            ->set('data.terms_and_conditions', RichContentRenderer::make($template)->toArray())
            ->set('data.company_id', $this->companyB->id)
            ->assertSet('data.contract_category_id', null)
            ->assertSet('data.terms_and_conditions', fn ($terms) => blank(RichContentRenderer::make($terms)->toText()))
            ->set('data.contract_category_id', $categoryWithoutTemplate->id)
            ->assertSet('data.terms_and_conditions', fn ($terms) => blank(RichContentRenderer::make($terms)->toText()))
            ->fillForm([
                'customer_id' => $this->customer->id,
                'subject' => 'Offer without inherited terms',
                'items' => [['item_name' => 'Maintenance', 'quantity' => 1, 'unit_price' => 100]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $offer = Offer::where('subject', 'Offer without inherited terms')->firstOrFail();
        $this->assertTrue(blank(RichContentRenderer::make($offer->terms_and_conditions)->toText()));

        $editedTerms = '<p>Company A terms with manual edits</p>';
        Livewire::test(CreateOffer::class)
            ->set('data.company_id', $this->companyA->id)
            ->set('data.contract_category_id', $category->id)
            ->set('data.terms_and_conditions', $editedTerms)
            ->set('data.company_id', $this->companyB->id)
            ->assertSet('data.contract_category_id', null)
            ->set('data.contract_category_id', $categoryWithoutTemplate->id)
            ->assertSet('data.terms_and_conditions', fn ($terms) => RichContentRenderer::make($terms)->toHtml() === $editedTerms);
    }
}
