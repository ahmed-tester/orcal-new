<?php

namespace Tests\Feature;

use App\Enums\AssetFundStatus;
use App\Enums\AssetFundVoucherType;
use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\PaymentItemCategory;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AssetStatsOverviewWidget;
use App\Filament\Widgets\DashboardEmptyStateWidget;
use App\Filament\Widgets\DashboardPermissionsStatWidget;
use App\Filament\Widgets\FinancialStatsOverviewWidget;
use App\Filament\Widgets\OverviewOperationalStatsWidget;
use App\Filament\Widgets\StatsOverviewWidget;
use App\Filament\Widgets\TaskStatsOverviewWidget;
use App\Models\AssetFund;
use App\Models\AssetFundVoucher;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DailyJournal;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\PaymentCollectionItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\DashboardFinancialStatsService;
use App\Services\Panel\DashboardManagementStatsService;
use App\Services\Panel\DashboardOperationalStatsService;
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
        $this->assertFalse(DashboardPermissionsStatWidget::canView());
        $this->assertTrue(DashboardEmptyStateWidget::canView());

        Livewire::test(Dashboard::class)
            ->assertDontSee(__('dashboard.filters.date_filter'))
            ->assertSee(__('dashboard.empty.heading'));

        Livewire::test(DashboardEmptyStateWidget::class)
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
        $this->assertArrayNotHasKey('daily_journals', $fin);
        $this->assertSame(400.0, $fin['revenue']['total']);
        $this->assertSame(400.0, $fin['revenue']['invoices_paid']);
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
            'paid_amount' => 0,
            'remaining_amount' => 1000,
        ]);

        // Seed a historical payment for the read-only dashboard totals.
        DB::table('installments')->where('id', $inst->id)->update(['paid_amount' => 250, 'remaining_amount' => 750]);
        DB::table('installment_payments')->insert([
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
        $this->assertArrayNotHasKey('revenue', $fin);
        $this->assertSame(750.0, $fin['daily_journals']['sales']);
        $this->assertSame(0.0, $fin['daily_journals']['purchases']);
        $this->assertSame(750.0, $fin['daily_journals']['net']);
        $this->assertSame('payments_only', $fin['installments']['mode']);
        $this->assertSame(250.0, $fin['installments']['collected']);

        Livewire::test(FinancialStatsOverviewWidget::class)
            ->assertSee(__('dashboard.stats.daily_journals'))
            ->assertSee(__('dashboard.stats.installment_payments_total'))
            ->assertDontSee(__('dashboard.stats.invoices_revenue'))
            ->assertDontSee(__('dashboard.stats.treasury_balance'));
    }

    public function test_my_permissions_fallback_and_dynamic_revocation(): void
    {
        $company = $this->createCompany();

        // 1. User with record-only permission (update_invoice) and no employee -> gets My Permissions count card
        $recordOnlyUser = $this->createUser(UserType::EMPLOYEE, $company);
        $this->givePermissions($recordOnlyUser, ['update_invoice']);
        $this->actingAs($recordOnlyUser);

        $this->assertFalse(app(DashboardAccessService::class)->hasAnyDashboardStat($recordOnlyUser));
        $this->assertTrue(DashboardPermissionsStatWidget::canView());
        $this->assertFalse(DashboardEmptyStateWidget::canView());

        Livewire::test(DashboardPermissionsStatWidget::class)
            ->assertSee(__('dashboard.my_permissions.heading'))
            ->assertSee('1');

        // 2. Revoke permission dynamically -> stats/access immediately denied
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

    public function test_invoices_revenue_and_daily_journals_render_as_separate_cards_with_independent_scopes(): void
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

        // Owner has Spatie permission for invoices (so invoices cover owned + dept = 1400),
        // but NOT for daily journals (so journals cover owned only = 200 sales, 50 purchases, 150 net).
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
            'purchases' => 50,
        ]);

        DailyJournal::create([
            'company_id' => $deptCompany->id,
            'employee_id' => $empDept->id,
            'entry_date' => now()->toDateString(),
            'sales' => 300,
            'purchases' => 100,
        ]);

        $this->actingAs($ownerUser);

        $fin = app(DashboardFinancialStatsService::class)->getStats($ownerUser);
        $this->assertSame(1400.0, $fin['revenue']['invoices_paid']);
        $this->assertSame(1400.0, $fin['revenue']['total']);
        $this->assertSame(200.0, $fin['daily_journals']['sales']);
        $this->assertSame(50.0, $fin['daily_journals']['purchases']);
        $this->assertSame(150.0, $fin['daily_journals']['net']);

        Livewire::test(FinancialStatsOverviewWidget::class)
            ->assertSee(__('dashboard.stats.invoices_revenue'))
            ->assertSee('1,400.00')
            ->assertSee(__('dashboard.stats.daily_journals'))
            ->assertSee('200.00');

        // Date range filtering updates both cards independently with their period titles
        $periodFin = app(DashboardFinancialStatsService::class)->getStats(
            $ownerUser,
            now()->toDateString(),
            now()->toDateString(),
        );
        $this->assertTrue($periodFin['revenue']['has_period']);
        $this->assertTrue($periodFin['daily_journals']['has_period']);
        $this->assertSame(1400.0, $periodFin['revenue']['total']);
        $this->assertSame(200.0, $periodFin['daily_journals']['sales']);

        Livewire::test(FinancialStatsOverviewWidget::class, [
            'pageFilters' => [
                'startDate' => now()->toDateString(),
                'endDate' => now()->toDateString(),
            ],
        ])
            ->assertSee(__('dashboard.stats.period_invoices_revenue'))
            ->assertSee(__('dashboard.stats.period_daily_journals'));

        // Non-string filter values must not throw TypeError
        $safeFin = app(DashboardFinancialStatsService::class)->getStats($ownerUser, ['invalid'], 12345);
        $this->assertSame(1400.0, $safeFin['revenue']['total']);
        $this->assertSame(200.0, $safeFin['daily_journals']['sales']);
    }

    public function test_paid_invoices_card_excludes_document_renewal_expenses(): void
    {
        $company = $this->createCompany();
        $viewer = $this->createUserWithEmployee(UserType::SAUDI_EMPLOYEE, $company);
        $this->givePermissions($viewer, ['view_any_invoice']);
        $this->actingAs($viewer);

        Invoice::create([
            'company_id' => $company->id,
            'employee_id' => $viewer->employee->id,
            'issue_date' => today()->toDateString(),
            'total_amount' => 1000,
            'paid_amount' => 1000,
        ]);

        Invoice::create([
            'company_id' => $company->id,
            'employee_id' => $viewer->employee->id,
            'issue_date' => today()->toDateString(),
            'total_amount' => 300,
            'paid_amount' => 300,
            'metadata' => ['document_purpose' => Invoice::PURPOSE_RENEWAL_EXPENSE],
        ]);

        Livewire::test(FinancialStatsOverviewWidget::class, ['onlyKeys' => ['revenue']])
            ->assertSee(__('dashboard.stats.invoices_revenue'))
            ->assertSee('1,000.00')
            ->assertDontSee('1,300.00');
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

    public function test_temporary_employees_stat_is_scoped_and_excludes_inactive(): void
    {
        $company1 = $this->createCompany();
        $company2 = $this->createCompany();
        $branch1 = $this->createBranch($company1);
        $branch2 = $this->createBranch($company1);

        // Active temporary in company1/branch1 (counts)
        $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch1), $company1, $branch1, EmploymentType::TEMPORARY);
        // Inactive temporary in company1/branch1 (must NOT count)
        $inactiveTemp = $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch1), $company1, $branch1, EmploymentType::TEMPORARY);
        $inactiveTemp->update(['status' => GeneralStatus::INACTIVE]);
        // Permanent employee in company1/branch1 (must NOT count)
        $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch1), $company1, $branch1, EmploymentType::FULL_TIME);
        // Active temporary in company1/branch2 (outside branch1)
        $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch2), $company1, $branch2, EmploymentType::TEMPORARY);
        // Active temporary in company2
        $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company2), $company2, null, EmploymentType::TEMPORARY);

        $viewer = $this->createUserWithEmployee(UserType::ADMIN, $company1, $branch1);
        $viewer->update(['branch_id' => $branch1->id]);
        $this->givePermissions($viewer, ['view_any_temporary_employee']);
        $this->actingAs($viewer);

        $stats = app(DashboardManagementStatsService::class)->getStats($viewer);
        $this->assertArrayHasKey('temporary_employees', $stats);
        $this->assertSame(1, $stats['temporary_employees']['count']);
        $this->assertArrayNotHasKey('saudi', $stats);
    }

    public function test_my_open_tasks_and_task_bank_stats(): void
    {
        $company = $this->createCompany();
        $saudiUser = $this->createUserWithEmployee(UserType::SAUDI_EMPLOYEE, $company);
        $otherUser = $this->createUserWithEmployee(UserType::SAUDI_EMPLOYEE, $company);
        $this->givePermissions($saudiUser, ['view_any_task']);

        $activeTask = Task::create([
            'task_code' => 'TSK-1',
            'name' => 'Active Task',
            'default_weight' => 10,
            'status' => GeneralStatus::ACTIVE,
        ]);
        Task::create([
            'task_code' => 'TSK-2',
            'name' => 'Inactive Task',
            'default_weight' => 10,
            'status' => GeneralStatus::INACTIVE,
        ]);

        $assignment = TaskAssignment::create([
            'company_id' => $company->id,
            'employee_id' => $saudiUser->employee->id,
            'assignment_date' => today()->toDateString(),
        ]);
        // Open + overdue
        TaskAssignmentItem::create([
            'task_assignment_id' => $assignment->id,
            'task_id' => $activeTask->id,
            'weight' => 5,
            'status' => TaskStatus::PENDING,
            'due_date' => today()->subDay()->toDateString(),
        ]);
        // Open + not overdue
        TaskAssignmentItem::create([
            'task_assignment_id' => $assignment->id,
            'task_id' => $activeTask->id,
            'weight' => 5,
            'status' => TaskStatus::IN_PROGRESS,
            'due_date' => today()->addDay()->toDateString(),
        ]);
        // Completed (must NOT count)
        TaskAssignmentItem::create([
            'task_assignment_id' => $assignment->id,
            'task_id' => $activeTask->id,
            'weight' => 5,
            'requires_review' => false,
            'status' => TaskStatus::COMPLETED,
        ]);

        // Another employee's assignment (must NOT count for saudiUser)
        $otherAssignment = TaskAssignment::create([
            'company_id' => $company->id,
            'employee_id' => $otherUser->employee->id,
            'assignment_date' => today()->toDateString(),
        ]);
        TaskAssignmentItem::create([
            'task_assignment_id' => $otherAssignment->id,
            'task_id' => $activeTask->id,
            'weight' => 5,
            'status' => TaskStatus::PENDING,
        ]);

        $this->actingAs($saudiUser);
        $ops = app(DashboardOperationalStatsService::class)->getStats($saudiUser, ['my_tasks', 'task_bank']);

        $this->assertSame('tasks', $ops['my_tasks']['mode']);
        $this->assertSame(2, $ops['my_tasks']['open']);
        $this->assertSame(1, $ops['my_tasks']['overdue']);
        $this->assertSame(1, $ops['task_bank']['count']);

        Livewire::test(TaskStatsOverviewWidget::class)
            ->assertSee(__('dashboard.stats.my_open_tasks'))
            ->assertSee(__('dashboard.stats.task_bank'));
    }

    public function test_open_task_assignments_stat_is_scoped_by_company_and_branch(): void
    {
        $company1 = $this->createCompany();
        $company2 = $this->createCompany();
        $branch1 = $this->createBranch($company1);
        $branch2 = $this->createBranch($company1);

        $empB1 = $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch1), $company1, $branch1);
        $empB2 = $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company1, $branch2), $company1, $branch2);
        $empC2 = $this->createEmployee($this->createUser(UserType::SAUDI_EMPLOYEE, $company2), $company2);

        $task = Task::create([
            'task_code' => 'TSK-TA-1',
            'name' => 'Task',
            'default_weight' => 10,
            'status' => GeneralStatus::ACTIVE,
        ]);

        // Branch 1: 1 overdue + 1 open + 1 completed (2 open, 1 overdue)
        $aB1 = TaskAssignment::create(['company_id' => $company1->id, 'employee_id' => $empB1->id, 'assignment_date' => today()->toDateString()]);
        TaskAssignmentItem::create(['task_assignment_id' => $aB1->id, 'task_id' => $task->id, 'weight' => 5, 'status' => TaskStatus::PENDING, 'due_date' => today()->subDay()->toDateString()]);
        TaskAssignmentItem::create(['task_assignment_id' => $aB1->id, 'task_id' => $task->id, 'weight' => 5, 'status' => TaskStatus::IN_PROGRESS, 'due_date' => today()->addDay()->toDateString()]);
        TaskAssignmentItem::create(['task_assignment_id' => $aB1->id, 'task_id' => $task->id, 'weight' => 5, 'requires_review' => false, 'status' => TaskStatus::COMPLETED]);

        // Branch 2 & Company 2 (must NOT count for branch1-restricted viewer)
        $aB2 = TaskAssignment::create(['company_id' => $company1->id, 'employee_id' => $empB2->id, 'assignment_date' => today()->toDateString()]);
        TaskAssignmentItem::create(['task_assignment_id' => $aB2->id, 'task_id' => $task->id, 'weight' => 5, 'status' => TaskStatus::PENDING]);
        $aC2 = TaskAssignment::create(['company_id' => $company2->id, 'employee_id' => $empC2->id, 'assignment_date' => today()->toDateString()]);
        TaskAssignmentItem::create(['task_assignment_id' => $aC2->id, 'task_id' => $task->id, 'weight' => 5, 'status' => TaskStatus::PENDING]);

        $viewer = $this->createUserWithEmployee(UserType::ADMIN, $company1, $branch1);
        $viewer->update(['branch_id' => $branch1->id]);
        $this->givePermissions($viewer, ['view_any_task_assignment']);
        $this->actingAs($viewer);

        $ops = app(DashboardOperationalStatsService::class)->getStats($viewer, ['task_assignments']);
        $this->assertSame(2, $ops['task_assignments']['open']);
        $this->assertSame(1, $ops['task_assignments']['overdue']);

        Livewire::test(TaskStatsOverviewWidget::class)
            ->assertSee(__('dashboard.stats.open_task_assignments'))
            ->assertDontSee(__('dashboard.stats.task_bank'));
    }

    public function test_foreign_employee_my_open_services_requires_permission_and_scopes_to_self(): void
    {
        $company = $this->createCompany();
        $foreignUser = $this->createUserWithEmployee(UserType::FOREIGN_EMPLOYEE, $company);
        $otherForeign = $this->createUserWithEmployee(UserType::FOREIGN_EMPLOYEE, $company);

        $service = Service::create([
            'name' => 'Visa Service',
            'code' => 'SRV-1',
            'default_price' => 100,
        ]);

        // Active overdue personal transaction (should count when permitted)
        ServiceTransaction::create([
            'transaction_number' => 'ST-1',
            'company_id' => $company->id,
            'service_id' => $service->id,
            'executed_by' => $foreignUser->employee->id,
            'transaction_date' => today()->toDateString(),
            'due_date' => today()->subDays(2)->toDateString(),
            'service_status' => 'active',
        ]);
        // Cancelled personal transaction (must NOT count)
        ServiceTransaction::create([
            'transaction_number' => 'ST-2',
            'company_id' => $company->id,
            'service_id' => $service->id,
            'executed_by' => $foreignUser->employee->id,
            'transaction_date' => today()->toDateString(),
            'service_status' => 'active',
            'metadata' => ['status' => 'cancelled'],
        ]);
        // Another employee's transaction (must NOT count)
        ServiceTransaction::create([
            'transaction_number' => 'ST-3',
            'company_id' => $company->id,
            'service_id' => $service->id,
            'executed_by' => $otherForeign->employee->id,
            'transaction_date' => today()->toDateString(),
            'service_status' => 'active',
        ]);

        // Without view_any_service_transaction -> denied
        $this->actingAs($foreignUser);
        $this->assertFalse(app(DashboardAccessService::class)->canViewMyTasksStat($foreignUser));
        $this->assertSame([], app(DashboardOperationalStatsService::class)->getStats($foreignUser, ['my_tasks']));

        // With view_any_service_transaction -> shows personal services only
        $this->givePermissions($foreignUser, ['view_any_service_transaction']);
        app()->forgetScopedInstances();
        $this->actingAs($foreignUser);

        $ops = app(DashboardOperationalStatsService::class)->getStats($foreignUser, ['my_tasks']);
        $this->assertSame('services', $ops['my_tasks']['mode']);
        $this->assertSame(1, $ops['my_tasks']['open']);
        $this->assertSame(1, $ops['my_tasks']['overdue']);

        // With view_any_service_transaction but empty company/branch scope -> falls back to My Permissions instead of blank dashboard
        $unscopedForeign = $this->createUser(UserType::FOREIGN_EMPLOYEE);
        Employee::create([
            'user_id' => $unscopedForeign->id,
            'company_id' => null,
            'branch_id' => null,
            'name' => 'Unscoped Foreign',
            'employee_number' => 'EMP-UNSCOPED',
            'employment_type' => EmploymentType::FULL_TIME,
        ]);
        $this->givePermissions($unscopedForeign, ['view_any_service_transaction']);
        app()->forgetScopedInstances();
        $this->actingAs($unscopedForeign);

        $this->assertFalse(app(DashboardAccessService::class)->canViewMyTasksStat($unscopedForeign));
        $this->assertFalse(app(DashboardAccessService::class)->hasAnyDashboardStat($unscopedForeign));
        $this->assertTrue(DashboardPermissionsStatWidget::canView());

        Livewire::test(Dashboard::class)
            ->assertSee(__('dashboard.my_permissions.heading'));
    }

    public function test_asset_funds_and_movement_respect_separate_permissions_and_accessible_scope(): void
    {
        $company = $this->createCompany();
        $managerUser = $this->createUserWithEmployee(UserType::ADMIN, $company);
        $otherUser = $this->createUserWithEmployee(UserType::ADMIN, $company);

        $accessibleFund = AssetFund::create([
            'fund_number' => 'AF-001',
            'fund_name' => 'Accessible Fund',
            'established_date' => now()->toDateString(),
            'manager_employee_id' => $managerUser->employee->id,
            'status' => AssetFundStatus::ACTIVE,
        ]);
        $inaccessibleFund = AssetFund::create([
            'fund_number' => 'AF-002',
            'fund_name' => 'Other Fund',
            'established_date' => now()->toDateString(),
            'manager_employee_id' => $otherUser->employee->id,
            'status' => AssetFundStatus::ACTIVE,
        ]);
        AssetFund::create([
            'fund_number' => 'AF-003',
            'fund_name' => 'Closed Accessible Fund',
            'established_date' => now()->toDateString(),
            'manager_employee_id' => $managerUser->employee->id,
            'status' => AssetFundStatus::CLOSED,
        ]);

        // This month vouchers on accessible fund: 1 deposit, 1 withdrawal
        AssetFundVoucher::create([
            'asset_fund_id' => $accessibleFund->id,
            'voucher_number' => 'AFV-1',
            'type' => AssetFundVoucherType::DEPOSIT,
            'voucher_date' => now()->toDateString(),
            'total_amount' => 1000,
        ]);
        AssetFundVoucher::create([
            'asset_fund_id' => $accessibleFund->id,
            'voucher_number' => 'AFV-2',
            'type' => AssetFundVoucherType::WITHDRAWAL,
            'voucher_date' => now()->toDateString(),
            'total_amount' => 250,
        ]);
        // Previous month voucher on accessible fund (must NOT count in this month)
        AssetFundVoucher::create([
            'asset_fund_id' => $accessibleFund->id,
            'voucher_number' => 'AFV-3',
            'type' => AssetFundVoucherType::DEPOSIT,
            'voucher_date' => now()->subMonth()->toDateString(),
            'total_amount' => 500,
        ]);
        // This month voucher on inaccessible fund (must NOT count)
        AssetFundVoucher::create([
            'asset_fund_id' => $inaccessibleFund->id,
            'voucher_number' => 'AFV-4',
            'type' => AssetFundVoucherType::DEPOSIT,
            'voucher_date' => now()->toDateString(),
            'total_amount' => 900,
        ]);

        // 1. Only view_any_asset_fund -> sees asset_funds (1), NOT asset_fund_movement
        $this->givePermissions($managerUser, ['view_any_asset_fund']);
        $this->actingAs($managerUser);
        $opsFundsOnly = app(DashboardOperationalStatsService::class)->getStats($managerUser);
        $this->assertSame(1, $opsFundsOnly['asset_funds']['count']);
        $this->assertArrayNotHasKey('asset_fund_movement', $opsFundsOnly);

        // 2. Grant view_asset_fund_statement -> sees movement for accessible fund this month only (1 deposit, 1 withdrawal)
        $this->givePermissions($managerUser, ['view_asset_fund_statement']);
        app()->forgetScopedInstances();
        $this->actingAs($managerUser);
        $opsWithMovement = app(DashboardOperationalStatsService::class)->getStats($managerUser);
        $this->assertSame(1, $opsWithMovement['asset_fund_movement']['deposits']);
        $this->assertSame(1, $opsWithMovement['asset_fund_movement']['withdrawals']);
        $this->assertSame(2, $opsWithMovement['asset_fund_movement']['total']);

        Livewire::test(AssetStatsOverviewWidget::class)
            ->assertSee(__('dashboard.stats.asset_funds'))
            ->assertSee(__('dashboard.stats.asset_fund_movement'));
    }

    public function test_tabbed_dashboard_limits_overview_to_six_cards_and_skips_closed_tab_queries(): void
    {
        $company = $this->createCompany();
        $superAdmin = $this->createUserWithEmployee(UserType::SUPER_ADMIN, $company);
        $this->actingAs($superAdmin);

        $access = app(DashboardAccessService::class);
        $tabs = $access->getAvailableTabs($superAdmin);
        $this->assertSame(['overview', 'employees', 'tasks', 'finance_assets'], $tabs);
        $overviewCardKeys = $access->getOverviewCardKeys($superAdmin);
        $this->assertCount(6, $overviewCardKeys);
        $this->assertContains('daily_journals', $overviewCardKeys);

        // Verify polling intervals: only FinancialStatsOverviewWidget has 10s polling
        $this->assertSame('10s', (new \ReflectionProperty(FinancialStatsOverviewWidget::class, 'pollingInterval'))->getValue(new FinancialStatsOverviewWidget));
        foreach ([
            StatsOverviewWidget::class,
            TaskStatsOverviewWidget::class,
            AssetStatsOverviewWidget::class,
            OverviewOperationalStatsWidget::class,
            DashboardPermissionsStatWidget::class,
        ] as $widgetClass) {
            $this->assertNull((new \ReflectionProperty($widgetClass, 'pollingInterval'))->getValue(new $widgetClass));
        }

        // Open overview tab: should show date filter, no shortcuts, and NOT query asset_fund_vouchers
        DB::flushQueryLog();
        DB::enableQueryLog();
        $component = Livewire::test(Dashboard::class)
            ->assertSet('activeTab', 'overview')
            ->assertSee(__('dashboard.tabs.overview'))
            ->assertSee(__('dashboard.filters.date_filter'))
            ->assertDontSee('اختصارات الوحدات والخدمات');
        $overviewQueries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('asset_fund_vouchers', $overviewQueries);

        // Verify tab-scoped widget keys for FinancialStatsOverviewWidget across overview <-> finance_assets
        $page = new Dashboard;
        $overviewKeys = array_map(
            fn ($c): ?string => $c->getKey(isAbsolute: false),
            $page->getWidgetsSchemaComponents($page->getWidgets())
        );
        $this->assertContains(FinancialStatsOverviewWidget::class.'-0-overview', $overviewKeys);

        // Switch overview -> finance_assets -> overview: financial cards update properly in both directions
        $component->call('setActiveTab', 'finance_assets')
            ->assertSet('activeTab', 'finance_assets')
            ->assertSee(__('dashboard.stats.monthly_payroll'))
            ->assertSee(__('dashboard.stats.installments_portfolio'));

        $page->setActiveTab('finance_assets');
        $financeKeys = array_map(
            fn ($c): ?string => $c->getKey(isAbsolute: false),
            $page->getWidgetsSchemaComponents($page->getWidgets())
        );
        $this->assertContains(FinancialStatsOverviewWidget::class.'-0-finance_assets', $financeKeys);

        $component->call('setActiveTab', 'overview')
            ->assertSet('activeTab', 'overview')
            ->assertSee(__('dashboard.stats.treasury_balance'))
            ->assertDontSee(__('dashboard.stats.monthly_payroll'))
            ->assertDontSee(__('dashboard.stats.installments_portfolio'));

        // Switch to tasks tab: date filter hides, and asset_fund_vouchers/invoices are NOT queried
        DB::flushQueryLog();
        DB::enableQueryLog();
        $component->call('setActiveTab', 'tasks')
            ->assertSet('activeTab', 'tasks')
            ->assertDontSee(__('dashboard.filters.date_filter'));
        $tasksQueries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('asset_fund_vouchers', $tasksQueries);
        $this->assertStringNotContainsString('from "invoices"', $tasksQueries);
        $this->assertStringNotContainsString('from "daily_journals"', $tasksQueries);
    }

    public function test_dashboard_translation_keys_match_between_ar_and_en(): void
    {
        $ar = require base_path('lang/ar/dashboard.php');
        $en = require base_path('lang/en/dashboard.php');

        $flatten = static function (array $array, string $prefix = '') use (&$flatten): array {
            $keys = [];
            foreach ($array as $k => $v) {
                $full = $prefix === '' ? (string) $k : $prefix.'.'.$k;
                if (is_array($v)) {
                    $keys = array_merge($keys, $flatten($v, $full));
                } else {
                    $keys[] = $full;
                }
            }

            return $keys;
        };

        $arKeys = $flatten($ar);
        $enKeys = $flatten($en);
        sort($arKeys);
        sort($enKeys);

        $this->assertSame($arKeys, $enKeys);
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
