<?php

namespace Tests\Feature;

use App\Enums\AnnualLeaveType;
use App\Enums\EmploymentType;
use App\Enums\UserType;
use App\Filament\Pages\GeneralReports;
use App\Filament\Pages\LoanFundPolicyPage;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\ManageTranslations;
use App\Filament\Pages\NavigationOrderPage;
use App\Filament\Pages\NotificationsReport;
use App\Filament\Pages\RoscaFundPolicyPage;
use App\Filament\Pages\SmartFileImport;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Branch;
use App\Models\Company;
use App\Models\ContractCategory;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\LeaveType;
use App\Models\Offer;
use App\Models\Owner;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\FinancialSurplusRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Batch2PolicyAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'view_any_company',
            'create_company',
            'update_company',
            'delete_company',
            'view_any_branch',
            'create_branch',
            'update_branch',
            'view_any_invoice',
            'update_invoice',
            'delete_invoice',
            'view_any_treasury_transaction',
            'update_treasury_transaction',
            'view_any_customer',
            'update_customer',
            'view_any_leave_type',
            'delete_leave_type',
            'manage_contract_categories',
            'view_any_role',
            'view_any_admin',
            'view_any_setting',
            'update_setting',
            'manage_settings',
            'manage_translations',
            'view_notifications_report',
            'manage_smart_import',
            'view_general_reports',
            'reset_database',
            'view_any_owner',
            'view_any_loan_fund',
            'update_loan_fund',
            'view_any_rosca_fund',
            'update_rosca_fund',
            'manage_tickets',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrgFixture(): array
    {
        $companyA = Company::create(['trade_name' => 'Company A', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Company B', 'status' => 'active']);
        $companyD = Company::create(['trade_name' => 'Company D', 'status' => 'active']);

        $branchA1 = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A1', 'status' => 'active']);
        $branchB1 = Branch::create(['company_id' => $companyB->id, 'name' => 'Branch B1', 'status' => 'active']);
        $branchB2 = Branch::create(['company_id' => $companyB->id, 'name' => 'Branch B2', 'status' => 'active']);
        $branchD1 = Branch::create(['company_id' => $companyD->id, 'name' => 'Branch D1', 'status' => 'active']);

        $layer1 = Department::create(['name' => 'Group Mgmt', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'General Mgmt', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3 = Department::create([
            'name' => 'Supervision B',
            'parent_id' => $layer2->id,
            'is_global' => true,
            'status' => 'active',
        ]);
        $layer3->companies()->sync([$companyB->id]);

        return compact(
            'companyA',
            'companyB',
            'companyD',
            'branchA1',
            'branchB1',
            'branchB2',
            'branchD1',
            'layer1',
            'layer2',
            'layer3',
        );
    }

    private function createSaudiSupervisor(Company $company, Branch $branch, Department $department, string $name = 'Supervisor B'): User
    {
        $user = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'department_id' => $department->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        EmployeeDetail::create([
            'employee_id' => $employee->id,
            'nationality' => 'Saudi',
        ]);

        return $user;
    }

    private function createOwnerUser(Company $company, string $name = 'Owner B'): User
    {
        $ownerUser = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);

        Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);

        return $ownerUser;
    }

    public function test_super_admin_with_global_treasury_hard_denies(): void
    {
        $org = $this->createOrgFixture();
        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'sa-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);

        $tx = new TreasuryTransaction([
            'company_id' => $org['companyB']->id,
            'transaction_type' => 'incoming',
            'amount' => 100,
            'transaction_date' => now()->toDateString(),
            'metadata' => ['source' => FinancialSurplusRefundService::TREASURY_SOURCE],
        ]);

        $this->assertTrue(Gate::forUser($superAdmin)->allows('viewAny', Company::class));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $tx));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('deleteAny', TreasuryTransaction::class));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('update', $tx));
    }

    public function test_owner_and_supervisor_parity_allowed_and_denied_via_gate(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser($org['companyB'], 'Owner B');
        $supervisorB = $this->createSaudiSupervisor($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor B');

        $invoiceB = Invoice::create([
            'company_id' => $org['companyB']->id,
            'branch_id' => $org['branchB2']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 500,
        ]);
        $invoiceD = Invoice::create([
            'company_id' => $org['companyD']->id,
            'branch_id' => $org['branchD1']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 500,
        ]);

        $renewalInvoiceB = Invoice::create([
            'company_id' => $org['companyB']->id,
            'branch_id' => $org['branchB2']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 200,
            'metadata' => ['document_purpose' => Invoice::PURPOSE_RENEWAL_EXPENSE],
        ]);
        $this->assertTrue($renewalInvoiceB->isRenewalExpense());

        foreach ([$ownerB, $supervisorB] as $actor) {
            $this->assertTrue(Gate::forUser($actor)->allows('view', $invoiceB));
            $this->assertTrue(Gate::forUser($actor)->allows('update', $invoiceB));
            $this->assertFalse(Gate::forUser($actor)->allows('view', $invoiceD));
            $this->assertFalse(Gate::forUser($actor)->allows('update', $invoiceD));

            // Renewal expense guard blocks update and delete for both
            $this->assertFalse(Gate::forUser($actor)->allows('update', $renewalInvoiceB));
            $this->assertFalse(Gate::forUser($actor)->allows('delete', $renewalInvoiceB));
        }
    }

    public function test_company_policy_decision_2_and_explicit_foreign_company_deletion(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser($org['companyB'], 'Owner B');
        $supervisorB = $this->createSaudiSupervisor($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor B');

        // Owner B: can create, can delete owned B, cannot delete unowned D
        $this->assertTrue(Gate::forUser($ownerB)->allows('create', Company::class));
        $this->assertTrue(Gate::forUser($ownerB)->allows('delete', $org['companyB']));
        $this->assertFalse(Gate::forUser($ownerB)->allows('delete', $org['companyD']));

        // Supervisor B: can view/update B, cannot create or delete B
        $this->assertTrue(Gate::forUser($supervisorB)->allows('view', $org['companyB']));
        $this->assertTrue(Gate::forUser($supervisorB)->allows('update', $org['companyB']));
        $this->assertFalse(Gate::forUser($supervisorB)->allows('create', Company::class));
        $this->assertFalse(Gate::forUser($supervisorB)->allows('delete', $org['companyB']));

        // Explicit delete_company allows deleting accessible company A, still denies inaccessible company D
        $supervisorB->givePermissionTo('delete_company');
        app(CompanyAuthorizationService::class)->invalidateCache($supervisorB->id);
        $this->assertTrue(Gate::forUser($supervisorB)->allows('delete', $org['companyA']));
        $this->assertFalse(Gate::forUser($supervisorB)->allows('delete', $org['companyD']));
    }

    public function test_customer_global_vs_company_and_catalog_guards(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser($org['companyB'], 'Owner B');
        $supervisorB = $this->createSaudiSupervisor($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor B');

        $globalCustomer = Customer::create(['name' => 'Global Customer']);

        foreach ([$ownerB, $supervisorB] as $actor) {
            $this->assertFalse(Gate::forUser($actor)->allows('view', $globalCustomer));
            $this->assertFalse(Gate::forUser($actor)->allows('update', $globalCustomer));
        }

        // ContractCategory: company-scoped allowed, global denied without explicit permission, guards enforced
        $globalCategory = ContractCategory::create(['name' => 'Global Cat', 'company_id' => null]);
        $companyCategoryB = ContractCategory::create(['name' => 'Company B Cat', 'company_id' => $org['companyB']->id]);
        $protectedQuotation = ContractCategory::create([
            'name' => 'Quotation',
            'code' => 'quotation',
            'company_id' => $org['companyB']->id,
        ]);
        $categoryWithOffer = ContractCategory::create(['name' => 'Linked Cat', 'company_id' => $org['companyB']->id]);
        Offer::create([
            'company_id' => $org['companyB']->id,
            'contract_category_id' => $categoryWithOffer->id,
            'subject' => 'Offer 1',
            'offer_date' => now()->toDateString(),
            'total_amount' => 100,
        ]);

        $this->assertTrue($protectedQuotation->isProtectedQuotation());
        $this->assertTrue($categoryWithOffer->offers()->exists());

        foreach ([$ownerB, $supervisorB] as $actor) {
            $this->assertTrue(Gate::forUser($actor)->allows('update', $companyCategoryB));
            $this->assertFalse(Gate::forUser($actor)->allows('update', $globalCategory));
            $this->assertFalse(Gate::forUser($actor)->allows('delete', $protectedQuotation));
            $this->assertFalse(Gate::forUser($actor)->allows('delete', $categoryWithOffer));
        }

        // LeaveType protected identity guard
        $protectedLeaveType = LeaveType::create([
            'name' => AnnualLeaveType::DEDICATED_NAME,
            'company_id' => $org['companyB']->id,
        ]);
        $this->assertTrue($protectedLeaveType->hasProtectedIdentity());
        $this->assertFalse(Gate::forUser($ownerB)->allows('delete', $protectedLeaveType));
        $this->assertFalse(Gate::forUser($supervisorB)->allows('delete', $protectedLeaveType));
    }

    public function test_global_pages_and_settings_read_vs_write_and_ticket_policy_limits(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser($org['companyB'], 'Owner B');
        $supervisorB = $this->createSaudiSupervisor($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor B');

        foreach ([$ownerB, $supervisorB] as $actor) {
            $this->assertFalse(Gate::forUser($actor)->allows('viewAny', Role::class));
            $this->assertFalse(Gate::forUser($actor)->allows('viewAny', User::class));
            $this->assertFalse(Gate::forUser($actor)->allows('viewAny', Setting::class));
            $this->assertFalse(Gate::forUser($actor)->allows('viewAny', Owner::class));

            $this->actingAs($actor);
            $this->assertFalse(RoleResource::canViewAny());
            $this->assertFalse(UserResource::canViewAny());
            $this->assertFalse(ManageSettings::canAccessGeneralSettings());
            $this->assertFalse(ManageSettings::canEditGeneralSettings());
            $this->assertFalse(ManageSettings::canResetDatabase());
            $this->assertFalse(ManageTranslations::canAccess());
            $this->assertFalse(NavigationOrderPage::canAccess());
            $this->assertFalse(NavigationOrderPage::canEdit());
            $this->assertFalse(NotificationsReport::canAccess());
            $this->assertFalse(SmartFileImport::canAccess());
            $this->assertFalse(GeneralReports::canAccess());
            $this->assertFalse(LoanFundPolicyPage::canAccess());
            $this->assertFalse(RoscaFundPolicyPage::canAccess());
        }

        // Settings read-only vs write permission separation
        $ownerB->givePermissionTo('view_any_setting');
        app(CompanyAuthorizationService::class)->invalidateCache($ownerB->id);
        $this->actingAs($ownerB);
        $this->assertTrue(ManageSettings::canAccessGeneralSettings());
        $this->assertFalse(ManageSettings::canEditGeneralSettings());
        $this->assertTrue(NavigationOrderPage::canAccess());
        $this->assertFalse(NavigationOrderPage::canEdit());

        $ownerB->givePermissionTo('update_setting');
        app(CompanyAuthorizationService::class)->invalidateCache($ownerB->id);
        $this->assertTrue(ManageSettings::canEditGeneralSettings());
        $this->assertTrue(NavigationOrderPage::canEdit());

        // Ordinary staff with manage_tickets does not gain TicketPolicy delete/update beyond prior policy
        $ordinaryStaff = User::create([
            'name' => 'Staff',
            'email' => 'staff-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::ADMIN,
            'company_id' => $org['companyB']->id,
            'status' => 'active',
        ]);
        $ordinaryStaff->givePermissionTo('manage_tickets');
        $ticketB = Ticket::create([
            'user_id' => $ordinaryStaff->id,
            'subject' => 'Ticket B',
            'description' => 'Desc B',
            'status' => 'open',
        ]);

        $this->assertFalse(Gate::forUser($ordinaryStaff)->allows('update', $ticketB));
        $this->assertFalse(Gate::forUser($ordinaryStaff)->allows('delete', $ticketB));
    }
}
