<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\SupervisionShift;
use App\Models\User;
use App\Notifications\SupervisionShiftScheduleNotification;
use App\Services\AI\GeminiToolRegistry;
use App\Services\AI\Tools\CreateSupervisionShiftTool;
use App\Services\Tasks\EmployeePerformanceAccessService;
use App\Services\Tasks\Supervision\SupervisionShiftAccessService;
use App\Services\Tasks\Supervision\SupervisionShiftNotificationService;
use App\Services\Tasks\Supervision\SupervisionShiftPersistenceService;
use App\Services\Tasks\Supervision\SupervisionShiftScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SupervisionShiftRotationScheduleTest extends TestCase
{
    private User $superAdmin;

    private Company $companyA;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        config(['cache.default' => 'array']);
        config(['queue.default' => 'sync']);
        config(['app.timezone' => 'Asia/Riyadh']);

        DB::purge();
        DB::reconnect('sqlite');

        $this->createTestSchema();
        $this->seedPermissions();

        $this->companyA = Company::create([
            'trade_name' => 'Alpha Co',
            'company_number' => 'C-100',
        ]);

        $this->superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'superadmin@example.test',
            'password' => bcrypt('secret'),
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
    }

    private function createTestSchema(): void
    {
        (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
        (require database_path('migrations/2026_09_17_123833_create_permission_tables.php'))->up();

        if (! Schema::hasTable('companies')) {
            Schema::create('companies', function (Blueprint $table) {
                $table->id();
                $table->string('trade_name')->nullable();
                $table->string('company_number')->nullable();
                $table->string('commercial_registration_number')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('branches')) {
            Schema::create('branches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable();
                $table->string('name')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('departments')) {
            Schema::create('departments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable();
                $table->foreignId('parent_id')->nullable();
                $table->string('name')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('company_department')) {
            Schema::create('company_department', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id');
                $table->foreignId('department_id');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('job_titles')) {
            Schema::create('job_titles', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('owners')) {
            Schema::create('owners', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable();
                $table->foreignId('company_id')->nullable();
                $table->string('status')->default('active');
                $table->timestamps();
                $table->softDeletes();
            });
        } else {
            Schema::table('owners', function (Blueprint $table) {
                if (! Schema::hasColumn('owners', 'status')) {
                    $table->string('status')->default('active');
                }
                if (! Schema::hasColumn('owners', 'metadata')) {
                    $table->json('metadata')->nullable();
                }
                if (! Schema::hasColumn('owners', 'deleted_at')) {
                    $table->softDeletes();
                }
            });
        }

        if (! Schema::hasColumn('users', 'company_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('company_id')->nullable();
            });
        }
        if (! Schema::hasColumn('users', 'branch_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable();
            });
        }
        if (! Schema::hasColumn('users', 'is_super_admin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_super_admin')->default(false);
            });
        }
        if (! Schema::hasColumn('users', 'status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('status')->default('active');
            });
        }
        if (! Schema::hasColumn('users', 'user_type')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('user_type')->default('saudi_employee');
            });
        }
        if (! Schema::hasColumn('users', 'phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('phone')->nullable();
            });
        }

        if (! Schema::hasTable('employees')) {
            Schema::create('employees', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable();
                $table->foreignId('company_id')->nullable();
                $table->foreignId('branch_id')->nullable();
                $table->foreignId('department_id')->nullable();
                $table->foreignId('job_title_id')->nullable();
                $table->string('employee_number')->nullable();
                $table->string('status')->default('active');
                $table->boolean('is_temporary')->default(false);
                $table->string('employment_type')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        } else {
            Schema::table('employees', function (Blueprint $table) {
                if (! Schema::hasColumn('employees', 'deleted_at')) {
                    $table->softDeletes();
                }
                if (! Schema::hasColumn('employees', 'is_temporary')) {
                    $table->boolean('is_temporary')->default(false);
                }
                if (! Schema::hasColumn('employees', 'employment_type')) {
                    $table->string('employment_type')->nullable();
                }
                if (! Schema::hasColumn('employees', 'metadata')) {
                    $table->json('metadata')->nullable();
                }
            });
        }

        if (! Schema::hasTable('employee_details')) {
            Schema::create('employee_details', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->nullable();
                $table->string('nationality')->nullable();
                $table->string('national_id')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('tasks')) {
            Schema::create('tasks', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('task_code')->nullable();
                $table->text('description')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->morphs('notifiable');
                $table->text('data');
                $table->string('dedup_key_hash', 64)->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
                $table->unique(['notifiable_type', 'notifiable_id', 'dedup_key_hash'], 'notif_dedup_unique');
            });
        }

        (require database_path('migrations/2026_10_11_160000_create_supervision_shifts_table.php'))->up();
        Schema::table('supervision_shifts', function (Blueprint $table) {
            if (! Schema::hasColumn('supervision_shifts', 'metadata')) {
                $table->json('metadata')->nullable();
            }
        });
        (require database_path('migrations/2026_12_26_120000_add_rotation_schedule_to_supervision_shifts.php'))->up();
    }

    private function seedPermissions(): void
    {
        foreach ([
            'view_any_supervision_shift',
            'create_supervision_shift',
            'update_supervision_shift',
            'delete_supervision_shift',
            EmployeePerformanceAccessService::SUPERVISE_PERMISSION,
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function createSaudiEmployee(string $name, ?Company $company = null, string $status = 'active', bool $temporary = false): Employee
    {
        static $seq = 1;
        $num = $seq++;

        $user = User::create([
            'name' => $name,
            'email' => "saudi{$num}@example.test",
            'password' => bcrypt('secret'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
            'company_id' => $company?->id ?? $this->companyA->id,
        ]);

        return Employee::create([
            'user_id' => $user->id,
            'company_id' => $company?->id ?? $this->companyA->id,
            'employee_number' => "SA-{$num}",
            'status' => $status,
            'is_temporary' => $temporary,
        ]);
    }

    private function createForeignEmployee(string $name): Employee
    {
        static $fseq = 1;
        $num = $fseq++;

        $user = User::create([
            'name' => $name,
            'email' => "foreign{$num}@example.test",
            'password' => bcrypt('secret'),
            'user_type' => UserType::FOREIGN_EMPLOYEE,
            'status' => 'active',
            'company_id' => $this->companyA->id,
        ]);

        return Employee::create([
            'user_id' => $user->id,
            'company_id' => $this->companyA->id,
            'employee_number' => "FR-{$num}",
            'status' => 'active',
            'is_temporary' => false,
        ]);
    }

    public function test_38_day_daily_preview_balances_13_13_12_without_saving_or_notifying(): void
    {
        $sup = $this->createSaudiEmployee('Supervisor One');
        $e1 = $this->createSaudiEmployee('Emp 1');
        $e2 = $this->createSaudiEmployee('Emp 2');
        $e3 = $this->createSaudiEmployee('Emp 3');

        $input = [
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2026-12-25',
            'end_date' => '2027-01-31',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$e1->id, $e2->id, $e3->id],
        ];

        $preview1 = SupervisionShiftScheduleService::generatePreview($input, $this->superAdmin, randomSeed: 42);
        $preview2 = SupervisionShiftScheduleService::generatePreview($input, $this->superAdmin, randomSeed: 99);

        $this->assertSame(38, $preview1['total_periods']);
        $this->assertSame(38, $preview1['total_days']);
        $this->assertSame(0, $preview1['uncovered_count']);
        $this->assertFalse($preview1['is_overnight']);

        $counts = array_map(fn (array $s): int => $s['days_count'], $preview1['summary']);
        rsort($counts);
        $this->assertSame([13, 13, 12], $counts);

        // Different seed produces a different valid ordering.
        $seq1 = array_column($preview1['assignments'], 'employee_id');
        $seq2 = array_column($preview2['assignments'], 'employee_id');
        $this->assertNotSame($seq1, $seq2);

        // Preview neither saves records nor dispatches notifications.
        $this->assertSame(0, SupervisionShift::count());
        $this->assertSame(0, DatabaseNotification::count());
        $this->assertNotContains($sup->id, $seq1);
    }

    public function test_weekly_monthly_leap_year_periods_and_max_range_limit(): void
    {
        $weekly = SupervisionShiftScheduleService::buildPeriods(
            SupervisionShift::SCHEDULE_WEEKLY,
            CarbonImmutable::parse('2026-12-25'),
            CarbonImmutable::parse('2027-01-10')
        );
        $this->assertCount(3, $weekly);
        $this->assertSame(['start_date' => '2026-12-25', 'end_date' => '2026-12-31', 'days' => 7], $weekly[0]);
        $this->assertSame(['start_date' => '2027-01-01', 'end_date' => '2027-01-07', 'days' => 7], $weekly[1]);
        $this->assertSame(['start_date' => '2027-01-08', 'end_date' => '2027-01-10', 'days' => 3], $weekly[2]);

        // Leap year 2028 February has 29 days.
        $monthly = SupervisionShiftScheduleService::buildPeriods(
            SupervisionShift::SCHEDULE_MONTHLY,
            CarbonImmutable::parse('2028-01-20'),
            CarbonImmutable::parse('2028-03-10')
        );
        $this->assertCount(3, $monthly);
        $this->assertSame(['start_date' => '2028-01-20', 'end_date' => '2028-01-31', 'days' => 12], $monthly[0]);
        $this->assertSame(['start_date' => '2028-02-01', 'end_date' => '2028-02-29', 'days' => 29], $monthly[1]);
        $this->assertSame(['start_date' => '2028-03-01', 'end_date' => '2028-03-10', 'days' => 10], $monthly[2]);

        // Exceeding 366 days is rejected.
        $this->expectException(ValidationException::class);
        SupervisionShiftScheduleService::buildPeriods(
            SupervisionShift::SCHEDULE_DAILY,
            CarbonImmutable::parse('2026-01-01'),
            CarbonImmutable::parse('2027-01-02')
        );
    }

    public function test_conflict_detection_touching_boundaries_overnight_and_privacy(): void
    {
        $sup = $this->createSaudiEmployee('Supervisor');
        $yousef = $this->createSaudiEmployee('Yousef');
        $nawaf = $this->createSaudiEmployee('Nawaf');

        // Existing active rotation shift: Yousef on 2026-12-27 from 09:00 to 13:00.
        $existing = SupervisionShiftPersistenceService::create($this->superAdmin, [
            'title' => 'External Follow-up',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2026-12-27',
            'end_date' => '2026-12-27',
            'start_time' => '09:00',
            'end_time' => '13:00',
            'assigned_employees' => [$yousef->id],
            'schedule_assignments' => [
                ['start_date' => '2026-12-27', 'end_date' => '2026-12-27', 'employee_id' => $yousef->id],
            ],
            'status' => 'active',
        ]);

        // 1. Overlapping shift 08:00-16:00 excludes Yousef and picks Nawaf; authorized viewer sees title.
        $preview = SupervisionShiftScheduleService::generatePreview([
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2026-12-27',
            'end_date' => '2026-12-27',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$yousef->id, $nawaf->id],
        ], viewer: $this->superAdmin, randomSeed: 1);

        $this->assertSame($nawaf->id, $preview['assignments'][0]['employee_id']);
        $this->assertCount(1, $preview['exclusions'][0]);
        $this->assertTrue($preview['exclusions'][0][0]['can_view']);
        $this->assertSame('External Follow-up', $preview['exclusions'][0][0]['title']);

        // 2. Unauthorized viewer does NOT see conflicting title/details.
        $unauthUser = User::create([
            'name' => 'No Access User',
            'email' => 'noaccess@example.test',
            'password' => bcrypt('secret'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $hiddenPreview = SupervisionShiftScheduleService::generatePreview([
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2026-12-27',
            'end_date' => '2026-12-27',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$yousef->id],
        ], viewer: $unauthUser, randomSeed: 1);

        $this->assertNull($hiddenPreview['assignments'][0]['employee_id']);
        $this->assertFalse($hiddenPreview['exclusions'][0][0]['can_view']);
        $this->assertNull($hiddenPreview['exclusions'][0][0]['title']);

        // 3. Touching boundary: 13:00-17:00 does NOT conflict with 09:00-13:00.
        $touchingPreview = SupervisionShiftScheduleService::generatePreview([
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2026-12-27',
            'end_date' => '2026-12-27',
            'start_time' => '13:00',
            'end_time' => '17:00',
            'assigned_employees' => [$yousef->id],
        ], viewer: $this->superAdmin, randomSeed: 1);

        $this->assertSame($yousef->id, $touchingPreview['assignments'][0]['employee_id']);
        $this->assertEmpty($touchingPreview['exclusions'][0]);

        // 4. Overnight shift 22:00-06:00 on Dec 28 conflicts with Dec 29 05:00-09:00, not Dec 29 06:00-14:00.
        SupervisionShiftPersistenceService::create($this->superAdmin, [
            'title' => 'Night Watch',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2026-12-28',
            'end_date' => '2026-12-28',
            'start_time' => '22:00',
            'end_time' => '06:00',
            'assigned_employees' => [$nawaf->id],
            'schedule_assignments' => [
                ['start_date' => '2026-12-28', 'end_date' => '2026-12-28', 'employee_id' => $nawaf->id],
            ],
            'status' => 'active',
        ]);

        $overnightConflict = SupervisionShiftScheduleService::generatePreview([
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2026-12-29',
            'end_date' => '2026-12-29',
            'start_time' => '05:00',
            'end_time' => '09:00',
            'assigned_employees' => [$nawaf->id],
        ], viewer: $this->superAdmin);
        $this->assertNull($overnightConflict['assignments'][0]['employee_id']);

        $overnightTouching = SupervisionShiftScheduleService::generatePreview([
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2026-12-29',
            'end_date' => '2026-12-29',
            'start_time' => '06:00',
            'end_time' => '14:00',
            'assigned_employees' => [$nawaf->id],
        ], viewer: $this->superAdmin);
        $this->assertSame($nawaf->id, $overnightTouching['assignments'][0]['employee_id']);

        // Updating existing shift excludes itself from conflict detection.
        $updated = SupervisionShiftPersistenceService::update($this->superAdmin, $existing, [
            'title' => 'External Follow-up Updated',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2026-12-27',
            'end_date' => '2026-12-27',
            'start_time' => '09:00',
            'end_time' => '13:00',
            'assigned_employees' => [$yousef->id],
            'schedule_assignments' => [
                ['start_date' => '2026-12-27', 'end_date' => '2026-12-27', 'employee_id' => $yousef->id],
            ],
            'status' => 'active',
            'expected_version' => $existing->scheduleVersionToken(),
        ]);
        $this->assertSame('External Follow-up Updated', $updated->title);
    }

    public function test_owner_without_permission_cannot_access_general_schedules_and_supervisor_needs_no_task_permission(): void
    {
        $ownerUser = User::create([
            'name' => 'Company Owner',
            'email' => 'owner@example.test',
            'password' => bcrypt('secret'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
            'company_id' => $this->companyA->id,
        ]);
        Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $this->companyA->id,
            'status' => 'active',
        ]);

        // Plain active Saudi employee WITHOUT supervise_task_team permission.
        $plainSaudiSup = $this->createSaudiEmployee('Plain Saudi Supervisor');
        $member = $this->createSaudiEmployee('Member A');

        // Super admin creates a rotation schedule with plainSaudiSup (no supervise_task_team required).
        $rotation = SupervisionShiftPersistenceService::create($this->superAdmin, [
            'title' => 'General Rotation',
            'supervisor_id' => $plainSaudiSup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2027-02-01',
            'end_date' => '2027-02-01',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$member->id],
            'schedule_assignments' => [
                ['start_date' => '2027-02-01', 'end_date' => '2027-02-01', 'employee_id' => $member->id],
            ],
            'status' => 'active',
        ]);

        $this->assertTrue($rotation->isValidRotationSchedule());
        $this->assertNull($rotation->company_id);
        $this->assertNull($rotation->task_id);

        // Observer did NOT mark was_task_supervisor on the new rotation supervisor.
        $plainSaudiSup->refresh();
        $this->assertEmpty(data_get($plainSaudiSup->metadata, 'was_task_supervisor'));
        $this->assertFalse(EmployeePerformanceAccessService::isFormerOrRevokedSupervisor($plainSaudiSup->user));

        // Owner WITHOUT explicit permission CANNOT view, create, update, or delete general rotation schedules.
        $this->assertFalse(Gate::forUser($ownerUser)->allows('create', SupervisionShift::class));
        $this->assertFalse(Gate::forUser($ownerUser)->allows('view', $rotation));
        $this->assertFalse(Gate::forUser($ownerUser)->allows('update', $rotation));
        $this->assertFalse(Gate::forUser($ownerUser)->allows('delete', $rotation));
        $this->assertSame(0, SupervisionShiftAccessService::applyQueryScope(SupervisionShift::query(), $ownerUser)->count());

        // Owner WITH explicit permission and NO branch restriction CAN view/manage general rotation schedules.
        $ownerUser->givePermissionTo(['view_any_supervision_shift', 'create_supervision_shift', 'update_supervision_shift']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertTrue(Gate::forUser($ownerUser)->allows('create', SupervisionShift::class));
        $this->assertTrue(Gate::forUser($ownerUser)->allows('view', $rotation));
        $this->assertSame(1, SupervisionShiftAccessService::applyQueryScope(SupervisionShift::query(), $ownerUser)->count());

        // Branch-restricted staff WITH explicit permission CANNOT manage general rotation schedules.
        $branchStaff = User::create([
            'name' => 'Branch Staff',
            'email' => 'branchstaff@example.test',
            'password' => bcrypt('secret'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $branchStaff->id,
            'company_id' => $this->companyA->id,
            'branch_id' => 99,
            'employee_number' => 'BR-99',
            'status' => 'active',
            'is_temporary' => false,
        ]);
        $branchStaff->givePermissionTo(['view_any_supervision_shift', 'create_supervision_shift']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertFalse(Gate::forUser($branchStaff)->allows('create', SupervisionShift::class));
        $this->assertFalse(Gate::forUser($branchStaff)->allows('view', $rotation));

        // Foreign employee rejected as rotation supervisor or team member.
        $foreign = $this->createForeignEmployee('Foreign Emp');
        try {
            SupervisionShiftPersistenceService::create($this->superAdmin, [
                'title' => 'Invalid Foreign',
                'supervisor_id' => $foreign->id,
                'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
                'start_date' => '2027-02-02',
                'end_date' => '2027-02-02',
                'start_time' => '08:00',
                'end_time' => '16:00',
                'assigned_employees' => [$member->id],
                'schedule_assignments' => [
                    ['start_date' => '2027-02-02', 'end_date' => '2027-02-02', 'employee_id' => $member->id],
                ],
            ]);
            $this->fail('Expected ValidationException for foreign supervisor');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('supervisor_id', $e->errors());
        }
    }

    public function test_targeted_notifications_on_create_update_delete_and_stale_guard(): void
    {
        $sup = $this->createSaudiEmployee('Notif Supervisor');
        $e1 = $this->createSaudiEmployee('Notif Emp 1');
        $e2 = $this->createSaudiEmployee('Notif Emp 2');
        $unassigned = $this->createSaudiEmployee('Unassigned Member');

        $shift = SupervisionShiftPersistenceService::create($this->superAdmin, [
            'title' => 'Ramadan Shift',
            'tasks' => 'Field coordination',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2027-03-01',
            'end_date' => '2027-03-02',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$e1->id, $e2->id, $unassigned->id],
            'schedule_assignments' => [
                ['start_date' => '2027-03-01', 'end_date' => '2027-03-01', 'employee_id' => $e1->id],
                ['start_date' => '2027-03-02', 'end_date' => '2027-03-02', 'employee_id' => $e2->id],
            ],
            'status' => 'active',
        ]);

        // Supervisor + e1 + e2 notified (1 each); unassigned member receives 0 notifications.
        $this->assertSame(1, $sup->user->notifications()->count());
        $this->assertSame(1, $e1->user->notifications()->count());
        $this->assertSame(1, $e2->user->notifications()->count());
        $this->assertSame(0, $unassigned->user->notifications()->count());

        // Regular assigned employee gets no forbidden action_url.
        $e1Notif = $e1->user->notifications()->first();
        $this->assertNull($e1Notif->data['action_url']);

        // Update: replace e2 with unassigned on day 2; e1 is unchanged so e1 should NOT get a new notification.
        $oldVersion = $shift->scheduleVersionToken();
        $updated = SupervisionShiftPersistenceService::update($this->superAdmin, $shift, [
            'title' => 'Ramadan Shift',
            'tasks' => 'Field coordination',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2027-03-01',
            'end_date' => '2027-03-02',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$e1->id, $e2->id, $unassigned->id],
            'schedule_assignments' => [
                ['start_date' => '2027-03-01', 'end_date' => '2027-03-01', 'employee_id' => $e1->id],
                ['start_date' => '2027-03-02', 'end_date' => '2027-03-02', 'employee_id' => $unassigned->id],
            ],
            'status' => 'active',
            'expected_version' => $oldVersion,
        ]);

        $this->assertSame(1, $e1->user->notifications()->count()); // unchanged!
        $this->assertSame(2, $e2->user->notifications()->count()); // removed alert!
        $this->assertSame(1, $unassigned->user->notifications()->count()); // newly assigned!
        $this->assertSame(2, $sup->user->notifications()->count()); // supervisor updated!

        // Stale queued notification check: notification with oldVersion is blocked by shouldSend().
        $staleNotif = new SupervisionShiftScheduleNotification(
            eventKey: 'SupervisionShiftScheduleCreated',
            customMessage: 'Stale',
            customTitle: 'Stale',
            recordType: SupervisionShift::class,
            recordId: $updated->id,
            context: [
                'routing_mode' => 'supervision_shift_targeted',
                'schedule_event' => 'created',
                'expected_user_id' => $e1->user->id,
                'expected_version' => $oldVersion,
                'dedup_key' => 'stale-test-key',
            ],
        );
        $this->assertFalse($staleNotif->shouldSend($e1->user, 'database'));

        // Delete delivers deletion notification even though record no longer exists!
        SupervisionShiftPersistenceService::delete($this->superAdmin, $updated);
        $this->assertNull(SupervisionShift::find($updated->id));
        $this->assertSame(2, $e1->user->notifications()->count());
        $this->assertSame(2, $unassigned->user->notifications()->count());
        $this->assertSame(3, $sup->user->notifications()->count());
    }

    public function test_deleting_rotation_does_not_revoke_supervise_permission_and_ai_tool_is_disabled(): void
    {
        $sup = $this->createSaudiEmployee('Perm Supervisor');
        $sup->user->givePermissionTo(EmployeePerformanceAccessService::SUPERVISE_PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $member = $this->createSaudiEmployee('Team Member');

        $rotation = SupervisionShiftPersistenceService::create($this->superAdmin, [
            'title' => 'Temp Rotation',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2027-04-01',
            'end_date' => '2027-04-01',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$member->id],
            'schedule_assignments' => [
                ['start_date' => '2027-04-01', 'end_date' => '2027-04-01', 'employee_id' => $member->id],
            ],
            'status' => 'active',
        ]);

        // Rotation schedule is excluded from teamWindows().
        $this->assertSame([], EmployeePerformanceAccessService::teamWindows($sup->user));

        // Deleting rotation schedule does NOT revoke supervise_task_team permission!
        SupervisionShiftPersistenceService::delete($this->superAdmin, $rotation);
        $sup->user->refresh();
        $this->assertTrue($sup->user->can(EmployeePerformanceAccessService::SUPERVISE_PERMISSION));

        // AI tool is unregistered from GeminiToolRegistry and direct execute() writes 0 rows.
        $registry = new GeminiToolRegistry;
        $this->assertArrayNotHasKey('create_supervision_shift', $registry->getAllTools());
        $this->assertGreaterThan(10, count($registry->getAllTools()));

        $tool = new CreateSupervisionShiftTool;
        $result = $tool->execute(['title' => 'Should Fail']);
        $this->assertFalse($result['success']);
        $this->assertSame(0, SupervisionShift::count());
    }

    public function test_uncovered_confirmation_and_stale_version_rejected(): void
    {
        $sup = $this->createSaudiEmployee('Sup');
        $m1 = $this->createSaudiEmployee('M1');

        // Uncovered without confirm_uncovered => ValidationException.
        try {
            SupervisionShiftPersistenceService::create($this->superAdmin, [
                'title' => 'Incomplete',
                'supervisor_id' => $sup->id,
                'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
                'start_date' => '2027-05-01',
                'end_date' => '2027-05-01',
                'start_time' => '08:00',
                'end_time' => '16:00',
                'assigned_employees' => [$m1->id],
                'schedule_assignments' => [
                    ['start_date' => '2027-05-01', 'end_date' => '2027-05-01', 'employee_id' => null],
                ],
                'confirm_uncovered' => false,
            ]);
            $this->fail('Expected ValidationException when confirm_uncovered is false');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('confirm_uncovered', $e->errors());
        }

        // With confirm_uncovered = true => succeeds.
        $created = SupervisionShiftPersistenceService::create($this->superAdmin, [
            'title' => 'Incomplete Confirmed',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2027-05-01',
            'end_date' => '2027-05-01',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$m1->id],
            'schedule_assignments' => [
                ['start_date' => '2027-05-01', 'end_date' => '2027-05-01', 'employee_id' => null],
            ],
            'confirm_uncovered' => true,
        ]);

        // Stale / missing expected_version => ValidationException (cannot bypass with null or empty string).
        foreach ([null, '', 'wrong-token'] as $badVersion) {
            try {
                SupervisionShiftPersistenceService::update($this->superAdmin, $created, [
                    'title' => 'Stale Update',
                    'supervisor_id' => $sup->id,
                    'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
                    'start_date' => '2027-05-01',
                    'end_date' => '2027-05-01',
                    'start_time' => '08:00',
                    'end_time' => '16:00',
                    'assigned_employees' => [$m1->id],
                    'schedule_assignments' => [
                        ['start_date' => '2027-05-01', 'end_date' => '2027-05-01', 'employee_id' => $m1->id],
                    ],
                    'expected_version' => $badVersion,
                ]);
                $this->fail('Expected ValidationException for missing/stale version');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('schedule_assignments', $e->errors());
            }
        }
    }

    public function test_non_super_admin_query_scope_returns_legacy_without_type_error(): void
    {
        $ownerUser = User::create([
            'name' => 'Legacy Scope Owner',
            'email' => 'legacyowner@example.test',
            'password' => bcrypt('secret'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);
        Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $this->companyA->id,
            'status' => 'active',
        ]);

        $sup = $this->createSaudiEmployee('Legacy Sup');
        $sup->user->givePermissionTo(EmployeePerformanceAccessService::SUPERVISE_PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $member = $this->createSaudiEmployee('Legacy Member');

        $legacy = SupervisionShift::create([
            'type' => 'shift',
            'company_id' => $this->companyA->id,
            'supervisor_id' => $sup->id,
            'title' => 'Legacy Company Shift',
            'assigned_employees' => [$member->id],
            'start_date' => '2027-07-01',
            'end_date' => '2027-07-01',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'status' => 'active',
        ]);

        $rotation = SupervisionShiftPersistenceService::create($this->superAdmin, [
            'title' => 'General Rotation Shift',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2027-07-02',
            'end_date' => '2027-07-02',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'assigned_employees' => [$member->id],
            'schedule_assignments' => [
                ['start_date' => '2027-07-02', 'end_date' => '2027-07-02', 'employee_id' => $member->id],
            ],
            'status' => 'active',
        ]);

        // Owner without explicit view_any_supervision_shift sees their company's legacy shift only (no TypeError!).
        $ownerVisibleIds = SupervisionShiftAccessService::applyQueryScope(SupervisionShift::query(), $ownerUser)
            ->pluck('id')
            ->all();
        $this->assertSame([$legacy->id], $ownerVisibleIds);

        // Once granted explicit permission, owner sees both legacy and general rotation shifts.
        $ownerUser->givePermissionTo('view_any_supervision_shift');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $ownerWithPermIds = SupervisionShiftAccessService::applyQueryScope(SupervisionShift::query(), $ownerUser)
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $this->assertSame([$legacy->id, $rotation->id], $ownerWithPermIds);
    }

    public function test_legacy_shift_update_enforces_conflict_check_against_rotation_schedules(): void
    {
        $sup = $this->createSaudiEmployee('Legacy Conflict Sup');
        $sup->user->givePermissionTo(EmployeePerformanceAccessService::SUPERVISE_PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $member = $this->createSaudiEmployee('Conflict Member');

        // 1. Active rotation schedule on 2027-08-10 08:00-16:00 for $member.
        SupervisionShiftPersistenceService::create($this->superAdmin, [
            'title' => 'New Rotation',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2027-08-10',
            'end_date' => '2027-08-10',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$member->id],
            'schedule_assignments' => [
                ['start_date' => '2027-08-10', 'end_date' => '2027-08-10', 'employee_id' => $member->id],
            ],
            'status' => 'active',
        ]);

        // 2. Legacy shift originally on a non-overlapping date.
        $legacy = SupervisionShift::create([
            'type' => 'shift',
            'company_id' => $this->companyA->id,
            'supervisor_id' => $sup->id,
            'title' => 'Legacy Shift',
            'assigned_employees' => [$member->id],
            'start_date' => '2027-08-11',
            'end_date' => '2027-08-11',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'status' => 'active',
        ]);

        // 3. Updating legacy shift to overlap 2027-08-10 10:00-14:00 must be rejected!
        try {
            SupervisionShiftPersistenceService::updateLegacy($this->superAdmin, $legacy, [
                'start_date' => '2027-08-10',
                'end_date' => '2027-08-10',
                'start_time' => '10:00',
                'end_time' => '14:00',
            ]);
            $this->fail('Expected ValidationException when updating legacy shift into conflict');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('assigned_employees', $e->errors());
        }

        // 4. Updating legacy shift to touching non-overlapping time 16:00-20:00 succeeds.
        $updatedLegacy = SupervisionShiftPersistenceService::updateLegacy($this->superAdmin, $legacy, [
            'start_date' => '2027-08-10',
            'end_date' => '2027-08-10',
            'start_time' => '16:00',
            'end_time' => '20:00',
        ]);
        $this->assertSame('2027-08-10', $updatedLegacy->start_date->toDateString());

        // 5. Clearing start_time/end_time to NULL on that same date makes it conservatively full-day busy,
        //    which now conflicts with the 08:00-16:00 rotation shift and MUST be rejected!
        try {
            SupervisionShiftPersistenceService::updateLegacy($this->superAdmin, $updatedLegacy, [
                'start_time' => null,
                'end_time' => null,
            ]);
            $this->fail('Expected ValidationException when clearing legacy shift hours into full-day conflict');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('assigned_employees', $e->errors());
        }
    }

    public function test_notification_shows_all_13_days_and_recipient_digest_survives_unrelated_edit(): void
    {
        $sup = $this->createSaudiEmployee('Full List Sup');
        $empA = $this->createSaudiEmployee('Emp A');
        $empB = $this->createSaudiEmployee('Emp B');
        $empC = $this->createSaudiEmployee('Emp C');

        // Build 26 alternating days so empA gets 13 non-consecutive days and empB gets 13 days.
        $assignments = [];
        $empADates = [];
        for ($day = 1; $day <= 26; $day++) {
            $date = sprintf('2027-09-%02d', $day);
            $assignee = ($day % 2 === 1) ? $empA->id : $empB->id;
            if ($assignee === $empA->id) {
                $empADates[] = $date;
            }
            $assignments[] = ['start_date' => $date, 'end_date' => $date, 'employee_id' => $assignee];
        }

        $shift = SupervisionShiftPersistenceService::create($this->superAdmin, [
            'title' => 'September Rotation',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-26',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$empA->id, $empB->id, $empC->id],
            'schedule_assignments' => $assignments,
            'status' => 'active',
        ]);

        // Verify ALL 13 dates appear in empA's notification body (zero truncation!).
        $empANotif = $empA->user->notifications()->first();
        $this->assertNotNull($empANotif);
        foreach ($empADates as $expectedDate) {
            $this->assertStringContainsString($expectedDate, $empANotif->data['body']);
        }

        // Capture digests before editing empB -> empC on day 2.
        $empADigestBefore = SupervisionShiftNotificationService::recipientDigest($shift, $empA->id, 'member');
        $empBDigestBefore = SupervisionShiftNotificationService::recipientDigest($shift, $empB->id, 'member');

        $modifiedAssignments = $assignments;
        $modifiedAssignments[1]['employee_id'] = $empC->id; // Day 2 changed from empB to empC; empA untouched!

        $updated = SupervisionShiftPersistenceService::update($this->superAdmin, $shift, [
            'title' => 'September Rotation',
            'supervisor_id' => $sup->id,
            'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-26',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'assigned_employees' => [$empA->id, $empB->id, $empC->id],
            'schedule_assignments' => $modifiedAssignments,
            'status' => 'active',
            'expected_version' => $shift->scheduleVersionToken(),
        ]);

        // Queued notification for empA (whose assignment did NOT change) STILL passes shouldSend()!
        $queuedForEmpA = new SupervisionShiftScheduleNotification(
            eventKey: 'SupervisionShiftScheduleCreated',
            customMessage: 'Queued for A',
            customTitle: 'Queued for A',
            recordType: SupervisionShift::class,
            recordId: $updated->id,
            context: [
                'routing_mode' => 'supervision_shift_targeted',
                'schedule_event' => 'created',
                'expected_user_id' => $empA->user->id,
                'expected_employee_id' => $empA->id,
                'recipient_role' => 'member',
                'expected_recipient_digest' => $empADigestBefore,
                'dedup_key' => 'delayed-queue-emp-a',
            ],
        );
        $this->assertTrue($queuedForEmpA->shouldSend($empA->user, 'database'));

        // Queued notification for empB (whose assignment DID change) is dropped by shouldSend()!
        $queuedForEmpB = new SupervisionShiftScheduleNotification(
            eventKey: 'SupervisionShiftScheduleCreated',
            customMessage: 'Stale for B',
            customTitle: 'Stale for B',
            recordType: SupervisionShift::class,
            recordId: $updated->id,
            context: [
                'routing_mode' => 'supervision_shift_targeted',
                'schedule_event' => 'created',
                'expected_user_id' => $empB->user->id,
                'expected_employee_id' => $empB->id,
                'recipient_role' => 'member',
                'expected_recipient_digest' => $empBDigestBefore,
                'dedup_key' => 'delayed-queue-emp-b',
            ],
        );
        $this->assertFalse($queuedForEmpB->shouldSend($empB->user, 'database'));
    }

    public function test_batch_employee_lookup_avoids_n_plus_one(): void
    {
        $sup = $this->createSaudiEmployee('Lookup Sup');
        $e1 = $this->createSaudiEmployee('Lookup E1');
        $e2 = $this->createSaudiEmployee('Lookup E2');
        $e3 = $this->createSaudiEmployee('Lookup E3');

        $shifts = [];
        for ($i = 1; $i <= 5; $i++) {
            $day = sprintf('2027-06-%02d', $i);
            $shifts[] = SupervisionShiftPersistenceService::create($this->superAdmin, [
                'title' => "Batch Shift {$i}",
                'supervisor_id' => $sup->id,
                'schedule_type' => SupervisionShift::SCHEDULE_DAILY,
                'start_date' => $day,
                'end_date' => $day,
                'start_time' => '08:00',
                'end_time' => '16:00',
                'assigned_employees' => [$e1->id, $e2->id, $e3->id],
                'schedule_assignments' => [
                    ['start_date' => $day, 'end_date' => $day, 'employee_id' => $e1->id],
                ],
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $ids = SupervisionShiftAccessService::collectReferencedEmployeeIds($shifts);
        $lookup = SupervisionShiftAccessService::loadEmployeeLookup($ids);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(4, $lookup);
        // 1 query for employees + 3 eager-loaded relations (user, jobTitle, department) = 4 queries total regardless of 5 shifts!
        $this->assertLessThanOrEqual(4, count($queries));
    }
}
