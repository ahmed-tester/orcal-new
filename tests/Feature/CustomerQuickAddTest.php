<?php

namespace Tests\Feature;

use App\Enums\CustomerType;
use App\Enums\UserType;
use App\Filament\Resources\ContractVouchers\Pages\CreateContractVoucher;
use App\Filament\Resources\Offers\Pages\CreateOffer;
use App\Models\Customer;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CustomerQuickAddTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = ':memory:';

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function staffMember(): User
    {
        $companyId = DB::table('companies')->insertGetId(['trade_name' => 'Test Company']);
        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        DB::table('employees')->insert([
            'user_id' => $user->id,
            'company_id' => $companyId,
        ]);

        return $user;
    }

    public function test_offer_customer_add_requires_customer_permission_and_preserves_company_default(): void
    {
        $user = $this->staffMember();
        $user->givePermissionTo([
            Permission::findOrCreate('view_any_offer', 'web'),
            Permission::findOrCreate('create_offer', 'web'),
        ]);
        $this->actingAs($user);

        $action = TestAction::make('createOption')->schemaComponent('customer_id');

        Livewire::test(CreateOffer::class)->assertActionHidden($action);

        $user->givePermissionTo(Permission::findOrCreate('create_customer', 'web'));

        $component = Livewire::test(CreateOffer::class)
            ->mountAction($action)
            ->assertActionDataSet(['customer_type' => CustomerType::COMPANY])
            ->setActionData(['name' => 'Offer customer', 'commercial_registration_number' => '1010123456'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $customer = Customer::where('name', 'Offer customer')->firstOrFail();
        $component->assertSet('data.customer_id', $customer->id);
        $this->assertSame(CustomerType::COMPANY, $customer->customer_type);
        $this->assertSame('1010123456', $customer->commercial_registration_number);

        $editAction = TestAction::make('editOption')->schemaComponent('customer_id');
        $component->assertActionHidden($editAction);

        $user->revokePermissionTo('create_customer');
        $user->givePermissionTo(Permission::findOrCreate('update_customer', 'web'));

        Livewire::test(CreateOffer::class)
            ->assertActionHidden($editAction)
            ->set('data.customer_id', $customer->id)
            ->assertActionHidden($action)
            ->assertActionExists($editAction, fn (Action $action): bool => $action->getModalDescription() === __('customers.actions.edit_shared_description'))
            ->mountAction($editAction)
            ->assertActionDataSet(['name' => 'Offer customer'])
            ->setActionData(['name' => 'Updated offer customer'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.customer_id', $customer->id);

        $this->assertSame('Updated offer customer', $customer->fresh()->name);
    }

    public function test_voucher_customer_add_fills_the_second_party_name(): void
    {
        $user = $this->staffMember();
        $user->givePermissionTo([
            Permission::findOrCreate('view_any_contract_voucher', 'web'),
            Permission::findOrCreate('create_contract_voucher', 'web'),
            Permission::findOrCreate('create_customer', 'web'),
            Permission::findOrCreate('update_customer', 'web'),
        ]);
        $this->actingAs($user);

        Livewire::test(CreateOffer::class)->assertForbidden();

        $component = Livewire::test(CreateContractVoucher::class)
            ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
            ->setActionData(['name' => 'Voucher customer'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $customer = Customer::where('name', 'Voucher customer')->firstOrFail();
        $component->assertSet('data.customer_id', $customer->id)
            ->assertSet('data.second_party_name', $customer->name)
            ->set('data.second_party_name', 'Name as entered on the voucher')
            ->mountAction(TestAction::make('editOption')->schemaComponent('customer_id'))
            ->setActionData(['name' => 'Updated voucher customer'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('data.second_party_name', 'Name as entered on the voucher');

        $this->assertSame('Updated voucher customer', $customer->fresh()->name);
    }
}
