<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Filament\Resources\TaskAssignments\Pages\CreateTaskAssignment;
use App\Filament\Resources\TaskAssignments\Pages\EditTaskAssignment;
use App\Filament\Resources\TaskAssignments\TaskAssignmentResource;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use App\Services\Tasks\TaskAssignmentBulkCreationService;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TaskAssignmentBulkCreationTest extends TestCase
{
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        foreach (['0001_01_01_000000_create_users_table.php', '2026_09_17_123833_create_permission_tables.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->string('trade_name');
            $table->string('company_number')->nullable();
        });

        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->string('name');
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->string('name');
            $table->softDeletes();
        });

        Schema::create('job_titles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->string('name');
        });

        (require database_path('migrations/2026_09_20_160000_create_tasks_and_weekly_notes_tables.php'))->up();
        (require database_path('migrations/2026_11_18_151000_add_task_item_review_workflow.php'))->up();

        Schema::table('employees', function (Blueprint $table): void {
            if (! Schema::hasColumn('employees', 'is_temporary')) {
                $table->boolean('is_temporary')->default(false);
            }
            if (! Schema::hasColumn('employees', 'metadata')) {
                $table->json('metadata')->nullable();
            }
            if (! Schema::hasColumn('employees', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        Schema::table('task_assignments', function (Blueprint $table): void {
            if (! Schema::hasColumn('task_assignments', 'metadata')) {
                $table->json('metadata')->nullable();
            }
        });

        Schema::table('task_assignment_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('task_assignment_items', 'metadata')) {
                $table->json('metadata')->nullable();
            }
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('supervision_shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('type')->nullable()->default('supervision');
            $table->foreignId('company_id')->nullable();
            $table->foreignId('supervisor_id')->nullable();
            $table->foreignId('task_id')->nullable();
            $table->string('title')->nullable();
            $table->text('tasks')->nullable();
            $table->json('assigned_employees')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('status')->nullable()->default('active');
            $table->timestamps();
        });

        DB::table('companies')->insert([
            ['id' => 1, 'trade_name' => 'Company A', 'company_number' => 'C01'],
            ['id' => 2, 'trade_name' => 'Company B', 'company_number' => 'C02'],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'company_id' => 1, 'name' => 'Company A Branch 1'],
            ['id' => 2, 'company_id' => 1, 'name' => 'Company A Branch 2'],
            ['id' => 3, 'company_id' => 2, 'name' => 'Company B Branch 1'],
        ]);

        Role::findOrCreate('super_admin', 'web');
        foreach ([
            'view_any_task_assignment',
            'create_task_assignment',
            'update_task_assignment',
            'view_any_branch',
        ] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Notification::fake();
    }

    public function test_create_for_single_selected_employee_creates_assignment_with_items_and_redirects_to_index(): void
    {
        $creator = $this->createManager(1);
        [$employee, $employeeUser] = $this->createEmployee(1, 1);
        $taskA = $this->createTask('Audit Invoices', 40);
        $taskB = $this->createTask('Prepare Report', 60);

        $this->actingAs($creator);

        $component = Livewire::test(CreateTaskAssignment::class)
            ->fillForm([
                'assignment_date' => '2026-12-17',
                'assignment_mode' => TaskAssignmentBulkCreationService::MODE_SELECTED,
                'employee_ids' => [$employee->id],
                'notes' => 'Single assignee batch',
                'items' => [
                    ['task_id' => $taskA->id, 'status' => TaskStatus::PENDING->value, 'weight' => 40, 'due_date' => '2026-12-20', 'notes' => 'First'],
                    ['task_id' => $taskB->id, 'status' => TaskStatus::IN_PROGRESS->value, 'weight' => 60, 'due_date' => '2026-12-22', 'notes' => 'Second'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(1, TaskAssignment::count());
        $assignment = TaskAssignment::with('items')->firstOrFail();

        $this->assertSame($employee->id, (int) $assignment->employee_id);
        $this->assertSame(100.0, (float) $assignment->total_weight);
        $this->assertArrayNotHasKey('bulk_batch_id', $assignment->metadata ?? []);
        $this->assertCount(2, $assignment->items);
        $this->assertSame([$taskA->id, $taskB->id], $assignment->items->pluck('task_id')->all());

        $component->assertRedirect(TaskAssignmentResource::getUrl('index'));
        Notification::assertSentTo($employeeUser, BaseSystemNotification::class);
    }

    public function test_create_for_multiple_selected_employees_creates_independent_assignments_and_redirects_to_detailed(): void
    {
        $creator = $this->createManager(1);
        [$employeeOne, $userOne] = $this->createEmployee(1, 1);
        [$employeeTwo, $userTwo] = $this->createEmployee(1, 2);
        [$unselected, $unselectedUser] = $this->createEmployee(1, 1);
        $taskA = $this->createTask('Weekly Review', 50);
        $taskB = $this->createTask('Client Follow-up', 50);

        $this->actingAs($creator);

        Livewire::test(CreateTaskAssignment::class)
            ->fillForm([
                'assignment_date' => '2026-12-17',
                'assignment_mode' => TaskAssignmentBulkCreationService::MODE_SELECTED,
                'employee_ids' => [$employeeOne->id, $employeeTwo->id],
                'notes' => 'Shared instructions',
                'items' => [
                    ['task_id' => $taskA->id, 'status' => TaskStatus::PENDING->value, 'weight' => 50, 'due_date' => '2026-12-25'],
                    ['task_id' => $taskB->id, 'status' => TaskStatus::PENDING->value, 'weight' => 50, 'due_date' => '2026-12-28'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect(TaskAssignmentResource::getUrl('detailed'));

        $assignments = TaskAssignment::with('items')->orderBy('id')->get();
        $this->assertCount(2, $assignments);
        $this->assertSame([$employeeOne->id, $employeeTwo->id], $assignments->pluck('employee_id')->all());
        $this->assertCount(2, $assignments->pluck('transaction_number')->unique());

        $batchIds = $assignments->pluck('metadata.bulk_batch_id')->unique();
        $this->assertCount(1, $batchIds);
        $this->assertNotNull($batchIds->first());

        foreach ($assignments as $assignment) {
            $this->assertSame(100.0, (float) $assignment->total_weight);
            $this->assertCount(2, $assignment->items);
            $this->assertSame('Shared instructions', $assignment->notes);
        }

        Notification::assertSentTo($userOne, BaseSystemNotification::class);
        Notification::assertSentTo($userTwo, BaseSystemNotification::class);
        Notification::assertNotSentTo($unselectedUser, BaseSystemNotification::class);
    }

    public function test_create_for_all_mode_targets_only_eligible_saudi_employees_within_authorized_companies(): void
    {
        $owner = $this->createOwner([1]);
        [$eligibleOne, $userOne] = $this->createEmployee(1, 1);
        [$eligibleTwo, $userTwo] = $this->createEmployee(1, 2);
        [$foreignInCompany, $foreignUser] = $this->createEmployee(1, 1, userType: UserType::FOREIGN_EMPLOYEE->value);
        [$temporaryInCompany, $temporaryUser] = $this->createEmployee(1, 1, employmentType: EmploymentType::TEMPORARY->value);
        [$inactiveInCompany, $inactiveUser] = $this->createEmployee(1, 1, employeeStatus: 'inactive');
        [$otherCompanySaudi, $otherCompanyUser] = $this->createEmployee(2, 3);
        $task = $this->createTask('Monthly Compliance', 100);

        $this->actingAs($owner);

        Livewire::test(CreateTaskAssignment::class)
            ->fillForm([
                'assignment_date' => '2026-12-17',
                'assignment_mode' => TaskAssignmentBulkCreationService::MODE_ALL,
                'items' => [
                    ['task_id' => $task->id, 'status' => TaskStatus::PENDING->value, 'weight' => 100, 'due_date' => '2026-12-30'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect(TaskAssignmentResource::getUrl('detailed'));

        $assignedEmployeeIds = TaskAssignment::orderBy('employee_id')->pluck('employee_id')->all();
        $this->assertSame([$eligibleOne->id, $eligibleTwo->id], $assignedEmployeeIds);

        Notification::assertSentTo($userOne, BaseSystemNotification::class);
        Notification::assertSentTo($userTwo, BaseSystemNotification::class);
        Notification::assertNotSentTo($foreignUser, BaseSystemNotification::class);
        Notification::assertNotSentTo($temporaryUser, BaseSystemNotification::class);
        Notification::assertNotSentTo($inactiveUser, BaseSystemNotification::class);
        Notification::assertNotSentTo($otherCompanyUser, BaseSystemNotification::class);
    }

    public function test_branch_restricted_user_all_mode_only_assigns_to_their_branch_eligible_saudi_employees(): void
    {
        $branchManager = $this->createManager(companyId: 1, branchId: 1, canAccessAllBranches: false);
        [$branchOneEligible] = $this->createEmployee(1, 1);
        [$branchTwoEligible] = $this->createEmployee(1, 2);
        $task = $this->createTask('Branch Check', 100);

        $this->actingAs($branchManager);

        Livewire::test(CreateTaskAssignment::class)
            ->fillForm([
                'assignment_date' => '2026-12-17',
                'assignment_mode' => TaskAssignmentBulkCreationService::MODE_ALL,
                'items' => [
                    ['task_id' => $task->id, 'status' => TaskStatus::PENDING->value, 'weight' => 100],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame([$branchOneEligible->id], TaskAssignment::pluck('employee_id')->all());
        $this->assertDatabaseMissing('task_assignments', ['employee_id' => $branchTwoEligible->id]);
    }

    public function test_ineligible_or_out_of_scope_employee_selection_rolls_back_atomically(): void
    {
        $owner = $this->createOwner([1]);
        [$eligible] = $this->createEmployee(1, 1);
        [$foreign] = $this->createEmployee(1, 1, userType: UserType::FOREIGN_EMPLOYEE->value);
        [$temporary] = $this->createEmployee(1, 1, employmentType: EmploymentType::TEMPORARY->value);
        [$otherCompany] = $this->createEmployee(2, 3);
        $task = $this->createTask('Scoped Check', 100);

        $this->actingAs($owner);

        foreach ([$foreign->id, $temporary->id, $otherCompany->id] as $badEmployeeId) {
            Livewire::test(CreateTaskAssignment::class)
                ->fillForm([
                    'assignment_date' => '2026-12-17',
                    'assignment_mode' => TaskAssignmentBulkCreationService::MODE_SELECTED,
                    'employee_ids' => [$eligible->id, $badEmployeeId],
                    'items' => [
                        ['task_id' => $task->id, 'status' => TaskStatus::PENDING->value, 'weight' => 100],
                    ],
                ])
                ->call('create')
                ->assertHasFormErrors(['employee_ids.1']);

            $this->assertSame(0, TaskAssignment::count());

            try {
                TaskAssignmentBulkCreationService::create([
                    'assignment_date' => '2026-12-17',
                    'assignment_mode' => TaskAssignmentBulkCreationService::MODE_SELECTED,
                    'employee_ids' => [$eligible->id, $badEmployeeId],
                    'items' => [
                        ['task_id' => $task->id, 'status' => TaskStatus::PENDING->value, 'weight' => 100],
                    ],
                ], $owner);
                $this->fail('Expected ValidationException for ineligible employee selection.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('employee_ids', $exception->errors());
            }

            $this->assertSame(0, TaskAssignment::count());
        }
    }

    public function test_all_mode_fails_cleanly_when_no_eligible_employees_exist(): void
    {
        $owner = $this->createOwner([1]);
        $this->createEmployee(1, 1, userType: UserType::FOREIGN_EMPLOYEE->value);
        $this->createEmployee(2, 3);
        $task = $this->createTask('Empty Target Check', 100);

        $this->actingAs($owner);

        Livewire::test(CreateTaskAssignment::class)
            ->fillForm([
                'assignment_date' => '2026-12-17',
                'assignment_mode' => TaskAssignmentBulkCreationService::MODE_ALL,
                'items' => [
                    ['task_id' => $task->id, 'status' => TaskStatus::PENDING->value, 'weight' => 100],
                ],
            ])
            ->call('create')
            ->assertHasFormErrors(['assignment_mode']);

        $this->assertSame(0, TaskAssignment::count());
    }

    public function test_bulk_creation_rejects_transferred_status_and_edit_page_still_renders_single_employee(): void
    {
        $creator = $this->createManager(1);
        [$employeeOne] = $this->createEmployee(1, 1);
        [$employeeTwo] = $this->createEmployee(1, 2);
        $task = $this->createTask('Transfer Guard Check', 100);

        $this->actingAs($creator);

        Livewire::test(CreateTaskAssignment::class)
            ->fillForm([
                'assignment_date' => '2026-12-17',
                'assignment_mode' => TaskAssignmentBulkCreationService::MODE_SELECTED,
                'employee_ids' => [$employeeOne->id, $employeeTwo->id],
                'items' => [
                    [
                        'task_id' => $task->id,
                        'status' => TaskStatus::TRANSFERRED->value,
                        'weight' => 100,
                        'metadata' => ['transferred_to_employee_id' => $employeeTwo->id],
                    ],
                ],
            ])
            ->call('create')
            ->assertHasFormErrors(['items.0.status']);

        $this->assertSame(0, TaskAssignment::count());

        try {
            TaskAssignmentBulkCreationService::create([
                'assignment_date' => '2026-12-17',
                'assignment_mode' => TaskAssignmentBulkCreationService::MODE_SELECTED,
                'employee_ids' => [$employeeOne->id, $employeeTwo->id],
                'items' => [
                    [
                        'task_id' => $task->id,
                        'status' => TaskStatus::TRANSFERRED->value,
                        'weight' => 100,
                        'metadata' => ['transferred_to_employee_id' => $employeeTwo->id],
                    ],
                ],
            ], $creator);
            $this->fail('Expected ValidationException when transferring in bulk mode.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }

        $this->assertSame(0, TaskAssignment::count());

        $assignment = TaskAssignment::create([
            'assignment_date' => '2026-12-17',
            'employee_id' => $employeeOne->id,
        ]);
        $assignment->items()->create([
            'task_id' => $task->id,
            'status' => TaskStatus::PENDING->value,
            'weight' => 100,
        ]);

        Livewire::test(EditTaskAssignment::class, ['record' => $assignment->getRouteKey()])
            ->assertOk()
            ->assertSet('data.employee_id', $employeeOne->id);
    }

    public function test_transaction_number_generation_skips_existing_collisions(): void
    {
        $creator = $this->createManager(1);
        [$employeeOne] = $this->createEmployee(1, 1);
        [$employeeTwo] = $this->createEmployee(1, 2);
        $task = $this->createTask('Sequence Check', 100);

        $this->actingAs($creator);

        $prefix = 'C01-ASN-'.date('Ymd').'-';
        $colliding = TaskAssignment::create([
            'transaction_number' => $prefix.'0002',
            'assignment_date' => '2026-12-17',
            'employee_id' => $employeeOne->id,
        ]);
        $this->assertSame($prefix.'0002', $colliding->transaction_number);

        $created = TaskAssignmentBulkCreationService::create([
            'assignment_date' => '2026-12-17',
            'assignment_mode' => TaskAssignmentBulkCreationService::MODE_SELECTED,
            'employee_ids' => [$employeeOne->id, $employeeTwo->id],
            'items' => [
                ['task_id' => $task->id, 'status' => TaskStatus::PENDING->value, 'weight' => 100],
            ],
        ], $creator);

        $this->assertCount(2, $created);
        $numbers = $created->pluck('transaction_number')->all();
        $this->assertNotContains($prefix.'0002', $numbers);
        $this->assertCount(2, array_unique($numbers));
    }

    private function createManager(int $companyId, ?int $branchId = null, bool $canAccessAllBranches = true): User
    {
        $this->sequence++;
        $user = User::factory()->create([
            'name' => 'Manager '.$this->sequence,
            'email' => "manager{$this->sequence}@example.com",
            'user_type' => UserType::ADMIN->value,
            'status' => 'active',
        ]);

        Employee::query()->create([
            'user_id' => $user->id,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'employee_number' => 'MGR-'.$this->sequence,
            'employment_type' => 'full_time',
            'status' => 'active',
        ]);

        $permissions = [
            'view_any_task_assignment',
            'create_task_assignment',
            'update_task_assignment',
        ];
        if ($canAccessAllBranches) {
            $permissions[] = 'view_any_branch';
        }
        $user->givePermissionTo($permissions);

        return $user->refresh();
    }

    /**
     * @param  array<int, int>  $companyIds
     */
    private function createOwner(array $companyIds): User
    {
        $this->sequence++;
        $user = User::factory()->create([
            'name' => 'Owner '.$this->sequence,
            'email' => "owner{$this->sequence}@example.com",
            'user_type' => UserType::OWNER->value,
            'status' => 'active',
        ]);

        foreach ($companyIds as $companyId) {
            DB::table('owners')->insert([
                'user_id' => $user->id,
                'company_id' => $companyId,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $user->givePermissionTo([
            'view_any_task_assignment',
            'create_task_assignment',
            'update_task_assignment',
        ]);

        return $user->refresh();
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function createEmployee(
        int $companyId,
        ?int $branchId = null,
        string $userType = 'saudi_employee',
        string $employmentType = 'full_time',
        string $employeeStatus = 'active',
    ): array {
        $this->sequence++;
        $user = User::factory()->create([
            'name' => 'Employee '.$this->sequence,
            'email' => "employee{$this->sequence}@example.com",
            'user_type' => $userType,
            'status' => 'active',
        ]);

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'employee_number' => 'EMP-'.$this->sequence,
            'employment_type' => $employmentType,
            'status' => $employeeStatus,
        ]);

        return [$employee, $user];
    }

    private function createTask(string $name, float $defaultWeight): Task
    {
        $this->sequence++;

        return Task::query()->create([
            'task_code' => 'TSK-'.$this->sequence,
            'name' => $name,
            'default_weight' => $defaultWeight,
            'status' => 'active',
        ]);
    }
}
