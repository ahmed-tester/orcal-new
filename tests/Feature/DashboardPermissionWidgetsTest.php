<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\PaymentItemCategory;
use App\Enums\UserType;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\DashboardModulesWidget;
use App\Filament\Widgets\FinancialStatsOverviewWidget;
use App\Filament\Widgets\NotificationsBannerWidget;
use App\Filament\Widgets\StatsOverviewWidget;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DailyJournal;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\PaymentCollectionItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\DashboardFinancialStatsService;
use App\Services\Panel\DashboardManagementStatsService;
use App\Services\Panel\DashboardModulesService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DashboardPermissionWidgetsTest extends TestCase
{
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        config(['cache.default' => 'array']);
        config(['queue.default' => 'sync']);
        Notification::fake();
        DB::purge();
        DB::reconnect('sqlite');

        $this->artisan('migrate')->assertExitCode(0);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_user_without_permissions_sees_no_stats_no_banner_and_empty_state(): void
    {
        $company = $this->createCompany();
        $user = $this->createUser(UserType::EMPLOYEE, $company);

        $this->actingAs($user);

        $this->assertFalse(StatsOverviewWidget::canView());
        $this->assertFalse(FinancialStatsOverviewWidget::canView());
        $this->assertFalse(NotificationsBannerWidget::canView());
        $this->assertSame(1, DashboardModulesWidget::getSort());

        $resolved = app(DashboardModulesService::class)->getModuleCardsAndPermissionsFallback($user);
        $this->assertSame([], $resolved['modules']);
        $this->assertNull($resolved['permissions_fallback']);

        Livewire::test(Dashboard::class)
            ->assertDontSee(__('dashboard.filters.date_filter'));

        Livewire::test(DashboardModulesWidget::class)
            ->assertSee(__('dashboard.empty.heading'));
    }

    public function test_saudi_only_permission_is_scoped_by_company_branch_and_excludes_temporary(): void
    {
        $company1 = $this->createCompany();
        $company2 = $this->createCompany();
        $branch1 = $this->createBranch($company1);
        $branch2 = $this->createBranch($company1);

        // Saudi in company1/branch1 (should count)
        $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch1), $company1, $branch1);
        // Temporary Saudi in company1/branch1 (must NOT count)
        $this->createEmployee(
            $this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch1),
            $company1,
            $branch1,
            EmploymentType::TEMPORARY
        );
        // Saudi in company1/branch2 (must NOT count for branch1 user)
        $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch2), $company1, $branch2);
        // Foreign in company1/branch1
        $this->createEmployee($this->createUser(UserType::FOREIGN_EMPLOYEE, $company1, $branch1), $company1, $branch1);
        // Saudi in company2
        $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company2), $company2);

        $viewer = $this->createUserWithEmployee(UserType::ADMIN, $company1, $branch1);
        $this->givePermissions($viewer, ['view_any_saudi_employee']);

        $this->actingAs($viewer);

        $this->assertTrue(StatsOverviewWidget::canView());
        $this->assertFalse(FinancialStatsOverviewWidget::canView());

        $stats = app(DashboardManagementStatsService::class)->getStats($viewer);
        $this->assertSame(['saudi'], array_keys($stats));
        $this->assertSame(1, $stats['saudi']['count']);

        Livewire::test(StatsOverviewWidget::class)
            ->assertSee(__('dashboard.stats.saudi_employees'))
            ->assertSee(__('dashboard.stats.saudi_employees_desc'))
            ->assertDontSee(__('dashboard.stats.total_workforce'))
            ->assertDontSee(__('dashboard.stats.foreign_employees'));
    }

    public function test_saudi_and_foreign_permissions_show_workforce_and_saudization_rate(): void
    {
        $company1 = $this->createCompany();
        $company2 = $this->createCompany();

        $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1), $company1);
        $this->createEmployee($this->createUser(UserType::FOREIGN_EMPLOYEE, $company1), $company1);
        $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company2), $company2);

        $viewer = $this->createUserWithEmployee(UserType::ADMIN, $company1);
        $this->givePermissions($viewer, ['view_any_saudi_employee', 'view_any_foreign_employee']);

        $this->actingAs($viewer);

        $stats = app(DashboardManagementStatsService::class)->getStats($viewer);
        $this->assertSame(1, $stats['saudi']['count']);
        $this->assertSame(1, $stats['foreign']['count']);
        $this->assertSame(2, $stats['workforce']['total']);
        $this->assertSame(50.0, $stats['workforce']['saudization_rate']);
    }

    public function test_branch_restricted_user_cannot_see_treasury_or_owners_and_financial_sources_are_scoped(): void
    {
        $company1 = $this->createCompany();
        $company2 = $this->createCompany();
        $branch1 = $this->createBranch($company1);
        $branch2 = $this->createBranch($company1);

        $emp1 = $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch1), $company1, $branch1);
        $emp2 = $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch2), $company1, $branch2);

        Owner::create([
            'user_id' => $this->createUser(UserType::OWNER, $company1)->id,
            'company_id' => $company1->id,
            'name' => 'Owner 1',
            'ownership_percentage' => 100,
        ]);

        $item = PaymentCollectionItem::create([
            'company_id' => $company1->id,
            'main_item' => PaymentItemCategory::cases()[0],
            'sub_item' => 'Sub Item 1',
            'service_price' => 5000,
        ]);

        TreasuryTransaction::create([
            'company_id' => $company1->id,
            'payment_collection_item_id' => $item->id,
            'transaction_type' => 'incoming',
            'amount' => 5000,
            'balance_after' => 5000,
            'transaction_date' => now()->toDateString(),
            'description' => 'Tx 1',
        ]);

        Invoice::create([
            'company_id' => $company1->id,
            'branch_id' => $branch1->id,
            'employee_id' => $emp1->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 1000,
            'paid_amount' => 400,
        ]);

        Invoice::create([
            'company_id' => $company1->id,
            'branch_id' => $branch2->id,
            'employee_id' => $emp2->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 2000,
            'paid_amount' => 900,
        ]);

        PayrollRecord::create([
            'company_id' => $company1->id,
            'employee_id' => $emp1->id,
            'payroll_month' => now()->startOfMonth()->toDateString(),
            'operation_type' => 'payroll',
            'basic_salary' => 3000,
            'net_amount' => 3000,
            'paid_amount' => 1200,
        ]);

        PayrollRecord::create([
            'company_id' => $company1->id,
            'employee_id' => $emp2->id,
            'payroll_month' => now()->startOfMonth()->toDateString(),
            'operation_type' => 'payroll',
            'basic_salary' => 4000,
            'net_amount' => 4000,
            'paid_amount' => 4000,
        ]);

        $viewer = $this->createUserWithEmployee(UserType::ADMIN, $company1, $branch1);
        $this->givePermissions($viewer, [
            'view_any_owner',
            'view_any_treasury_transaction',
            'view_any_invoice',
            'view_any_payroll_record',
        ]);

        $this->actingAs($viewer);

        $mgmt = app(DashboardManagementStatsService::class)->getStats($viewer);
        $this->assertArrayNotHasKey('owners', $mgmt);

        $fin = app(DashboardFinancialStatsService::class)->getStats($viewer);
        $this->assertArrayNotHasKey('treasury', $fin);
        $this->assertSame(400.0, $fin['revenue']['total']);
        $this->assertTrue($fin['revenue']['has_invoices']);
        $this->assertFalse($fin['revenue']['has_journals']);
        $this->assertSame(1200.0, $fin['payroll']['paid']);
        $this->assertSame(1800.0, $fin['payroll']['remaining']);
    }

    public function test_empty_company_scope_never_falls_back_to_all_records(): void
    {
        $company = $this->createCompany();
        $item = PaymentCollectionItem::create([
            'company_id' => $company->id,
            'main_item' => PaymentItemCategory::cases()[0],
            'sub_item' => 'Sub Item 2',
            'service_price' => 9000,
        ]);

        TreasuryTransaction::create([
            'company_id' => $company->id,
            'payment_collection_item_id' => $item->id,
            'transaction_type' => 'incoming',
            'amount' => 9000,
            'balance_after' => 9000,
            'transaction_date' => now()->toDateString(),
            'description' => 'Tx',
        ]);

        $viewer = $this->createUser(UserType::EMPLOYEE, null, null);
        $this->givePermissions($viewer, ['view_any_treasury_transaction', 'view_any_company']);

        $this->actingAs($viewer);

        $this->assertFalse(StatsOverviewWidget::canView());
        $this->assertFalse(FinancialStatsOverviewWidget::canView());
        $this->assertSame([], app(DashboardManagementStatsService::class)->getStats($viewer));
        $this->assertSame([], app(DashboardFinancialStatsService::class)->getStats($viewer));
    }

    public function test_owner_department_company_requires_actual_spatie_permission(): void
    {
        $ownedCompany = $this->createCompany();
        $deptCompany = $this->createCompany();

        $department = Department::create([
            'name' => 'Dept A',
            'code' => 'DEP1-001',
        ]);
        $department->companies()->attach($deptCompany->id);

        $ownerUser = $this->createUser(UserType::OWNER, $ownedCompany);
        Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $ownedCompany->id,
            'name' => 'Owner',
            'ownership_percentage' => 100,
        ]);
        $ownerEmp = $this->createEmployee($ownerUser, $ownedCompany);
        $ownerEmp->update(['department_id' => $department->id]);

        $this->actingAs($ownerUser);

        $statsWithoutPerm = app(DashboardManagementStatsService::class)->getStats($ownerUser);
        $this->assertSame(1, $statsWithoutPerm['companies']['count']);

        $this->givePermissions($ownerUser, ['view_any_company']);
        $ownerUser->refresh();
        app()->forgetScopedInstances();

        $statsWithPerm = app(DashboardManagementStatsService::class)->getStats($ownerUser);
        $this->assertSame(2, $statsWithPerm['companies']['count']);
    }

    public function test_daily_journal_only_and_installment_payment_only_render_separately(): void
    {
        $company = $this->createCompany();
        $emp = $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company), $company);

        DailyJournal::create([
            'company_id' => $company->id,
            'employee_id' => $emp->id,
            'entry_date' => now()->toDateString(),
            'sales' => 750,
        ]);

        $inst = Installment::create([
            'company_id' => $company->id,
            'employee_id' => $emp->id,
            'installment_date' => now()->toDateString(),
            'total_amount' => 1000,
            'paid_amount' => 250,
            'remaining_amount' => 750,
        ]);

        InstallmentPayment::create([
            'company_id' => $company->id,
            'installment_id' => $inst->id,
            'employee_id' => $emp->id,
            'payment_date' => now()->toDateString(),
            'amount' => 250,
        ]);

        $viewer = $this->createUserWithEmployee(UserType::ADMIN, $company);
        $this->givePermissions($viewer, ['view_any_daily_journal', 'view_any_installment_payment']);

        $this->actingAs($viewer);

        $fin = app(DashboardFinancialStatsService::class)->getStats($viewer);
        $this->assertFalse($fin['revenue']['has_invoices']);
        $this->assertTrue($fin['revenue']['has_journals']);
        $this->assertSame(750.0, $fin['revenue']['total']);
        $this->assertSame('payments_only', $fin['installments']['mode']);
        $this->assertSame(250.0, $fin['installments']['collected']);

        Livewire::test(FinancialStatsOverviewWidget::class)
            ->assertSee(__('dashboard.stats.daily_sales'))
            ->assertSee(__('dashboard.stats.installment_payments_total'))
            ->assertDontSee(__('dashboard.stats.treasury_balance'));
    }

    public function test_notifications_banner_is_restricted_to_super_admin(): void
    {
        $company = $this->createCompany();
        $user = $this->createUser(UserType::EMPLOYEE, $company);
        $this->givePermissions($user, ['view_notifications_report']);

        $this->actingAs($user);
        $this->assertFalse(NotificationsBannerWidget::canView());

        $superAdmin = $this->createUser(UserType::SUPER_ADMIN, $company);
        $this->actingAs($superAdmin);
        $this->assertTrue(NotificationsBannerWidget::canView());
    }

    public function test_shortcuts_and_my_permissions_fallback_and_dynamic_revocation(): void
    {
        $company = $this->createCompany();

        // 1. User with create_leave only -> gets create leave shortcut
        $leaveCreator = $this->createUser(UserType::EMPLOYEE, $company);
        $this->givePermissions($leaveCreator, ['create_leave']);
        $this->actingAs($leaveCreator);

        $resolvedLeave = app(DashboardModulesService::class)->getModuleCardsAndPermissionsFallback($leaveCreator);
        $keys = array_column($resolvedLeave['modules'], 'key');
        $this->assertContains('leaves_create', $keys);
        $this->assertNull($resolvedLeave['permissions_fallback']);

        // 1b. User with create_attendance only -> gets attendance_create module card
        $attendanceCreator = $this->createUser(UserType::EMPLOYEE, $company);
        $this->givePermissions($attendanceCreator, ['create_attendance']);
        $this->actingAs($attendanceCreator);

        $resolvedAttendance = app(DashboardModulesService::class)->getModuleCardsAndPermissionsFallback($attendanceCreator);
        $attendanceKeys = array_column($resolvedAttendance['modules'], 'key');
        $this->assertContains('attendance_create', $attendanceKeys);

        // 2. User with record-only permission (update_invoice) -> gets My Permissions fallback
        $recordOnlyUser = $this->createUser(UserType::EMPLOYEE, $company);
        $this->givePermissions($recordOnlyUser, ['update_invoice']);
        $this->actingAs($recordOnlyUser);

        $resolvedFallback = app(DashboardModulesService::class)->getModuleCardsAndPermissionsFallback($recordOnlyUser);
        $this->assertSame([], $resolvedFallback['modules']);
        $this->assertNotNull($resolvedFallback['permissions_fallback']);
        $this->assertNotEmpty($resolvedFallback['permissions_fallback']['permissions']);

        Livewire::test(DashboardModulesWidget::class)
            ->assertSee(__('dashboard.my_permissions.heading'));

        // 3. Revoke permission dynamically -> stats/access immediately denied
        $saudiViewer = $this->createUserWithEmployee(UserType::ADMIN, $company);
        $this->givePermissions($saudiViewer, ['view_any_saudi_employee']);
        $this->actingAs($saudiViewer);
        $this->assertTrue(StatsOverviewWidget::canView());

        $saudiViewer->revokePermissionTo('view_any_saudi_employee');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $saudiViewer->refresh();
        app()->forgetScopedInstances();
        $this->actingAs($saudiViewer);

        $this->assertFalse(StatsOverviewWidget::canView());
        $this->assertSame([], app(DashboardManagementStatsService::class)->getStats($saudiViewer));
    }

    public function test_combined_revenue_for_owner_uses_common_intersected_company_scope(): void
    {
        $ownedCompany = $this->createCompany();
        $deptCompany = $this->createCompany();

        $department = Department::create([
            'name' => 'Dept Rev',
            'code' => 'DEP1-REV',
        ]);
        $department->companies()->attach($deptCompany->id);

        $ownerUser = $this->createUser(UserType::OWNER, $ownedCompany);
        Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $ownedCompany->id,
            'name' => 'Owner Rev',
            'ownership_percentage' => 100,
        ]);
        $ownerEmp = $this->createEmployee($ownerUser, $ownedCompany);
        $ownerEmp->update(['department_id' => $department->id]);

        // Owner has Spatie permission for invoices (so invoices cover owned + dept),
        // but NOT for daily journals (so journals cover owned only).
        $this->givePermissions($ownerUser, ['view_any_invoice']);

        $empOwned = $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $ownedCompany), $ownedCompany);
        $empDept = $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $deptCompany), $deptCompany);

        Invoice::create([
            'company_id' => $ownedCompany->id,
            'employee_id' => $empOwned->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 500,
            'paid_amount' => 500,
        ]);

        Invoice::create([
            'company_id' => $deptCompany->id,
            'employee_id' => $empDept->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 900,
            'paid_amount' => 900,
        ]);

        DailyJournal::create([
            'company_id' => $ownedCompany->id,
            'employee_id' => $empOwned->id,
            'entry_date' => now()->toDateString(),
            'sales' => 200,
        ]);

        DailyJournal::create([
            'company_id' => $deptCompany->id,
            'employee_id' => $empDept->id,
            'entry_date' => now()->toDateString(),
            'sales' => 300,
        ]);

        $this->actingAs($ownerUser);

        $fin = app(DashboardFinancialStatsService::class)->getStats($ownerUser);
        $this->assertTrue($fin['revenue']['has_invoices']);
        $this->assertTrue($fin['revenue']['has_journals']);
        // Must use common scope ($ownedCompany only): 500 + 200 = 700 (NOT 500+900+200 = 1600)
        $this->assertSame(500.0, $fin['revenue']['invoices_paid']);
        $this->assertSame(200.0, $fin['revenue']['daily_sales']);
        $this->assertSame(700.0, $fin['revenue']['total']);

        // Non-string filter values must not throw TypeError
        $safeFin = app(DashboardFinancialStatsService::class)->getStats($ownerUser, ['invalid'], 12345);
        $this->assertSame(700.0, $safeFin['revenue']['total']);

        // Also verify modules section is collapsed by default when stats are present
        Livewire::test(DashboardModulesWidget::class)
            ->assertSeeHtml('aria-expanded="false"');
    }

    public function test_dashboard_access_service_is_scoped_and_avoids_duplicate_scope_queries_in_same_request(): void
    {
        $company = $this->createCompany();
        $branch = $this->createBranch($company);
        $user = $this->createUserWithEmployee(UserType::ADMIN, $company, $branch);
        $this->givePermissions($user, [
            'view_any_saudi_employee',
            'view_any_foreign_employee',
            'view_any_invoice',
            'view_any_daily_journal',
            'view_any_payroll_record',
            'view_any_installment',
        ]);

        $this->actingAs($user);

        // Same instance must be shared within the request
        $this->assertSame(
            app(DashboardAccessService::class),
            app(DashboardAccessService::class)
        );

        DB::flushQueryLog();
        DB::enableQueryLog();

        StatsOverviewWidget::canView();
        FinancialStatsOverviewWidget::canView();
        app(DashboardManagementStatsService::class)->getStats($user);
        app(DashboardFinancialStatsService::class)->getStats($user);

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $branchLookupQueries = array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'from "branches"') && str_contains($sql, '"company_id"')
        );

        // Branch company lookup must execute at most once across all 4 calls in the same request
        $this->assertCount(1, $branchLookupQueries);
    }

    private function createCompany(): Company
    {
        $this->seq++;

        return Company::create([
            'name' => 'Company '.$this->seq,
            'trade_name' => 'Trade '.$this->seq,
            'commercial_registration' => 'CR-'.$this->seq,
        ]);
    }

    private function createBranch(Company $company): Branch
    {
        $this->seq++;

        return Branch::create([
            'company_id' => $company->id,
            'name' => 'Branch '.$this->seq,
            'code' => 'BR-'.$this->seq,
        ]);
    }

    private function createUser(UserType $type, ?Company $company = null, ?Branch $branch = null): User
    {
        $this->seq++;

        return User::create([
            'name' => 'User '.$this->seq,
            'email' => 'user'.$this->seq.'@example.test',
            'password' => bcrypt('password'),
            'user_type' => $type,
        ]);
    }

    private function createUserWithEmployee(UserType $type, Company $company, ?Branch $branch = null): User
    {
        $user = $this->createUser($type, $company, $branch);
        $this->createEmployee($user, $company, $branch);

        return $user->fresh();
    }

    private function createEmployee(
        User $user,
        Company $company,
        ?Branch $branch = null,
        EmploymentType $employmentType = EmploymentType::FULL_TIME,
    ): Employee {
        $this->seq++;

        return Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'name' => 'Employee '.$this->seq,
            'employee_number' => 'EMP-'.$this->seq,
            'employment_type' => $employmentType,
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function givePermissions(User $user, array $permissions): void
    {
        foreach ($permissions as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }

        $user->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
