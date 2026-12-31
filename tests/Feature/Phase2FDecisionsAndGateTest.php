<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\PerformanceEscalationStatus;
use App\Enums\UserType;
use App\Filament\Pages\AssetFundStatement;
use App\Filament\Pages\LoanFundPolicyPage;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\RoscaFundPolicyPage;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\PerformanceEscalation;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Notifications\NotificationRecipientService;
use App\Services\Performance\PerformanceEscalationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Phase2FDecisionsAndGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'view_any_setting',
            'update_setting',
            'manage_settings',
            'view_any_loan_fund',
            'update_loan_fund',
            'view_any_rosca_fund',
            'update_rosca_fund',
            'view_asset_fund_statement',
            'view_any_asset_fund',
            'view_any_owner',
            'update_owner',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    public function test_decision_1_global_pages_and_fund_policies_match_ui_and_save_rules(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $companyD, $ownerB, $supervisorB] = $this->createOrgScenario();

        foreach ([$ownerB, $supervisorB] as $actor) {
            $this->actingAs($actor);

            $this->assertFalse(AssetFundStatement::canAccess());
            $this->assertFalse(LoanFundPolicyPage::canAccess());
            $this->assertFalse(LoanFundPolicyPage::canEdit());
            $this->assertFalse(RoscaFundPolicyPage::canAccess());
            $this->assertFalse(RoscaFundPolicyPage::canEdit());

            $this->assertSame([], (new ManageSettings)->getFormActions());
            $this->assertSame([], (new LoanFundPolicyPage)->getFormActions());
            $this->assertSame([], (new RoscaFundPolicyPage)->getFormActions());
        }

        // Grant read-only setting permission: can access, still no save form actions
        $ownerB->givePermissionTo('view_any_setting');
        app(CompanyAuthorizationService::class)->invalidateCache($ownerB->id);
        $this->actingAs($ownerB);
        $this->assertTrue(ManageSettings::canAccessGeneralSettings());
        $this->assertFalse(ManageSettings::canEditGeneralSettings());
        $this->assertSame([], (new ManageSettings)->getFormActions());

        // Grant explicit write permissions: form actions appear
        $ownerB->givePermissionTo(['update_setting', 'update_loan_fund', 'update_rosca_fund', 'view_asset_fund_statement']);
        app(CompanyAuthorizationService::class)->invalidateCache($ownerB->id);
        $this->assertTrue(AssetFundStatement::canAccess());
        $this->assertNotEmpty((new ManageSettings)->getFormActions());
        $this->assertNotEmpty((new LoanFundPolicyPage)->getFormActions());
        $this->assertNotEmpty((new RoscaFundPolicyPage)->getFormActions());
    }

    public function test_decision_4_supervisor_sees_company_owners_read_only_without_other_company_portfolio(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $companyD, $ownerB, $supervisorB] = $this->createOrgScenario();

        // Owner B also owns 75% of Company D
        $ownerRecordB = Owner::query()->where('user_id', $ownerB->id)->where('company_id', $companyB->id)->firstOrFail();
        $ownerRecordD = Owner::query()->create([
            'user_id' => $ownerB->id,
            'company_id' => $companyD->id,
            'ownership_percentage' => 75,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $this->actingAs($supervisorB);

        // EditCompany::getCompanyOwnersProperty() returns ONLY Company B's ownership row (no Company D leakage)
        $page = new EditCompany;
        $page->record = $companyB;
        $companyOwners = $page->getCompanyOwnersProperty();

        $this->assertSame([$ownerRecordB->id], $companyOwners->pluck('id')->all());
        $this->assertNotContains($ownerRecordD->id, $companyOwners->pluck('id')->all());

        // Supervisor cannot edit owner records or open global owners list
        $this->assertFalse(Gate::forUser($supervisorB)->allows('viewAny', Owner::class));
        $this->assertFalse(Gate::forUser($supervisorB)->allows('update', $ownerRecordB));
        $this->assertFalse(Gate::forUser($supervisorB)->allows('delete', $ownerRecordB));
    }

    public function test_decision_5_notifications_parity_ownership_protection_and_live_revocation(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $companyD, $ownerB, $supervisorB, $layer3B] = $this->createOrgScenario();

        $invoiceB = Invoice::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'invoice_number' => 'INV-N-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 500,
        ]);

        $invoiceA = Invoice::query()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'invoice_number' => 'INV-A-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 500,
        ]);

        $ownerRecordB = Owner::query()->where('user_id', $ownerB->id)->where('company_id', $companyB->id)->firstOrFail();

        $empB = $this->createEmployee($companyB, $branchB, 'Emp B');
        $assignmentB = TaskAssignment::query()->create([
            'company_id' => $companyB->id,
            'employee_id' => $empB->id,
            'assignment_date' => now()->toDateString(),
        ]);

        $escalationB = PerformanceEscalation::query()->create([
            'company_id' => $companyB->id,
            'subject_type' => PerformanceEscalation::SUBJECT_DEPARTMENT,
            'subject_id' => $layer3B->id,
            'rule_key' => PerformanceEscalationService::RULE_DEPARTMENT_OPERATIONAL,
            'status' => PerformanceEscalationStatus::OPEN->value,
            'score_at_open' => 50,
            'threshold' => 70,
            'rules_version' => 1,
            'opened_at' => now(),
        ]);

        // 1. Operational record (Invoice): Owner B and Supervisor B both eligible for B, denied for A
        $this->assertTrue(NotificationRecipientService::isUserEligibleToReceive($ownerB, $invoiceB, [], $companyB->id, $branchB->id));
        $this->assertTrue(NotificationRecipientService::isUserEligibleToReceive($supervisorB, $invoiceB, [], $companyB->id, $branchB->id));
        $this->assertFalse(NotificationRecipientService::isUserEligibleToReceive($supervisorB, $invoiceA, [], $companyA->id, $branchA->id));

        // 2. Ownership record (Owner): real Owner B eligible, Supervisor B denied
        $this->assertTrue(NotificationRecipientService::isUserEligibleToReceive($ownerB, $ownerRecordB, [], $companyB->id, null));
        $this->assertFalse(NotificationRecipientService::isUserEligibleToReceive($supervisorB, $ownerRecordB, [], $companyB->id, null));

        // 3. Protected recipient list (TaskAssignment): real Owner B eligible, Supervisor B NOT added automatically
        $taskContext = ['routing_mode' => 'task_assignment_targeted', 'expected_employee_id' => $empB->id];
        $this->assertTrue(NotificationRecipientService::isUserEligibleToReceive($ownerB, $assignmentB, [], $companyB->id, $branchB->id, context: $taskContext));
        $this->assertFalse(NotificationRecipientService::isUserEligibleToReceive($supervisorB, $assignmentB, [], $companyB->id, $branchB->id, context: $taskContext));

        // 4. Performance Escalation: Supervisor B eligible for managed Company B
        $this->assertTrue(NotificationRecipientService::isUserEligibleToReceive($supervisorB, $escalationB, [], $companyB->id, null));

        // 5. Live revocation without manual cache clear: Supervisor B immediately loses eligibility
        $layer3B->companies()->sync([]);
        $this->assertFalse(NotificationRecipientService::isUserEligibleToReceive($supervisorB, $invoiceB, [], $companyB->id, $branchB->id));
        $this->assertFalse(NotificationRecipientService::isUserEligibleToReceive($supervisorB, $escalationB, [], $companyB->id, null));
    }

    /**
     * @return array{0: Company, 1: Branch, 2: Company, 3: Branch, 4: Company, 5: User, 6: User, 7: Department}
     */
    private function createOrgScenario(): array
    {
        $companyA = Company::query()->create(['trade_name' => 'Company A', 'status' => 'active']);
        $companyB = Company::query()->create(['trade_name' => 'Company B', 'status' => 'active']);
        $companyD = Company::query()->create(['trade_name' => 'Company D', 'status' => 'active']);

        $branchA = Branch::query()->create(['company_id' => $companyA->id, 'name' => 'Branch A1', 'status' => 'active']);
        $branchB = Branch::query()->create(['company_id' => $companyB->id, 'name' => 'Branch B1', 'status' => 'active']);

        $layer1 = Department::query()->create(['name' => 'Group', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::query()->create(['name' => 'Main', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3B = Department::query()->create(['name' => 'Sub B', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $layer3B->companies()->sync([$companyB->id]);

        $ownerB = User::query()->create([
            'name' => 'Owner B',
            'email' => 'owner-b-'.Str::random(5).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);
        Owner::query()->create([
            'user_id' => $ownerB->id,
            'company_id' => $companyB->id,
            'ownership_percentage' => 100,
            'status' => 'active',
        ]);

        $supervisorB = User::query()->create([
            'name' => 'Supervisor B',
            'email' => 'sup-b-'.Str::random(5).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'status' => 'active',
        ]);
        $supEmp = Employee::query()->create([
            'user_id' => $supervisorB->id,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'department_id' => $layer3B->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);
        EmployeeDetail::query()->create([
            'employee_id' => $supEmp->id,
            'nationality' => 'Saudi',
        ]);

        return [$companyA, $branchA, $companyB, $branchB, $companyD, $ownerB, $supervisorB, $layer3B];
    }

    private function createEmployee(Company $company, Branch $branch, string $name): Employee
    {
        $user = User::query()->create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(5).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        EmployeeDetail::query()->create([
            'employee_id' => $employee->id,
            'nationality' => 'Saudi',
        ]);

        return $employee;
    }
}
