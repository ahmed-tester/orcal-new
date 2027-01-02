<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Pages\AssetFundStatement;
use App\Filament\Pages\DocumentRenewals;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\OrganizationDirectory;
use App\Filament\Pages\SmartFileImport;
use App\Filament\Pages\SystemDocumentationPage;
use App\Filament\Resources\AssetFunds\AssetFundResource;
use App\Filament\Resources\AssetFundVouchers\AssetFundVoucherResource;
use App\Filament\Resources\Attendance\AttendanceResource;
use App\Filament\Resources\AttendanceDevices\AttendanceDeviceResource;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\DebtCollections\DebtCollectionResource;
use App\Filament\Resources\Debts\DebtResource;
use App\Filament\Resources\Departments\DepartmentResource;
use App\Filament\Resources\Directives\DirectiveResource;
use App\Filament\Resources\EmployeeRewards\EmployeeRewardResource;
use App\Filament\Resources\Faqs\FaqResource;
use App\Filament\Resources\InstallmentPayments\InstallmentPaymentResource;
use App\Filament\Resources\Installments\InstallmentResource;
use App\Filament\Resources\InstallmentTypes\InstallmentTypeResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\InvoiceTypes\InvoiceTypeResource;
use App\Filament\Resources\Mail\MailAccounts\MailAccountResource;
use App\Filament\Resources\Mail\MailCategories\MailCategoryResource;
use App\Filament\Resources\Mail\MailExclusionKeywords\MailExclusionKeywordResource;
use App\Filament\Resources\Mail\MailImportanceKeywords\MailImportanceKeywordResource;
use App\Filament\Resources\Mail\MailMessages\MailMessageResource;
use App\Filament\Resources\Mail\MailTrustedDomains\MailTrustedDomainResource;
use App\Filament\Resources\Mail\MailTrustedEmails\MailTrustedEmailResource;
use App\Filament\Resources\Owners\OwnerResource;
use App\Filament\Resources\PaymentCollectionItems\PaymentCollectionItemResource;
use App\Filament\Resources\PayrollRecords\PayrollRecordResource;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\SaudiEmployees\Pages\ListSaudiEmployees;
use App\Filament\Resources\SaudiEmployees\SaudiEmployeeResource;
use App\Filament\Resources\Services\ServiceResource;
use App\Filament\Resources\ServiceTransactions\ServiceTransactionResource;
use App\Filament\Resources\SupervisionShifts\SupervisionShiftResource;
use App\Filament\Resources\TaskAssignments\TaskAssignmentResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Resources\TemporaryEmployees\TemporaryEmployeeResource;
use App\Filament\Resources\Tickets\TicketResource;
use App\Filament\Resources\TreasuryTransactions\TreasuryTransactionResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\ViolationCategories\ViolationCategoryResource;
use App\Filament\Resources\ViolationRegulations\ViolationRegulationResource;
use App\Filament\Resources\Violations\ViolationResource;
use App\Filament\Resources\ViolationTransactions\ViolationTransactionResource;
use App\Filament\Resources\ViolationTypes\ViolationTypeResource;
use App\Models\User;
use App\Services\Mail\MailAccessService;
use App\Services\Panel\NavigationOrderService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SidebarNavigationRestructureTest extends TestCase
{
    use RefreshDatabase;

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
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function createSuperAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_navigation_order_service_uses_consolidated_groups(): void
    {
        $this->assertSame([
            'system_group',
            'org_group',
            'hr_group',
            'finance_group',
            'public_finance_and_services',
            'tasks_group',
            'violations_group',
            'contracts_group',
            'funds_group',
            'letters_group',
            'reports_group',
            'system_settings_group',
        ], NavigationOrderService::DEFAULT_GROUP_KEYS);
    }

    public function test_resources_and_pages_are_assigned_to_expected_groups(): void
    {
        app()->setLocale('ar');

        // أ- الإعدادات والنظام
        $this->assertSame(__('navigation.system_settings_group'), ManageSettings::getNavigationGroup());
        $this->assertSame(__('navigation.general_settings'), ManageSettings::getNavigationLabel());
        $this->assertSame(__('navigation.system_settings_group'), MailAccountResource::getNavigationGroup());
        $this->assertSame(__('navigation.system_settings_group'), MailMessageResource::getNavigationGroup());
        $this->assertSame(__('navigation.system_settings_group'), SmartFileImport::getNavigationGroup());
        $this->assertSame(__('navigation.system_settings_group'), TicketResource::getNavigationGroup());
        $this->assertSame(__('navigation.support_and_help'), TicketResource::getNavigationLabel());
        $this->assertSame(__('navigation.system_settings_group'), SystemDocumentationPage::getNavigationGroup());
        $this->assertSame(__('navigation.system_settings_group'), FaqResource::getNavigationGroup());

        // ب- الإدارة والصلاحيات
        $this->assertSame(__('navigation.system_group'), DepartmentResource::getNavigationGroup());
        $this->assertSame(__('navigation.system_group'), UserResource::getNavigationGroup());
        $this->assertSame(__('navigation.system_group'), RoleResource::getNavigationGroup());
        $this->assertSame(__('navigation.system_group'), DirectiveResource::getNavigationGroup());
        $this->assertSame(__('navigation.directives_and_policies'), DirectiveResource::getNavigationLabel());

        // ج- المنشآت والملاك
        $this->assertSame(__('navigation.organization_group'), CompanyResource::getNavigationGroup());
        $this->assertSame(__('navigation.organization_group'), OwnerResource::getNavigationGroup());
    }

    public function test_legacy_group_order_applies_the_new_layout_without_reordering_unaffected_groups(): void
    {
        Cache::put('navigation_order_config', [
            'groups' => ['mail_accounts_group', 'reports_group', 'org_group', 'system_group', 'contracts_group'],
        ]);

        $this->assertSame([
            'system_group', 'org_group', 'hr_group', 'finance_group',
            'public_finance_and_services', 'tasks_group', 'violations_group',
            'reports_group', 'contracts_group', 'funds_group', 'letters_group',
            'system_settings_group',
        ], NavigationOrderService::getOrderedGroupKeys());

        Cache::put('navigation_order_config', ['groups' => ['hr_group', 'system_settings_group']]);

        $this->assertSame(['hr_group', 'system_settings_group'], array_slice(NavigationOrderService::getOrderedGroupKeys(), 0, 2));
    }

    public function test_organization_landing_shows_the_two_existing_create_routes(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $this->assertFalse(CompanyResource::shouldRegisterNavigation());
        $this->assertFalse(OwnerResource::shouldRegisterNavigation());

        Livewire::test(OrganizationDirectory::class)
            ->assertSuccessful()
            ->assertActionVisible('addCompany')
            ->assertActionHasUrl('addCompany', CompanyResource::getUrl('create'))
            ->assertActionVisible('addOwner')
            ->assertActionHasUrl('addOwner', OwnerResource::getUrl('create'));

        $companyId = DB::table('companies')->insertGetId(['trade_name' => 'Nav Scope Co']);
        $viewer = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        DB::table('employees')->insert([
            'user_id' => $viewer->id,
            'company_id' => $companyId,
            'status' => 'active',
        ]);
        foreach (['view_any_company', 'view_any_owner'] as $permission) {
            $viewer->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $this->actingAs($viewer);
        $this->assertFalse(OrganizationDirectory::canAccess());
        $this->assertTrue(CompanyResource::canViewAny());
        $this->assertTrue(OwnerResource::canViewAny());
        $this->assertTrue(CompanyResource::shouldRegisterNavigation());
        $this->assertTrue(OwnerResource::shouldRegisterNavigation());
    }

    public function test_mail_settings_link_uses_the_rendered_tab_key(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $mailSettings = collect(SectionSubNavigationActions::mail('accounts'))->first(fn ($action) => $action->getName() === 'navMailSettings');
        $this->assertSame('tab=mail', parse_url($mailSettings->getUrl(), PHP_URL_QUERY));

        Livewire::withQueryParams(['tab' => 'mail'])->test(ManageSettings::class)
            ->assertSuccessful()
            ->assertSeeHtml('data-tab-key="mail"');
    }

    public function test_super_admin_hides_consolidated_sub_resources_and_shows_primary_entries(): void
    {
        $this->actingAs($this->createSuperAdmin());

        // Primary entries remain visible
        $this->assertTrue(ManageSettings::shouldRegisterNavigation());
        $this->assertTrue(MailAccountResource::shouldRegisterNavigation());
        $this->assertTrue(SmartFileImport::shouldRegisterNavigation());
        $this->assertTrue(TicketResource::shouldRegisterNavigation());
        $this->assertTrue(FaqResource::shouldRegisterNavigation());
        $this->assertTrue(SaudiEmployeeResource::shouldRegisterNavigation());
        $this->assertTrue(AttendanceResource::shouldRegisterNavigation());
        $this->assertTrue(TreasuryTransactionResource::shouldRegisterNavigation());
        $this->assertTrue(InvoiceResource::shouldRegisterNavigation());
        $this->assertTrue(PayrollRecordResource::shouldRegisterNavigation());
        $this->assertTrue(InstallmentResource::shouldRegisterNavigation());
        $this->assertTrue(DebtResource::shouldRegisterNavigation());
        $this->assertTrue(ServiceTransactionResource::shouldRegisterNavigation());
        $this->assertTrue(AssetFundResource::shouldRegisterNavigation());
        $this->assertTrue(TaskResource::shouldRegisterNavigation());

        // Violations: categories & types stay hidden from sidebar; core violation resources remain visible
        $this->assertFalse(ViolationCategoryResource::shouldRegisterNavigation());
        $this->assertFalse(ViolationTypeResource::shouldRegisterNavigation());
        $this->assertTrue(ViolationResource::shouldRegisterNavigation());
        $this->assertTrue(ViolationTransactionResource::shouldRegisterNavigation());
        $this->assertTrue(ViolationRegulationResource::shouldRegisterNavigation());

        // Sub-resources moved to top header navigation are hidden from sidebar for full-access admins
        $this->assertFalse(MailMessageResource::shouldRegisterNavigation());
        $this->assertFalse(MailTrustedEmailResource::shouldRegisterNavigation());
        $this->assertFalse(MailTrustedDomainResource::shouldRegisterNavigation());
        $this->assertFalse(MailCategoryResource::shouldRegisterNavigation());
        $this->assertFalse(MailImportanceKeywordResource::shouldRegisterNavigation());
        $this->assertFalse(MailExclusionKeywordResource::shouldRegisterNavigation());
        $this->assertFalse(SystemDocumentationPage::shouldRegisterNavigation());
        $this->assertFalse(TemporaryEmployeeResource::shouldRegisterNavigation());
        $this->assertFalse(AttendanceDeviceResource::shouldRegisterNavigation());
        $this->assertTrue(PaymentCollectionItemResource::shouldRegisterNavigation());
        $this->assertFalse(InvoiceTypeResource::shouldRegisterNavigation());
        $this->assertFalse(EmployeeRewardResource::shouldRegisterNavigation());
        $this->assertFalse(InstallmentTypeResource::shouldRegisterNavigation());
        $this->assertFalse(InstallmentPaymentResource::shouldRegisterNavigation());
        $this->assertFalse(DebtCollectionResource::shouldRegisterNavigation());
        $this->assertFalse(ServiceResource::shouldRegisterNavigation());
        $this->assertFalse(AssetFundVoucherResource::shouldRegisterNavigation());
        $this->assertFalse(AssetFundStatement::shouldRegisterNavigation());
        $this->assertFalse(TaskAssignmentResource::shouldRegisterNavigation());
        $this->assertFalse(DocumentRenewals::shouldRegisterNavigation());
        $this->assertFalse(SupervisionShiftResource::shouldRegisterNavigation());
    }

    public function test_restricted_users_keep_sidebar_fallback_when_they_only_hold_sub_resource_permission(): void
    {
        // User with only mail inbox view permission (no mail accounts access)
        Permission::firstOrCreate(['name' => MailAccessService::PERM_VIEW_INBOX, 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => MailAccessService::PERM_MANAGE_RULES, 'guard_name' => 'web']);
        $mailViewer = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        $mailViewer->givePermissionTo([MailAccessService::PERM_VIEW_INBOX, MailAccessService::PERM_MANAGE_RULES]);

        $this->actingAs($mailViewer);
        $this->assertFalse(MailAccountResource::canViewAny());
        $this->assertTrue(MailMessageResource::shouldRegisterNavigation());
        $this->assertFalse(MailTrustedEmailResource::shouldRegisterNavigation());
        $this->assertFalse(MailTrustedDomainResource::shouldRegisterNavigation());

        // User with only employee reward permission (no payroll permission)
        $fallbackCompanyId = DB::table('companies')->insertGetId(['trade_name' => 'Fallback Nav Co']);
        Permission::firstOrCreate(['name' => 'view_any_employee_reward', 'guard_name' => 'web']);
        $rewardUser = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        DB::table('employees')->insert([
            'user_id' => $rewardUser->id,
            'company_id' => $fallbackCompanyId,
            'status' => 'active',
        ]);
        $rewardUser->givePermissionTo('view_any_employee_reward');

        $this->actingAs($rewardUser);
        $this->assertFalse(PayrollRecordResource::canViewAny());
        $this->assertTrue(EmployeeRewardResource::shouldRegisterNavigation());

        // User with only task assignment permission (no tasks catalog permission)
        Permission::firstOrCreate(['name' => 'view_any_task_assignment', 'guard_name' => 'web']);
        $taskUser = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        DB::table('employees')->insert([
            'user_id' => $taskUser->id,
            'company_id' => $fallbackCompanyId,
            'status' => 'active',
        ]);
        $taskUser->givePermissionTo('view_any_task_assignment');

        $this->actingAs($taskUser);
        $this->assertFalse(TaskResource::canViewAny());
        $this->assertTrue(TaskAssignmentResource::shouldRegisterNavigation());

        // User with only temporary employee permission (no saudi/foreign employee permission)
        Permission::firstOrCreate(['name' => 'view_any_temporary_employee', 'guard_name' => 'web']);
        $tempUser = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        DB::table('employees')->insert([
            'user_id' => $tempUser->id,
            'company_id' => $fallbackCompanyId,
            'status' => 'active',
        ]);
        $tempUser->givePermissionTo('view_any_temporary_employee');

        $this->actingAs($tempUser);
        $this->assertFalse(SaudiEmployeeResource::canViewAny());
        $this->assertTrue(TemporaryEmployeeResource::shouldRegisterNavigation());
    }

    public function test_section_sub_navigation_actions_and_employees_header_actions_resolve_correctly(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $mailNames = array_map(fn ($action) => $action->getName(), SectionSubNavigationActions::mail('accounts'));
        $this->assertSame([
            'navMailAccounts',
            'navMailMessages',
            'navMailTrustedEmails',
            'navMailTrustedDomains',
            'manageMailCategories',
            'navMailImportanceKeywords',
            'navMailExclusionKeywords',
            'navMailSettings',
        ], $mailNames);

        $tasksNames = array_map(fn ($action) => $action->getName(), SectionSubNavigationActions::tasks('tasks'));
        $this->assertSame([
            'navTasks',
            'navTaskAssignments',
            'navDocumentRenewals',
            'navSupervisionShifts',
        ], $tasksNames);

        Livewire::test(ListSaudiEmployees::class)
            ->assertSuccessful()
            ->assertActionVisible('create_saudi_permanent')
            ->assertActionHasUrl('create_saudi_permanent', SaudiEmployeeResource::getUrl('create'))
            ->assertActionVisible('create_temporary')
            ->assertActionHasUrl('create_temporary', TemporaryEmployeeResource::getUrl('create'))
            ->assertActionVisible('create_foreign')
            ->assertActionVisible('navTemporaryEmployees')
            ->assertActionHasUrl('navTemporaryEmployees', TemporaryEmployeeResource::getUrl('index'));
    }
}
