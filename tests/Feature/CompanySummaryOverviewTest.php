<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Filament\Pages\CompanyDepartmentPerformance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\SupervisionShift;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\User;
use App\Services\Performance\CompanyDepartmentPerformanceService;
use App\Services\Performance\CompanySummaryOverviewService;
use App\Services\Performance\CompanyViolationsPerformanceService;
use App\Services\Performance\PerformanceDashboardCacheService;
use App\Services\Performance\PerformanceDashboardDiagnostics;
use App\Services\Performance\PerformanceDashboardReadContext;
use App\Services\Performance\PerformanceScoreService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CompanySummaryOverviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        config(['cache.default' => 'array', 'performance.cache_enabled' => true]);
        Notification::fake();
        DB::purge();
        DB::reconnect('sqlite');

        foreach (['0001_01_01_000000_create_users_table.php', '2026_09_17_123833_create_permission_tables.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('trade_name')->nullable();
            $table->string('trade_name_en')->nullable();
            $table->string('company_number')->nullable();
            $table->string('municipality_license_expiry')->nullable();
            $table->string('civil_defense_license_expiry')->nullable();
            $table->string('commercial_registration_expiry')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        if (! Schema::hasTable('owners')) {
            Schema::create('owners', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id');
                $table->foreignId('user_id');
                $table->timestamps();
            });
        }

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('parent_id')->nullable();
            $table->boolean('is_global')->default(false);
            $table->string('name');
            $table->string('department_code')->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('company_department', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->foreignId('department_id');
            $table->timestamps();
        });

        if (! Schema::hasColumn('employees', 'is_temporary')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->boolean('is_temporary')->default(false);
            });
        }
        if (! Schema::hasColumn('employees', 'department_id')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->foreignId('department_id')->nullable();
            });
        }
        if (! Schema::hasColumn('employees', 'metadata')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->json('metadata')->nullable();
            });
        }

        if (! Schema::hasTable('employee_details')) {
            Schema::create('employee_details', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id');
                $table->string('nationality')->nullable();
                $table->string('iqama_expiry')->nullable();
                $table->string('work_permit_expiry')->nullable();
                $table->string('insurance_expiry')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('employee_details', 'metadata')) {
            Schema::table('employee_details', function (Blueprint $table) {
                $table->json('metadata')->nullable();
            });
        }

        Schema::create('supervision_shifts', function (Blueprint $table) {
            $table->id();
            $table->string('schedule_type')->nullable();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('supervisor_id');
            $table->string('type')->default('supervision');
            $table->string('status')->default('active');
            $table->json('assigned_employees')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('service_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('employee_id')->nullable();
            $table->foreignId('executed_by')->nullable();
            $table->foreignId('service_id')->nullable();
            $table->string('transaction_number')->nullable();
            $table->string('service_status')->default('active');
            $table->date('transaction_date')->nullable();
            $table->date('due_date')->nullable();
            $table->date('completion_date')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('unified_deficiency_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('service_transaction_id')->nullable();
            $table->string('taskable_type')->nullable();
            $table->unsignedBigInteger('taskable_id')->nullable();
            $table->foreignId('responsible_employee_id')->nullable();
            $table->string('task_code')->nullable();
            $table->string('status')->default('open');
            $table->date('due_date')->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_09_20_160000_create_tasks_and_weekly_notes_tables.php'))->up();
        (require database_path('migrations/2026_11_18_151000_add_task_item_review_workflow.php'))->up();

        Schema::table('task_assignments', function (Blueprint $table) {
            $table->json('metadata')->nullable();
        });

        Schema::table('task_assignment_items', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable();
            $table->json('metadata')->nullable();
        });

        Schema::create('payroll_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->foreignId('employee_id');
            $table->string('operation_type')->default('payroll');
            $table->date('payroll_month');
            $table->decimal('net_amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('remaining_amount', 12, 2)->default(0);
            $table->string('payment_status')->default('unpaid');
            $table->timestamps();
        });

        Schema::create('debts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->foreignId('employee_id')->nullable();
            $table->string('debtor_type')->default('external');
            $table->string('external_national_id')->nullable();
            $table->date('debt_date')->nullable();
            $table->date('due_date')->nullable();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('remaining_amount', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('installments', function (Blueprint $table) {
            $table->id();
            $table->string('installment_number')->nullable();
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->foreignId('company_id');
            $table->foreignId('employee_id')->nullable();
            $table->date('installment_date');
            $table->date('final_due_date')->nullable();
            $table->string('status')->default('open');
            $table->decimal('total_amount', 14, 2);
            $table->decimal('down_payment', 14, 2)->default(0);
            $table->decimal('remaining_amount', 14, 2)->default(0);
        });
        Schema::create('installment_payments', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_number')->nullable();
            $table->foreignId('company_id');
            $table->foreignId('employee_id')->nullable();
            $table->foreignId('installment_id');
            $table->date('payment_date');
            $table->decimal('amount', 14, 2);
        });
        Schema::create('installment_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('installment_id');
            $table->date('due_date');
            $table->decimal('remaining_amount', 14, 2);
        });

        Schema::create('violation_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_number')->nullable();
            $table->text('description')->nullable();
            $table->foreignId('company_id');
            $table->foreignId('violation_id')->nullable();
            $table->date('transaction_date');
            $table->string('transaction_type');
            $table->decimal('amount', 12, 2);
        });

        Schema::create('violations', function (Blueprint $table) {
            $table->id();
            $table->string('violation_number')->nullable();
            $table->foreignId('company_id');
            $table->date('violation_date')->nullable();
            $table->string('stage')->nullable();
            $table->string('payment_status')->nullable();
            $table->string('issuing_authority')->nullable();
            $table->decimal('violation_amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('remaining_amount', 12, 2)->default(0);
            $table->timestamps();
        });

        Role::findOrCreate(UserType::SUPER_ADMIN->value, 'web');
        Role::findOrCreate(UserType::OWNER->value, 'web');
        Permission::findOrCreate('view_any_payroll_record', 'web');
        Permission::findOrCreate('view_any_debt', 'web');
        Permission::findOrCreate('view_any_violation', 'web');
        Permission::findOrCreate('view_any_saudi_employee', 'web');
        Permission::findOrCreate('view_any_foreign_employee', 'web');
        Permission::findOrCreate('view_any_company', 'web');
        Permission::findOrCreate('view_any_task_assignment', 'web');
        Permission::findOrCreate('view_any_service_transaction', 'web');
        if (Schema::hasTable('departments') && ! Schema::hasColumn('departments', 'manager_id')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->unsignedBigInteger('manager_id')->nullable();
            });
        }

        foreach (['employees', 'departments', 'job_titles'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'deleted_at')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->softDeletes();
                });
            }
        }

    }

    public function test_dashboard_read_profile(): void
    {
        $company = Company::create(['trade_name' => 'Performance fixture']);
        $admin = User::factory()->create(['status' => 'active', 'user_type' => UserType::SUPER_ADMIN->value]);
        $admin->assignRole(UserType::SUPER_ADMIN->value);
        $this->actingAs($admin);
        $filters = ['company_id' => [$company->id]];
        $samples = [];

        for ($sample = 0; $sample < 5; $sample++) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $started = hrtime(true);
            $summary = PerformanceDashboardReadContext::run(fn () => CompanySummaryOverviewService::build($filters, [$company->id]));
            PerformanceDashboardReadContext::run(fn () => CompanyDepartmentPerformanceService::getDepartmentsOverview($filters));
            $samples[] = [
                'ms' => round((hrtime(true) - $started) / 1e6, 2),
                'queries' => count(DB::getQueryLog()),
                'sql_ms' => array_sum(array_column(DB::getQueryLog(), 'time')),
                'owners' => count(array_filter(DB::getQueryLog(), fn ($entry) => str_contains($entry['query'], '"owners"'))),
                'companies' => count(array_filter(DB::getQueryLog(), fn ($entry) => str_contains($entry['query'], '"companies"'))),
            ];
            DB::disableQueryLog();
            $this->assertArrayHasKey('cards', $summary);
        }

        if (getenv('PERFORMANCE_BENCHMARK')) {
            fwrite(STDERR, "\nDashboard SQLite fixture: ".json_encode($samples)."\n");
        }
    }

    public function test_dashboard_cache_expires_refreshes_and_preserves_nested_values(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->dashboardAdmin();
        $cache = app(PerformanceDashboardCacheService::class);
        $context = $cache->context([]);
        $calls = 0;
        $read = function () use (&$calls) {
            $calls++;

            return ['rows' => collect([7 => (object) ['score' => $calls, 'deductions' => collect()]]), 'missing' => null];
        };

        $first = $cache->remember('codec', $context, [], $read);
        $second = $cache->remember('codec', $context, [], $read);
        $this->assertSame(1, $calls);
        $this->assertSame(1, $second['value']['rows'][7]->score);
        $this->assertInstanceOf(Collection::class, $second['value']['rows'][7]->deductions);
        $this->assertSame($first['calculated_at'], $second['calculated_at']);

        $this->travel(60)->seconds();
        $this->assertSame(2, $cache->remember('codec', $cache->context([]), [], $read)['value']['rows'][7]->score);
        $this->assertTrue($cache->refresh());
        $this->assertFalse($cache->refresh());
        $this->assertSame(3, $cache->remember('codec', $cache->context([]), [], $read)['value']['rows'][7]->score);
    }

    public function test_dashboard_cache_isolates_filters_scope_users_and_permission_changes(): void
    {
        $admin = $this->dashboardAdmin();
        $cache = app(PerformanceDashboardCacheService::class);
        $context = $cache->context(['company_id' => [2, 1]]);
        $calls = 0;
        $read = function () use (&$calls) {
            return ++$calls;
        };
        $cache->remember('isolation', $context, ['department' => null], $read);
        $cache->remember('isolation', $cache->context(['company_id' => [1, 2]]), ['department' => null], $read);
        $this->assertSame(1, $calls);
        $cache->remember('isolation', $context, ['department' => 'unassigned'], $read);
        $cache->remember('isolation', $cache->context(['search' => 'other']), [], $read);
        $cache->remember('isolation', $cache->context(['branch_id' => 9]), [], $read);
        $cache->remember('isolation', $cache->context(['date_from' => now()->subMonth()->toDateString()]), [], $read);
        $this->assertSame(5, $calls);

        $admin->givePermissionTo('view_any_debt');
        $changed = $cache->context(['company_id' => [1, 2]]);
        $this->assertNotSame($context, $changed);
        $cache->remember('isolation', $changed, ['department' => null], $read);
        $this->assertSame(6, $calls);
        $this->dashboardAdmin();
        $cache->remember('isolation', $cache->context(['company_id' => [1, 2]]), ['department' => null], $read);
        $this->assertSame(7, $calls);
    }

    public function test_dashboard_cache_rechecks_owner_coverage_before_a_hit(): void
    {
        $company = Company::create(['trade_name' => 'Cache owner scope']);
        $owner = User::factory()->create(['status' => 'active', 'user_type' => UserType::OWNER->value]);
        $owner->assignRole(UserType::OWNER->value);
        DB::table('owners')->insert(['company_id' => $company->id, 'user_id' => $owner->id]);
        $this->actingAs($owner);
        $cache = app(PerformanceDashboardCacheService::class);
        $cache->remember('owner', $cache->context([]), [], fn () => 42);
        DB::table('owners')->where('user_id', $owner->id)->delete();

        $this->expectException(HttpException::class);
        $cache->context([]);
    }

    public function test_dashboard_cache_never_retries_business_errors_and_can_be_disabled(): void
    {
        $this->dashboardAdmin();
        $cache = app(PerformanceDashboardCacheService::class);
        $context = $cache->context([]);
        $calls = 0;
        try {
            $cache->remember('error', $context, [], function () use (&$calls) {
                $calls++;
                throw new \RuntimeException('Business calculation failed');
            });
            $this->fail('Business failure must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Business calculation failed', $exception->getMessage());
        }
        $this->assertSame(1, $calls);
        $this->assertSame(5, $cache->remember('error', $context, [], fn () => 5)['value']);
        config(['performance.cache_enabled' => false]);
        $this->assertSame(6, $cache->remember('error', $context, [], fn () => 6)['value']);
    }

    public function test_dashboard_cache_falls_back_when_the_store_is_unavailable(): void
    {
        $this->dashboardAdmin();
        $cache = app(PerformanceDashboardCacheService::class);
        $context = $cache->context([]);
        config(['performance.cache_store' => 'missing-dashboard-store']);
        $calls = 0;
        $value = $cache->remember('unavailable', $context, [], function () use (&$calls) {
            $calls++;

            return 42;
        });
        $this->assertSame(42, $value['value']);
        $this->assertSame(1, $calls);
    }

    public function test_dashboard_cache_does_not_extend_slow_calculations_or_cross_midnight(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(23)->addMinutes(59)->addSeconds(50));
        $this->dashboardAdmin();
        $cache = app(PerformanceDashboardCacheService::class);
        $context = $cache->context([]);
        $cache->remember('day', $context, [], fn () => 1);
        $this->travel(11)->seconds();
        $this->assertNotSame($context['day'], $cache->context([])['day']);
        $calls = 0;
        $read = function () use (&$calls) {
            $calls++;
            $this->travel(61)->seconds();

            return $calls;
        };
        $cache->remember('slow', $cache->context([]), [], $read);
        $this->assertSame(2, $cache->remember('slow', $cache->context([]), [], $read)['value']);
    }

    public function test_dashboard_read_scope_reuses_companies_only_during_read_and_cleans_up_after_errors(): void
    {
        $this->dashboardAdmin();
        $read = fn () => CompanyDepartmentPerformanceService::getAuthorizedCompanyIds();
        DB::enableQueryLog();
        DB::flushQueryLog();
        PerformanceDashboardReadContext::run(function () use ($read) {
            $read();
            $read();
        });
        $companyReads = array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], '"companies"'));
        DB::disableQueryLog();
        $this->assertCount(1, $companyReads);
        try {
            PerformanceDashboardReadContext::run(function () use ($read) {
                $read();
                throw new \RuntimeException('Read failed');
            });
        } catch (\RuntimeException) {
        }
        Company::create(['trade_name' => 'New company after failed read']);
        $this->assertNotEmpty($read());
    }

    public function test_dashboard_page_warm_read_refresh_and_live_statement(): void
    {
        $this->dashboardAdmin();
        $company = Company::create(['trade_name' => 'Cache integration']);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $page = Livewire::test(CompanyDepartmentPerformance::class)
            ->assertSee(__('performance.cache.refresh'));
        DB::enableQueryLog();
        DB::flushQueryLog();
        $page->call('$refresh')->assertOk();
        $aggregateReads = array_filter(DB::getQueryLog(), fn ($entry) => str_contains($entry['query'], 'task_assignment_items'));
        DB::disableQueryLog();
        $this->assertCount(0, $aggregateReads);
        DB::table('debts')->insert(['company_id' => $company->id, 'debt_date' => now()->toDateString(), 'total_amount' => 500, 'remaining_amount' => 500]);
        $page->call('openStatement', 'financial', 'debt_total')->assertSet('showStatementModal', true)->assertSee('500');
        $page->call('closeStatement')->call('refreshPerformanceData')->assertOk()->assertSee('500');
    }

    public function test_dashboard_cache_context_separates_super_admin_from_owner_and_uses_configured_durations(): void
    {
        $this->travelTo(now()->startOfSecond());
        config([
            'performance.cache_ttl_seconds' => 90,
            'performance.cache_refresh_cooldown_seconds' => 12,
        ]);

        $company = Company::create(['trade_name' => 'Context Role Company']);
        $admin = $this->dashboardAdmin();
        $admin->assignRole(UserType::OWNER->value);
        $cache = app(PerformanceDashboardCacheService::class);

        $adminContext = $cache->context([]);
        $this->assertTrue($adminContext['super_admin']);
        $this->assertFalse($adminContext['owner']);

        $owner = User::factory()->create(['status' => 'active', 'user_type' => UserType::OWNER->value]);
        $owner->assignRole(UserType::OWNER->value);
        DB::table('owners')->insert(['company_id' => $company->id, 'user_id' => $owner->id]);
        $this->actingAs($owner);

        $ownerContext = $cache->context([]);
        $this->assertFalse($ownerContext['super_admin']);
        $this->assertTrue($ownerContext['owner']);

        $this->assertTrue($cache->refresh());
        $this->assertFalse($cache->refresh());
        $this->travel(11)->seconds();
        $this->assertFalse($cache->refresh());
        $this->travel(1)->seconds();
        $this->assertTrue($cache->refresh());

        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $page = Livewire::test(CompanyDepartmentPerformance::class)
            ->assertSee(__('performance.cache.hint', ['seconds' => 90]));

        $page->call('refreshPerformanceData')
            ->assertNotified(
                \Filament\Notifications\Notification::make()
                    ->body(__('performance.cache.wait', ['seconds' => 12]))
                    ->warning()
            );
    }

    public function test_dashboard_refresh_clears_explicit_source_and_derived_computed_properties(): void
    {
        Schema::create('job_titles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });
        $this->travelTo(now()->startOfSecond());
        $this->dashboardAdmin();
        $company = Company::create(['trade_name' => 'Refresh Derived Co']);
        $department = Department::create(['company_id' => $company->id, 'name' => 'Refresh Derived Dept']);
        $employeeUser = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value, 'name' => 'Refresh Employee']);
        Employee::create(['user_id' => $employeeUser->id, 'company_id' => $company->id, 'department_id' => $department->id]);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        $page = Livewire::test(CompanyDepartmentPerformance::class)
            ->call('showOperationsOverview')
            ->call('selectCompany', $company->id)
            ->assertOk();

        $beforeDisplayed = $page->instance()->displayedDepartments;
        $this->assertCount(1, $beforeDisplayed);
        $this->assertSame('Refresh Derived Dept', $beforeDisplayed->first()->department_name);

        Department::create(['company_id' => $company->id, 'name' => 'Added After Cache Dept']);
        $secondUser = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value, 'name' => 'Second Employee']);
        $secondDept = Department::where('name', 'Added After Cache Dept')->firstOrFail();
        Employee::create(['user_id' => $secondUser->id, 'company_id' => $company->id, 'department_id' => $secondDept->id]);

        // Same Livewire instance: calling refreshPerformanceData must clear both departmentsSummary and derived displayedDepartments.
        $page->instance()->refreshPerformanceData();
        $afterDisplayed = $page->instance()->displayedDepartments;
        $this->assertCount(2, $afterDisplayed);
        $this->assertTrue($afterDisplayed->pluck('department_name')->contains('Added After Cache Dept'));
    }

    public function test_dashboard_cache_tracks_supervisor_team_and_denies_revoked_supervision(): void
    {
        $company = Company::create(['trade_name' => 'Supervisor cache scope']);
        Permission::findOrCreate(EmployeePerformanceAccessService::SUPERVISE_PERMISSION, 'web');
        $user = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
        $user->givePermissionTo(EmployeePerformanceAccessService::SUPERVISE_PERMISSION);
        $employee = Employee::create(['user_id' => $user->id, 'company_id' => $company->id]);
        $shift = SupervisionShift::create([
            'company_id' => $company->id, 'supervisor_id' => $employee->id,
            'assigned_employees' => [$employee->id], 'status' => 'active',
            'start_date' => now()->startOfMonth(), 'end_date' => now()->endOfMonth(),
        ]);
        $this->actingAs($user);
        $cache = app(PerformanceDashboardCacheService::class);
        $original = $cache->context([]);
        $cache->remember('team', $original, [], fn () => 1);
        DB::table('supervision_shifts')->where('id', $shift->id)->update(['assigned_employees' => json_encode([])]);
        $changed = $cache->context([]);
        $this->assertNotSame($original, $changed);
        $this->assertSame(2, $cache->remember('team', $changed, [], fn () => 2)['value']);
        DB::table('employees')->where('id', $employee->id)->update(['branch_id' => 8]);
        $this->assertSame(8, $cache->context([])['branch']);
        $user->revokePermissionTo(EmployeePerformanceAccessService::SUPERVISE_PERMISSION);

        $this->expectException(HttpException::class);
        $cache->context([]);
    }

    public function test_dashboard_cache_persists_across_file_store_instances(): void
    {
        $this->dashboardAdmin();
        $path = storage_path('framework/testing/performance-'.Str::uuid());
        config(['cache.stores.performance_test' => ['driver' => 'file', 'path' => $path], 'performance.cache_store' => 'performance_test']);
        $cache = app(PerformanceDashboardCacheService::class);
        $context = $cache->context([]);
        try {
            $cache->remember('file', $context, [], fn () => 42);
            Cache::forgetDriver('performance_test');
            $this->assertSame(42, $cache->remember('file', $context, [], fn () => 99)['value']);
        } finally {
            $this->assertStringStartsWith(storage_path('framework/testing/performance-'), $path);
            File::deleteDirectory($path);
        }
    }

    public function test_dashboard_cache_keeps_empty_values_and_does_not_serialize_models(): void
    {
        $this->dashboardAdmin();
        $cache = app(PerformanceDashboardCacheService::class);
        $context = $cache->context([]);
        $cache->remember('empty', $context, [], fn () => null);
        $this->assertNull($cache->remember('empty', $context, [], fn () => 42)['value']);
        $this->expectException(\LogicException::class);
        $cache->remember('model', $context, [], fn () => new Company);
    }

    public function test_dashboard_page_profile(): void
    {
        if (getenv('PERFORMANCE_BENCHMARK') !== 'page') {
            $this->markTestSkipped('Optional local dashboard benchmark.');
        }
        $admin = $this->dashboardAdmin();
        $company = Company::create(['trade_name' => 'Dashboard profile fixture']);
        $department = Department::create(['company_id' => $company->id, 'name' => 'Profile department']);
        for ($i = 0; $i < 10; $i++) {
            $employeeUser = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
            Employee::create(['user_id' => $employeeUser->id, 'company_id' => $company->id, 'department_id' => $department->id]);
        }
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        config(['performance.cache_enabled' => false]);
        $page = Livewire::test(CompanyDepartmentPerformance::class)->assertOk();
        $results = [];
        foreach (['direct', 'cold', 'warm'] as $mode) {
            config(['performance.cache_enabled' => $mode !== 'direct']);
            for ($sample = 0; $sample < 5; $sample++) {
                if ($mode === 'cold') {
                    session()->put('performance_dashboard.'.$admin->id.'.revision', (string) Str::uuid());
                }
                DB::enableQueryLog();
                DB::flushQueryLog();
                $started = hrtime(true);
                $page->call('$refresh')->assertOk();
                $results[$mode][] = [
                    'ms' => round((hrtime(true) - $started) / 1e6, 2),
                    'queries' => count(DB::getQueryLog()),
                    'sql_ms' => round(array_sum(array_column(DB::getQueryLog(), 'time')), 2),
                    'task_queries' => count(array_filter(DB::getQueryLog(), fn ($entry) => str_contains($entry['query'], 'task_assignment_items'))),
                    'html_bytes' => strlen($page->html()),
                ];
                DB::disableQueryLog();
            }
        }
        file_put_contents(storage_path('logs/performance-dashboard-profile.json'), json_encode($results, JSON_PRETTY_PRINT));
        fwrite(STDERR, "\nDashboard page SQLite fixture: ".json_encode($results)."\n");
    }

    public function test_dashboard_operations_and_employee_cache_round_trip(): void
    {
        Schema::create('job_titles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });
        $this->dashboardAdmin();
        $company = Company::create(['trade_name' => 'Operations cache company']);
        $department = Department::create(['company_id' => $company->id, 'name' => 'Operations cache department']);
        $employeeUser = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value, 'name' => 'Cached operations employee']);
        Employee::create(['user_id' => $employeeUser->id, 'company_id' => $company->id, 'department_id' => $department->id]);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        Livewire::test(CompanyDepartmentPerformance::class)
            ->call('showOperationsOverview')->assertSee('Operations cache company')
            ->call('selectCompany', $company->id)->assertSee('Operations cache department')
            ->call('selectDepartment', $department->id)->assertSee('Cached operations employee')
            ->call('$refresh')->assertSee('Cached operations employee')->assertOk();
    }

    public function test_dashboard_diagnostics_headers_on_real_livewire_update_and_manual_refresh(): void
    {
        config(['performance.diagnostics_enabled' => true]);
        $this->dashboardAdmin();
        Company::create(['trade_name' => 'Diagnostics integration']);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $page = Livewire::test(CompanyDepartmentPerformance::class);
        $payload = ['components' => [[
            'snapshot' => json_encode($page->snapshot),
            'updates' => [],
            'calls' => [['method' => '$refresh', 'params' => []]],
        ]]];
        $uri = app('livewire')->getUpdateUri();
        $response = $this->withHeader('X-Livewire', 'true')->postJson($uri, $payload)->assertOk();
        $header = $response->headers->get('Server-Timing');
        $this->assertNotNull($header);
        $this->assertStringContainsString('pd-context;dur=', $header);
        $this->assertMatchesRegularExpression('/pd-hits;desc="[1-9][0-9]*"/', $header);
        $this->assertStringContainsString('pd-misses;desc="0"', $header);
        $this->assertNull(PerformanceDashboardDiagnostics::current());

        $payload['components'][0]['snapshot'] = $response->json('components.0.snapshot');
        $payload['components'][0]['calls'] = [['method' => 'refreshPerformanceData', 'params' => []]];
        $fresh = $this->postJson($uri, $payload)->assertOk();
        $this->assertMatchesRegularExpression('/pd-misses;desc="[1-9][0-9]*"/', $fresh->headers->get('Server-Timing'));
        $this->assertStringContainsString('pd-hits;desc="0"', $fresh->headers->get('Server-Timing'));
    }

    private function dashboardAdmin(): User
    {
        $user = User::factory()->create(['status' => 'active', 'user_type' => UserType::SUPER_ADMIN->value]);
        $user->assignRole(UserType::SUPER_ADMIN->value);
        $this->actingAs($user);

        return $user;
    }

    public function test_can_access_allows_super_admin_owner_and_supervisor_only(): void
    {
        $company = Company::create(['trade_name' => 'Alpha Co']);

        $superAdmin = User::factory()->create(['status' => 'active', 'user_type' => UserType::SUPER_ADMIN->value]);
        $superAdmin->assignRole(UserType::SUPER_ADMIN->value);
        $this->actingAs($superAdmin);
        $this->assertTrue(CompanyDepartmentPerformance::canAccess());

        $ownerWithCompany = User::factory()->create(['status' => 'active', 'user_type' => UserType::OWNER->value]);
        $ownerWithCompany->assignRole(UserType::OWNER->value);
        DB::table('owners')->insert(['company_id' => $company->id, 'user_id' => $ownerWithCompany->id]);
        $this->actingAs($ownerWithCompany);
        $this->assertTrue(CompanyDepartmentPerformance::canAccess());

        $ownerWithoutCompany = User::factory()->create(['status' => 'active', 'user_type' => UserType::OWNER->value]);
        $ownerWithoutCompany->assignRole(UserType::OWNER->value);
        $this->actingAs($ownerWithoutCompany);
        $this->assertFalse(CompanyDepartmentPerformance::canAccess());

        $regularUser = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
        Employee::create(['user_id' => $regularUser->id, 'company_id' => $company->id]);
        $this->actingAs($regularUser);
        $this->assertFalse(CompanyDepartmentPerformance::canAccess());

        Permission::findOrCreate(EmployeePerformanceAccessService::SUPERVISE_PERMISSION, 'web');

        // Saudi employee without supervise_task_team permission is NOT a supervisor.
        $saudiSupervisorUser = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
        $saudiSupervisorEmp = Employee::create(['user_id' => $saudiSupervisorUser->id, 'company_id' => $company->id]);
        $this->actingAs($saudiSupervisorUser);
        $this->assertFalse(CompanyDepartmentPerformance::canAccess());

        $saudiSupervisorUser->givePermissionTo(EmployeePerformanceAccessService::SUPERVISE_PERMISSION);
        SupervisionShift::create([
            'supervisor_id' => $saudiSupervisorEmp->id,
            'company_id' => $company->id,
            'status' => 'active',
            'assigned_employees' => [],
            'start_date' => now()->startOfMonth(),
            'end_date' => now()->endOfMonth(),
        ]);
        $this->assertTrue(CompanyDepartmentPerformance::canAccess());
    }

    public function test_summary_scopes_to_department_and_separates_company_level_data(): void
    {
        $company = Company::create([
            'trade_name' => 'Alpha Co',
            'metadata' => ['subscriptions' => ['qiwa' => ['expiry_date' => now()->addMonth()->format('Y-m-d')]]],
        ]);
        $deptA = Department::create(['company_id' => $company->id, 'name' => 'Dept A']);
        $deptB = Department::create(['company_id' => $company->id, 'name' => 'Dept B']);

        $userA = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
        $empA = Employee::create(['user_id' => $userA->id, 'company_id' => $company->id, 'department_id' => $deptA->id]);
        EmployeeDetail::create(['employee_id' => $empA->id, 'nationality' => 'Saudi', 'iqama_expiry' => now()->addMonths(12)->format('Y-m-d')]);

        $userB = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
        $empB = Employee::create(['user_id' => $userB->id, 'company_id' => $company->id, 'department_id' => $deptB->id]);

        $task = Task::create(['name' => 'Follow up']);
        $assignA = TaskAssignment::create(['employee_id' => $empA->id, 'assignment_date' => now()->toDateString()]);
        DB::table('task_assignment_items')->insert([
            'task_assignment_id' => $assignA->id,
            'task_id' => $task->id,
            'status' => TaskStatus::COMPLETED->value,
            'due_date' => now()->toDateString(),
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assignB = TaskAssignment::create(['employee_id' => $empB->id, 'assignment_date' => now()->toDateString()]);
        TaskAssignmentItem::create([
            'task_assignment_id' => $assignB->id,
            'task_id' => $task->id,
            'status' => TaskStatus::PENDING->value,
            'due_date' => now()->subDays(2)->toDateString(),
        ]);

        DB::table('payroll_records')->insert([
            [
                'company_id' => $company->id,
                'employee_id' => $empA->id,
                'operation_type' => 'payroll',
                'payroll_month' => now()->startOfMonth()->toDateString(),
                'net_amount' => 5000,
                'paid_amount' => 5000,
                'remaining_amount' => 0,
                'payment_status' => 'paid',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'company_id' => $company->id,
                'employee_id' => $empB->id,
                'operation_type' => 'payroll',
                'payroll_month' => now()->startOfMonth()->toDateString(),
                'net_amount' => 4000,
                'paid_amount' => 0,
                'remaining_amount' => 4000,
                'payment_status' => 'unpaid',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'company_id' => $company->id,
                'employee_id' => $empA->id,
                'operation_type' => 'collection',
                'payroll_month' => now()->startOfMonth()->toDateString(),
                'net_amount' => 1000,
                'paid_amount' => 750,
                'remaining_amount' => 250,
                'payment_status' => 'partially_paid',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('debts')->insert([
            'company_id' => $company->id,
            'debtor_type' => 'external',
            'debt_date' => now()->toDateString(),
            'total_amount' => 10000,
            'paid_amount' => 2000,
            'remaining_amount' => 8000,
        ]);

        $superAdmin = User::factory()->create(['status' => 'active', 'user_type' => UserType::SUPER_ADMIN->value]);
        $superAdmin->assignRole(UserType::SUPER_ADMIN->value);
        $this->actingAs($superAdmin);

        $filters = [
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
        ];

        $deptSummary = CompanySummaryOverviewService::build($filters, [$company->id], $deptA->id);

        $this->assertTrue($deptSummary['is_department_view']);
        $this->assertSame(100, $deptSummary['score']->score);
        $this->assertSame(100.0, $deptSummary['cards']['tasks_deficiencies']['rate']);
        $this->assertSame(100.0, $deptSummary['cards']['payroll']['rate']);
        $this->assertSame(5000.0, $deptSummary['cards']['payroll']['net']);
        $this->assertSame(75.0, $deptSummary['cards']['collection_debts']['collection']['rate']);
        $this->assertNull($deptSummary['cards']['collection_debts']['debts']);
        $this->assertNull($deptSummary['cards']['violations']);
        $this->assertSame(20.0, $deptSummary['company_level']['debts']['rate']);
        $this->assertArrayHasKey('municipality', $deptSummary['company_level']['compliance']['licenses']);
        $this->assertNull(CompanySummaryOverviewService::build($filters, [$company->id])['cards']['violations']['rate']);

        // Department with an employee but zero tasks/services/deficiencies must not claim operational activity (100).
        $deptEmpty = Department::create(['company_id' => $company->id, 'name' => 'Dept Empty']);
        $userEmpty = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
        Employee::create(['user_id' => $userEmpty->id, 'company_id' => $company->id, 'department_id' => $deptEmpty->id]);

        $emptySummary = CompanySummaryOverviewService::build($filters, [$company->id], $deptEmpty->id);
        $this->assertFalse($emptySummary['has_operational_activity']);
    }

    public function test_unauthorized_department_and_supervisor_company_kashf_are_blocked(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha']);
        $companyB = Company::create(['trade_name' => 'Beta']);
        $deptB = Department::create(['company_id' => $companyB->id, 'name' => 'Beta Dept']);
        $userB = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
        $empB = Employee::create(['user_id' => $userB->id, 'company_id' => $companyB->id, 'department_id' => $deptB->id]);

        Permission::findOrCreate(EmployeePerformanceAccessService::SUPERVISE_PERMISSION, 'web');
        $supervisorUser = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
        $supervisorUser->givePermissionTo(EmployeePerformanceAccessService::SUPERVISE_PERMISSION);
        $supervisorEmp = Employee::create(['user_id' => $supervisorUser->id, 'company_id' => $companyA->id]);
        SupervisionShift::create([
            'supervisor_id' => $supervisorEmp->id,
            'company_id' => $companyA->id,
            'assigned_employees' => [],
            'start_date' => now()->startOfMonth(),
            'end_date' => now()->endOfMonth(),
        ]);

        $this->actingAs($supervisorUser);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        Livewire::test(CompanyDepartmentPerformance::class)
            ->assertSet('activeOverviewTab', 'summary')
            ->call('selectSummaryDepartment', $deptB->id)
            ->assertStatus(404);

        Livewire::test(CompanyDepartmentPerformance::class)
            ->call('openStatement', 'violations', 'all')
            ->assertStatus(403);

        Livewire::test(CompanyDepartmentPerformance::class)
            ->call('openStatement', 'tasks', 'due')
            ->assertStatus(403);

        Livewire::test(CompanyDepartmentPerformance::class)
            ->call('openStatement', 'services', 'on_time')
            ->assertStatus(403);

        Livewire::test(CompanyDepartmentPerformance::class)
            ->call('openStatement', 'deficiencies', 'all')
            ->assertStatus(403);

        $supSummary = CompanySummaryOverviewService::build([
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
        ], [$companyA->id]);

        $this->assertFalse($supSummary['has_operational_activity']);
        $this->assertNull($supSummary['cards']['tasks_deficiencies']);
        $this->assertNull($supSummary['cards']['on_time']);

        // Grant only service_transaction permission (without task_assignment): overdue deficiencies count must still be computed, while combined score stays unavailable.
        $empInA = Employee::create([
            'user_id' => User::factory()->create(['status' => 'active', 'user_type' => UserType::FOREIGN_EMPLOYEE->value])->id,
            'company_id' => $companyA->id,
        ]);
        SupervisionShift::query()->where('supervisor_id', $supervisorEmp->id)->update([
            'assigned_employees' => json_encode([$empInA->id]),
        ]);
        DB::table('unified_deficiency_tasks')->insert([
            'company_id' => $companyA->id,
            'service_transaction_id' => 1,
            'responsible_employee_id' => $empInA->id,
            'status' => 'open',
            'due_date' => now()->subDays(2)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $supervisorUser->givePermissionTo('view_any_service_transaction');
        $partialSummary = CompanySummaryOverviewService::build([
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
        ], [$companyA->id]);

        $this->assertFalse($partialSummary['score']->available);
        $this->assertNull($partialSummary['score']->score);
        $this->assertNotNull($partialSummary['cards']['tasks_deficiencies']);
        $this->assertFalse($partialSummary['cards']['tasks_deficiencies']['can_tasks']);
        $this->assertTrue($partialSummary['cards']['tasks_deficiencies']['can_deficiencies']);
        $this->assertSame(1, $partialSummary['cards']['tasks_deficiencies']['overdue_deficiencies']);
    }

    public function test_installment_diagnostics_requires_an_active_super_admin(): void
    {
        $url = route('system.diagnose-installment-collections');
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['status' => 'active', 'user_type' => UserType::OWNER->value, 'status' => 'active']))
            ->getJson($url)->assertForbidden();
        $admin = $this->dashboardAdmin();
        $admin->status = 'inactive';
        $this->getJson($url)->assertForbidden();
        $admin->status = 'active';
        $this->getJson($url.'?date_from=2026-12-01&date_to=2026-11-30')->assertUnprocessable();
        $this->get($url)->assertOk()->assertViewHas('summary', fn ($s) => $s['gap'] === 0);
    }

    public function test_installment_diagnostics_distinguishes_old_receipts_from_stale_balances(): void
    {
        $this->dashboardAdmin()->status = 'active';
        $company = Company::create(['trade_name' => 'Diagnostics']);
        $url = route('system.diagnose-installment-collections', [
            'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'company_id' => $company->id,
        ]);
        $contract = ['company_id' => $company->id, 'installment_date' => '2026-12-01', 'total_amount' => 317453,
            'paid_amount' => 16430, 'remaining_amount' => 301023, 'installment_number' => 'DEC'];
        $id = DB::table('installments')->insertGetId($contract);
        $older = DB::table('installments')->insertGetId(['installment_date' => '2026-11-30', 'installment_number' => 'NOV'] + $contract);
        $voucher = ['company_id' => $company->id, 'installment_id' => $id, 'payment_date' => '2026-12-17', 'amount' => 16430, 'voucher_number' => 'P-DEC'];
        DB::table('installment_payments')->insert($voucher);
        $receipt = DB::table('installment_payments')->insertGetId(['installment_id' => $older, 'amount' => 18820, 'voucher_number' => 'P-NOV'] + $voucher);
        $response = $this->get($url.'&group=older')->assertOk()->assertSee('P-NOV')->assertDontSee('P-DEC')
            ->assertSee('18,820.00')->assertSee('317,453.00')->assertSee('301,023.00')->assertSee('35,250.00');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $response->assertViewHas('summary', fn ($s) => $s['gap'] === 1882000 && $s['older'] === 1882000
            && $s['unexplained'] === 0 && $s['mismatches'] === 0);
        DB::table('installment_payments')->where('id', $receipt)->update(['installment_id' => $id]);
        $this->get($url)->assertOk()->assertViewHas('summary', fn ($s) => $s['gap'] === 1882000 && $s['older'] === 0
            && $s['unexplained'] === 1882000 && $s['drift'] === 1882000 && $s['mismatches'] === 1);
        $this->assertDatabaseHas('installments', $contract);
        DB::table('installment_payments')->where('id', $receipt)->update(['payment_date' => '2027-01-01']);
        DB::table('installments')->where('id', $id)->update(['down_payment' => 100, 'paid_amount' => 35250, 'remaining_amount' => 282103]);
        $this->get($url)->assertOk()->assertViewHas('summary', fn ($s) => $s['gap'] === -1892000 && $s['after'] === 1882000
            && $s['deposit'] === 10000 && $s['mismatches'] === 0 && $s['unexplained'] === 0);
    }

    public function test_installments_summary_limits_branch_and_requires_both_permissions(): void
    {
        $this->dashboardAdmin();
        $company = Company::create(['trade_name' => 'Branch portfolio']);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Selected']);
        $user = User::factory()->create(['status' => 'active', 'user_type' => UserType::SAUDI_EMPLOYEE->value]);
        $employee = Employee::create(['user_id' => $user->id, 'company_id' => $company->id, 'branch_id' => $branch]);
        $filters = ['company_id' => [$company->id], 'branch_id' => $branch];
        foreach ([$employee->id, null] as $employeeId) {
            $scope = ['company_id' => $company->id, 'employee_id' => $employeeId];
            $id = DB::table('installments')->insertGetId($scope + ['installment_date' => today(), 'total_amount' => 500]);
            DB::table('installment_payments')->insert($scope + ['installment_id' => $id, 'payment_date' => today(), 'amount' => 100]);
        }
        $card = CompanySummaryOverviewService::build($filters, [$company->id])['cards']['installments'];
        $this->assertSame(500.0, $card['amount']);
        $this->assertSame(100.0, $card['collected']);
        $this->actingAs($user);
        $user->givePermissionTo(Permission::findOrCreate('view_any_installment', 'web'));
        $this->assertNull(CompanySummaryOverviewService::build($filters, [$company->id])['cards']['installments']);
        $this->expectException(HttpException::class);
        CompanySummaryOverviewService::installmentStatement($filters, [$company->id], 'collected');
    }

    public function test_installments_summary_uses_period_vouchers_and_separates_overdue_balances(): void
    {
        $this->dashboardAdmin();
        $company = Company::create(['trade_name' => 'Portfolio']);
        $other = Company::create(['trade_name' => 'Other portfolio']);
        $dept = Department::create(['company_id' => $company->id, 'name' => 'Portfolio dept']);
        $today = today()->toDateString();
        $past = today()->subDay()->toDateString();
        $filters = ['company_id' => [$company->id], 'date_from' => $today, 'date_to' => $today];
        $contract = ['company_id' => $company->id, 'installment_date' => $today, 'total_amount' => 1000];
        $id = DB::table('installments')->insertGetId(['down_payment' => 200, 'remaining_amount' => 500] + $contract);
        DB::table('installments')->insert(['total_amount' => 200, 'final_due_date' => $past, 'remaining_amount' => 200] + $contract);
        $old = DB::table('installments')->insertGetId(['installment_date' => $past] + $contract);
        $cancelled = DB::table('installments')->insertGetId(['status' => 'cancelled'] + $contract);
        $outside = DB::table('installments')->insertGetId(['company_id' => $other->id] + $contract);
        DB::table('installment_schedules')->insert([
            ['installment_id' => $id, 'due_date' => $past, 'remaining_amount' => 125],
            ['installment_id' => $id, 'due_date' => $today, 'remaining_amount' => 375],
        ]);
        $payment = ['installment_id' => $id, 'company_id' => $company->id, 'payment_date' => $today, 'amount' => 300];
        DB::table('installment_payments')->insert([
            $payment,
            ['installment_id' => $old, 'amount' => 112.50] + $payment,
            ['installment_id' => $cancelled] + $payment,
            ['installment_id' => $outside, 'company_id' => $other->id] + $payment,
            ['payment_date' => $past, 'installment_id' => $old] + $payment,
        ]);

        $summary = CompanySummaryOverviewService::build($filters, [$company->id, $other->id]);
        $card = $summary['cards']['installments'];
        $this->assertSame(1200.0, $card['amount']);
        $this->assertSame(412.5, $card['collected']);
        $this->assertSame(700.0, $card['remaining']);
        $this->assertSame(41.25, $card['rate']);
        $this->assertSame(325.0, $card['overdue']);
        $department = CompanySummaryOverviewService::build($filters, [$company->id], $dept->id);
        $this->assertNull($department['cards']['installments']);
        $this->assertSame($card, $department['company_level']['installments']);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        Livewire::test(CompanyDepartmentPerformance::class)
            ->set('companyId', [(string) $company->id])
            ->set('dateFrom', $today)
            ->set('dateTo', $today)
            ->assertSee(__('performance.summary.installments_title'))
            ->assertSee('41.25%')
            ->assertSee('412.50')
            ->assertSee('325.00')
            ->assertSee('700.00')
            ->assertSeeHtmlInOrder([__('performance.summary.installments_title'), __('performance.summary.cards.on_time'), __('performance.summary.cards.payroll')])
            ->call('openStatement', 'installments', 'amount')->assertSee('1,000.00')
            ->call('openStatement', 'installments', 'down')->assertSee('200.00')
            ->call('openStatement', 'installments', 'collected')->assertSee('112.50')
            ->call('openStatement', 'installments', 'remaining')->assertSee('500.00')
            ->call('openStatement', 'installments', 'overdue')->assertSee('125.00');
        foreach (['amount' => 2, 'down' => 1, 'remaining' => 2, 'overdue' => 2, 'collected' => 2] as $type => $count) {
            $this->assertSame($count, CompanySummaryOverviewService::installmentStatement($filters, [$company->id, $other->id], $type)->count());
        }
        $empty = CompanySummaryOverviewService::build($filters, [])['cards']['installments'];
        $this->assertNull($empty['rate']);
        $this->assertSame(0.0, $empty['collected']);
        DB::table('installment_payments')->insert(['installment_id' => $old, 'amount' => 600] + $payment);
        $excess = CompanySummaryOverviewService::build($filters, [$company->id])['cards']['installments'];
        $this->assertSame(100.0, $excess['rate']);
        $this->assertSame(700.0, $excess['remaining']);
    }

    public function test_violations_summary_ring_uses_receipts_while_score_uses_payments(): void
    {
        $user = $this->dashboardAdmin();
        $company = Company::create(['trade_name' => 'Violations Ring Co']);
        $dept = Department::create(['company_id' => $company->id, 'name' => 'Ops Dept']);
        $today = now()->toDateString();
        $filters = ['company_id' => [$company->id], 'date_from' => $today, 'date_to' => $today];

        // 8 fully paid, 4 half paid, 4 unpaid => average 62.5%, fully_paid_count = 8
        // Unpaid equivalent = 4*0 + 4*0.5 + 4*1 = 6.0 => violation deduction = 12 => operational score = 88
        for ($i = 0; $i < 8; $i++) {
            DB::table('violations')->insert([
                'violation_number' => "CLOSED-{$i}",
                'company_id' => $company->id,
                'violation_date' => $today,
                'payment_status' => 'paid',
                'violation_amount' => 1000,
                'paid_amount' => 1000,
                'remaining_amount' => 0,
            ]);
        }
        for ($i = 0; $i < 4; $i++) {
            DB::table('violations')->insert([
                'company_id' => $company->id,
                'violation_date' => $today,
                'payment_status' => 'partial',
                'violation_number' => "PARTIAL-{$i}",
                'violation_amount' => 1000,
                'paid_amount' => 500,
                'remaining_amount' => 500,
            ]);
        }
        for ($i = 0; $i < 4; $i++) {
            DB::table('violations')->insert([
                'company_id' => $company->id,
                'violation_date' => $today,
                'payment_status' => 'unpaid',
                'violation_number' => "OUTSTANDING-{$i}",
                'violation_amount' => 1000,
                'paid_amount' => 0,
                'remaining_amount' => 1000,
            ]);
        }

        $other = Company::create(['trade_name' => 'Other']);
        $receipt = ['company_id' => $company->id, 'transaction_date' => $today, 'transaction_type' => 'incoming', 'amount' => 1200];
        DB::table('violation_transactions')->insert([
            ['voucher_number' => 'RCPT-1'] + $receipt,
            ['voucher_number' => 'RCPT-2', 'amount' => 10000] + $receipt,
            ['voucher_number' => 'EXCLUDED-OTHER', 'company_id' => $other->id] + $receipt,
            ['voucher_number' => 'EXCLUDED-PAST', 'transaction_date' => now()->subDay()->toDateString()] + $receipt,
            ['voucher_number' => 'EXCLUDED-OUT', 'transaction_type' => 'outgoing'] + $receipt,
        ]);
        $summary = CompanySummaryOverviewService::build($filters, [$company->id]);
        $this->assertSame(11200.0, $summary['cards']['violations']['collected']);
        $this->assertSame(6000.0, $summary['cards']['violations']['remaining']);
        $this->assertSame(70.0, $summary['cards']['violations']['rate']);
        $this->assertSame(16, $summary['cards']['violations']['count']);
        $this->assertSame(8, $summary['cards']['violations']['fully_paid_count']);
        $this->assertEquals(88, $summary['score']->score);
        $this->assertSame('operational-v2', PerformanceScoreService::RULES_VERSION);

        $deptSummary = CompanySummaryOverviewService::build($filters, [$company->id], $dept->id);
        $this->assertTrue($deptSummary['has_operational_activity']);
        $this->assertSame(70.0, $deptSummary['company_level']['violations']['rate']);
        $this->assertSame(6000.0, $deptSummary['company_level']['violations']['remaining']);
        $this->assertEquals(88, $deptSummary['score']->score);

        Filament::setCurrentPanel(Filament::getDefaultPanel());
        Livewire::test(CompanyDepartmentPerformance::class)
            ->set('companyId', [(string) $company->id])
            ->set('dateFrom', $today)
            ->set('dateTo', $today)
            ->assertSee('70%')
            ->assertSee('11,200.00')
            ->assertSee(__('performance.summary.violations_unpaid'))
            ->assertSee('6,000.00')
            ->assertSee('88')
            ->assertSee(__('performance.summary.violations_collection_rate'))
            ->call('openStatement', 'violations', 'receipts')
            ->assertSee(__('performance.violations.receipt_vouchers'))
            ->assertSee('RCPT-1')->assertSee('RCPT-2')->assertDontSee('EXCLUDED-')
            ->call('openStatement', 'violations', 'outstanding')
            ->assertSee('PARTIAL-0')->assertSee('OUTSTANDING-0')->assertDontSee('CLOSED-');

        $this->assertEquals(11200, CompanyViolationsPerformanceService::getStatementQuery($filters, 'receipts')->sum('amount'));
        $this->assertEquals(6000, CompanyViolationsPerformanceService::getStatementQuery($filters, 'outstanding')->sum('remaining_amount'));

        // Verify 1 fully paid + 55 unpaid => 0% without receipts & floor 0 operational score (55 * 2 = 110 > 100)
        $companySmall = Company::create(['trade_name' => 'Small Rate Co']);
        DB::table('violations')->insert([
            'company_id' => $companySmall->id,
            'violation_date' => $today,
            'payment_status' => 'paid',
            'violation_amount' => 500,
            'paid_amount' => 500,
            'remaining_amount' => 0,
        ]);
        for ($i = 0; $i < 55; $i++) {
            DB::table('violations')->insert([
                'company_id' => $companySmall->id,
                'violation_date' => $today,
                'payment_status' => 'unpaid',
                'violation_amount' => 500,
                'paid_amount' => 0,
                'remaining_amount' => 500,
            ]);
        }

        $smallSummary = CompanySummaryOverviewService::build(
            ['company_id' => [$companySmall->id], 'date_from' => $today, 'date_to' => $today],
            [$companySmall->id]
        );
        $this->assertSame(0.0, $smallSummary['cards']['violations']['rate']);
        $this->assertEquals(0, $smallSummary['score']->score);

        DB::table('violation_transactions')->insert(['amount' => 5000] + $receipt);
        $card = CompanySummaryOverviewService::build($filters, [$company->id])['cards']['violations'];
        $this->assertSame(16200.0, $card['collected']);
        $this->assertSame(100.0, $card['rate']);
        $this->assertSame(6000.0, $card['remaining']);
    }
}
