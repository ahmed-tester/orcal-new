<?php

namespace Tests\Feature\Mail;

use App\Enums\Mail\MailMessageStatus;
use App\Enums\Mail\MailSourceFolder;
use App\Enums\UserType;
use App\Filament\Resources\Mail\MailCategories\MailCategoryResource;
use App\Filament\Resources\Mail\MailMessages\Pages\ListMailMessages;
use App\Filament\Resources\Mail\MailMessages\Pages\ViewMailMessage;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Mail\MailAccount;
use App\Models\Mail\MailCategory;
use App\Models\Mail\MailMessage;
use App\Models\User;
use App\Services\Mail\MailAccessService;
use App\Services\Mail\MailCategoryService;
use App\Services\Mail\MailMessageService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class MailCategoryQuickManageTest extends TestCase
{
    use RefreshDatabase;

    private MailMessage $message;

    public function createApplication()
    {
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = ':memory:';

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        MailCategoryService::clearCache();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $company = Company::create(['trade_name' => 'Mail Company', 'status' => 'active']);
        $account = MailAccount::create([
            'company_id' => $company->id,
            'name' => 'Support',
            'email' => 'support@example.test',
            'account_type' => 'imap',
            'is_active' => true,
        ]);

        $this->message = MailMessage::create([
            'company_id' => $company->id,
            'email_account_id' => $account->id,
            'sender_email' => 'client@example.test',
            'recipient_email' => $account->email,
            'subject' => 'Supplier follow-up',
            'received_at' => now(),
            'source_folder' => MailSourceFolder::INBOX,
            'category' => 'inquiry',
            'status' => MailMessageStatus::NEW,
        ]);
    }

    public function test_category_management_is_linked_from_the_inbox_instead_of_the_sidebar(): void
    {
        $this->actingAs(User::factory()->create(['user_type' => UserType::SUPER_ADMIN, 'status' => 'active']));

        $this->assertFalse(MailCategoryResource::shouldRegisterNavigation());

        Livewire::test(ListMailMessages::class)
            ->assertActionVisible('manageMailCategories')
            ->assertActionHasUrl('manageMailCategories', MailCategoryResource::getUrl('index'));
    }

    public function test_admin_can_create_and_apply_category_directly_from_the_destination_field(): void
    {
        $this->actingAs(User::factory()->create(['user_type' => UserType::SUPER_ADMIN, 'status' => 'active']));

        $view = Livewire::test(ViewMailMessage::class, ['record' => $this->message->getRouteKey()]);
        $create = TestAction::make('create_and_apply_mail_category')->schemaComponent('destination', 'mountedActionSchema0');
        $view->mountAction('move_to')
            ->assertActionDataSet(['destination' => null])
            ->assertActionVisible($create)
            ->mountAction($create)
            ->setActionData([
                'slug' => 'supplier_followup',
                'name_ar' => 'متابعة الموردين',
                'name_en' => 'Supplier Follow-up',
                'color' => 'info',
                'chart_color' => '#3b82f6',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionNotMounted('move_to');

        $this->assertSame('supplier_followup', $this->message->fresh()->category);
        $this->assertSame(MailMessageStatus::NEW, $this->message->fresh()->status);

        $view->mountAction('move_to')
            ->setActionData(['destination' => MailMessageService::ACTION_CHANGE_CATEGORY, 'category' => 'supplier_followup'])
            ->mountAction(TestAction::make('edit_mail_category_appearance')->schemaComponent('category', 'mountedActionSchema0'))
            ->assertActionDataSet(['name_en' => 'Supplier Follow-up', 'color' => 'info'])
            ->setActionData(['name_en' => 'Supplier Requests', 'color' => 'success'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionDataSet(['category' => 'supplier_followup']);

        $category = MailCategory::where('slug', 'supplier_followup')->firstOrFail();
        $this->assertSame('Supplier Requests', $category->name_en);
        $this->assertSame('success', $category->color);
        $this->assertSame('#3b82f6', $category->chart_color);
        $this->assertTrue($category->is_active);
        $this->assertFalse($category->is_excluded);
        $this->assertFalse($category->is_system);
        $this->assertSame('supplier_followup', $this->message->fresh()->category);
    }

    public function test_reviewer_can_change_the_message_category_without_managing_the_catalog(): void
    {
        $reviewer = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        foreach ([MailAccessService::PERM_VIEW_INBOX, MailAccessService::PERM_REVIEW] as $name) {
            $reviewer->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }

        $employee = Employee::create([
            'user_id' => $reviewer->id,
            'company_id' => $this->message->company_id,
            'status' => 'active',
        ]);
        $this->message->account->employees()->attach($employee->id, ['company_id' => $employee->company_id]);
        $this->actingAs($reviewer);

        Livewire::test(ListMailMessages::class)->assertActionHidden('manageMailCategories');

        Livewire::test(ViewMailMessage::class, ['record' => $this->message->getRouteKey()])
            ->mountAction('move_to')
            ->assertActionHidden(TestAction::make('create_and_apply_mail_category')->schemaComponent('destination', 'mountedActionSchema0'))
            ->setActionData(['destination' => MailMessageService::ACTION_CHANGE_CATEGORY, 'category' => 'request'])
            ->assertActionHidden(TestAction::make('edit_mail_category_appearance')->schemaComponent('category', 'mountedActionSchema0'))
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('request', $this->message->fresh()->category);
    }
}
