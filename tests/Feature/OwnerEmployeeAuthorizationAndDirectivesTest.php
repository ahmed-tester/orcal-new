<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\UserType;
use App\Filament\Resources\Directives\DirectiveResource;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directives\Directive;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\User;
use App\Services\CompanyAccessScopeService;
use App\Services\DirectiveService;
use Filament\Actions\DeleteBulkAction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OwnerEmployeeAuthorizationAndDirectivesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('user_type')->default(UserType::SAUDI_EMPLOYEE->value);
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('trade_name')->nullable();
            $table->string('trade_name_en')->nullable();
            $table->string('company_number')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('parent_id')->nullable();
            $table->foreignId('manager_id')->nullable();
            $table->boolean('is_global')->default(false);
            $table->string('name');
            $table->string('department_code')->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('company_department', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id');
            $table->foreignId('company_id');
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('company_id')->nullable();
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('department_id')->nullable();
            $table->string('employee_number')->nullable();
            $table->decimal('basic_salary', 10, 2)->default(0);
            $table->string('contract_duration')->nullable();
            $table->json('metadata')->nullable();
            $table->string('employment_type')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('company_id');
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->string('name');
            $table->string('branch_code')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('leaves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id');
            $table->integer('days')->default(1);
            $table->string('status')->default('pending');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('directive_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('directives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable();
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('target_type')->default(Directive::TARGET_SELECTED);
            $table->foreignId('created_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('directive_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('directive_id');
            $table->foreignId('user_id')->nullable();
            $table->foreignId('employee_id')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_09_17_123833_create_permission_tables.php'))->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_owner_bypass_delegates_allowlisted_access_only_for_eligible_layer3_supervisors(): void
    {
        $companyA = Company::create(['trade_name' => 'Company A (Owned)']);
        $companyB = Company::create(['trade_name' => 'Company B (Supervised)']);
        $companyD = Company::create(['trade_name' => 'Company D (Out of Scope)']);

        $group = Department::create(['name' => 'Group', 'is_global' => true]);
        $main = Department::create(['name' => 'Main', 'is_global' => true, 'parent_id' => $group->id]);
        $sub = Department::create(['name' => 'Sub', 'is_global' => false, 'parent_id' => $main->id]);
        $sub->companies()->sync([$companyB->id]);

        $ahmed = User::create([
            'name' => 'Ahmed Owner Employee',
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);
        DB::table('owners')->insert(['user_id' => $ahmed->id, 'company_id' => $companyA->id]);
        Employee::create([
            'user_id' => $ahmed->id,
            'company_id' => $companyA->id,
            'department_id' => $sub->id,
        ]);

        $foreignUser = User::create([
            'name' => 'Foreign Sub Member',
            'user_type' => UserType::FOREIGN_EMPLOYEE,
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $foreignUser->id,
            'company_id' => $companyA->id,
            'department_id' => $sub->id,
        ]);

        $tempSaudiUser = User::create([
            'name' => 'Temporary Saudi Sub Member',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $tempSaudiUser->id,
            'company_id' => $companyA->id,
            'department_id' => $sub->id,
            'employment_type' => EmploymentType::TEMPORARY,
        ]);

        foreach (['view_any_company', 'update_company', 'delete_company', 'view_any_saudi_employee', 'delete_saudi_employee'] as $perm) {
            Permission::create(['name' => $perm, 'guard_name' => 'web']);
        }
        $ahmed->givePermissionTo(['view_any_company', 'view_any_saudi_employee']);
        $foreignUser->givePermissionTo(['view_any_company', 'view_any_saudi_employee']);
        $tempSaudiUser->givePermissionTo(['view_any_company', 'view_any_saudi_employee']);

        $employeeInA = Employee::create(['company_id' => $companyA->id]);
        $employeeInB = Employee::create(['company_id' => $companyB->id]);
        $employeeInD = Employee::create(['company_id' => $companyD->id]);

        // Owned Company A: full owner rights preserved
        $this->assertTrue(Gate::forUser($ahmed)->allows('view', $companyA));
        $this->assertTrue(Gate::forUser($ahmed)->allows('update', $companyA));
        $this->assertTrue(Gate::forUser($ahmed)->allows('delete', $companyA));
        $this->assertTrue(Gate::forUser($ahmed)->allows('delete', $employeeInA));

        // Supervised Company B via Layer 3: eligible active non-temporary Saudi receives allowlisted delegation
        // (Company update allowed, Company delete never delegated via Layer 3 supervision, Employee CRUD allowed)
        $this->assertTrue(Gate::forUser($ahmed)->allows('view', $companyB));
        $this->assertTrue(Gate::forUser($ahmed)->allows('update', $companyB));
        $this->assertFalse(Gate::forUser($ahmed)->allows('delete', $companyB));
        $this->assertTrue(Gate::forUser($ahmed)->allows('view', $employeeInB));
        $this->assertTrue(Gate::forUser($ahmed)->allows('delete', $employeeInB));

        // Out-of-scope Company D: update/delete and scoped query strictly denied even for an owner + Layer 3 supervisor
        $this->assertFalse(Gate::forUser($ahmed)->allows('update', $companyD));
        $this->assertFalse(Gate::forUser($ahmed)->allows('delete', $companyD));
        $this->assertFalse(Gate::forUser($ahmed)->allows('delete', $employeeInD));
        $this->actingAs($ahmed);
        $this->assertNotContains(
            $companyD->id,
            CompanyAccessScopeService::apply(Company::query())->pluck('id')->all()
        );

        // Foreign and Temporary Saudi members of the same Layer 3 department receive NO owner delegation on Company B
        $this->assertFalse(Gate::forUser($foreignUser)->allows('update', $companyB));
        $this->assertFalse(Gate::forUser($foreignUser)->allows('delete', $employeeInB));
        $this->assertFalse(Gate::forUser($tempSaudiUser)->allows('update', $companyB));
        $this->assertFalse(Gate::forUser($tempSaudiUser)->allows('delete', $employeeInB));

        // Super Admin retains full access everywhere
        $superAdmin = User::create([
            'name' => 'Super Admin',
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
        $this->assertTrue(Gate::forUser($superAdmin)->allows('delete', $companyA));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('delete', $companyB));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('delete', $companyD));
    }

    public function test_directive_recipients_and_counts_do_not_leak_employees_from_out_of_scope_companies(): void
    {
        $companyA = Company::create(['trade_name' => 'Company A']);
        $companyB = Company::create(['trade_name' => 'Company B']);
        $companyD = Company::create(['trade_name' => 'Company D (Out of Scope)']);

        $group = Department::create(['name' => 'Group', 'is_global' => true]);
        $main = Department::create(['name' => 'Main', 'is_global' => true, 'parent_id' => $group->id]);
        $sub = Department::create(['name' => 'Sub', 'is_global' => false, 'parent_id' => $main->id]);
        $sub->companies()->sync([$companyB->id]);

        $superAdmin = User::create([
            'name' => 'Super Admin',
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);

        $ahmed = User::create([
            'name' => 'Ahmed',
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);
        DB::table('owners')->insert(['user_id' => $ahmed->id, 'company_id' => $companyA->id]);
        Employee::create([
            'user_id' => $ahmed->id,
            'company_id' => $companyA->id,
            'department_id' => $sub->id,
        ]);

        $userB = User::create(['name' => 'Emp B User', 'user_type' => UserType::SAUDI_EMPLOYEE]);
        $userD = User::create(['name' => 'Emp D User', 'user_type' => UserType::SAUDI_EMPLOYEE]);
        $employeeInB = Employee::create(['user_id' => $userB->id, 'company_id' => $companyB->id]);
        $employeeInD = Employee::create(['user_id' => $userD->id, 'company_id' => $companyD->id]);

        $directive = Directive::create([
            'title' => 'Cross-company directive',
            'body' => 'Body',
            'target_type' => Directive::TARGET_SELECTED,
            'created_by' => $superAdmin->id,
        ]);

        $directive->recipients()->create([
            'user_id' => $userB->id,
            'employee_id' => $employeeInB->id,
            'acknowledged_at' => now(),
        ]);
        $directive->recipients()->create([
            'user_id' => $userD->id,
            'employee_id' => $employeeInD->id,
            'acknowledged_at' => now(),
        ]);

        // Ahmed sees the directive, but ONLY recipient B (never D) in both list counts and relation query
        $this->actingAs($ahmed);
        $fetched = DirectiveResource::getEloquentQuery()->first();
        $this->assertNotNull($fetched);
        $this->assertSame(1, (int) $fetched->recipients_count);
        $this->assertSame(1, (int) $fetched->acknowledged_recipients_count);

        $visibleRecipientEmployeeIds = DirectiveResource::scopeRecipientsQuery(
            $directive->recipients()->getQuery(),
            $ahmed,
            $directive,
        )->pluck('employee_id')->all();
        $this->assertSame([$employeeInB->id], $visibleRecipientEmployeeIds);

        // Ahmed does NOT get owner bypass to delete a cross-company directive he did not create
        $this->assertFalse(Gate::forUser($ahmed)->allows('delete', $directive));

        // Super Admin sees all recipients and full counts
        $this->actingAs($superAdmin);
        $adminFetched = DirectiveResource::getEloquentQuery()->first();
        $this->assertSame(2, (int) $adminFetched->recipients_count);
        $this->assertSame(2, (int) $adminFetched->acknowledged_recipients_count);

        $adminVisibleIds = DirectiveResource::scopeRecipientsQuery(
            $directive->recipients()->getQuery(),
            $superAdmin,
            $directive,
        )->orderBy('employee_id')->pluck('employee_id')->all();
        $this->assertSame([$employeeInB->id, $employeeInD->id], $adminVisibleIds);
    }

    public function test_bulk_delete_action_enforces_per_record_authorization_for_owner_employees_and_layer3_supervisors(): void
    {
        $companyA = Company::create(['trade_name' => 'Company A (Owned)']);
        $companyB = Company::create(['trade_name' => 'Company B (Supervised)']);
        $companyD = Company::create(['trade_name' => 'Company D (Out of Scope)']);

        $group = Department::create(['name' => 'Group', 'is_global' => true]);
        $main = Department::create(['name' => 'Main', 'is_global' => true, 'parent_id' => $group->id]);
        $sub = Department::create(['name' => 'Sub', 'is_global' => false, 'parent_id' => $main->id]);
        $sub->companies()->sync([$companyB->id]);

        $ahmed = User::create([
            'name' => 'Ahmed',
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);
        DB::table('owners')->insert(['user_id' => $ahmed->id, 'company_id' => $companyA->id]);
        Employee::create([
            'user_id' => $ahmed->id,
            'company_id' => $companyA->id,
            'department_id' => $sub->id,
        ]);

        $foreignUser = User::create([
            'name' => 'Foreign Sub User',
            'user_type' => UserType::FOREIGN_EMPLOYEE,
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $foreignUser->id,
            'company_id' => $companyA->id,
            'department_id' => $sub->id,
        ]);

        foreach (['view_any_branch', 'delete_branch', 'view_any_leave', 'delete_leave', 'view_any_saudi_employee', 'delete_saudi_employee'] as $perm) {
            Permission::create(['name' => $perm, 'guard_name' => 'web']);
        }
        $ahmed->givePermissionTo(['view_any_branch', 'view_any_leave', 'view_any_saudi_employee']);
        $foreignUser->givePermissionTo(['view_any_branch', 'view_any_leave', 'view_any_saudi_employee']);

        $branchA = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A']);
        $branchB = Branch::create(['company_id' => $companyB->id, 'name' => 'Branch B']);
        $branchD = Branch::create(['company_id' => $companyD->id, 'name' => 'Branch D']);

        $empA = Employee::create(['company_id' => $companyA->id]);
        $empB = Employee::create(['company_id' => $companyB->id]);
        $empD = Employee::create(['company_id' => $companyD->id]);

        $leaveA = Leave::create(['employee_id' => $empA->id, 'status' => 'pending']);
        $leaveB = Leave::create(['employee_id' => $empB->id, 'status' => 'pending']);
        $leaveD = Leave::create(['employee_id' => $empD->id, 'status' => 'pending']);

        $this->actingAs($ahmed);

        $bulkDelete = DeleteBulkAction::make();
        $this->assertTrue($bulkDelete->shouldAuthorizeIndividualRecords());

        // Owned Company A & Supervised Company B records: allowed for eligible Saudi Layer 3 supervisor
        $this->assertTrue($bulkDelete->getIndividualRecordAuthorizationResponse($branchA)->allowed());
        $this->assertTrue($bulkDelete->getIndividualRecordAuthorizationResponse($empA)->allowed());
        $this->assertTrue($bulkDelete->getIndividualRecordAuthorizationResponse($leaveA)->allowed());
        $this->assertTrue($bulkDelete->getIndividualRecordAuthorizationResponse($branchB)->allowed());
        $this->assertTrue($bulkDelete->getIndividualRecordAuthorizationResponse($empB)->allowed());
        $this->assertTrue($bulkDelete->getIndividualRecordAuthorizationResponse($leaveB)->allowed());

        // Out-of-scope Company D records: strictly denied
        $this->assertFalse($bulkDelete->getIndividualRecordAuthorizationResponse($branchD)->allowed());
        $this->assertFalse($bulkDelete->getIndividualRecordAuthorizationResponse($empD)->allowed());
        $this->assertFalse($bulkDelete->getIndividualRecordAuthorizationResponse($leaveD)->allowed());

        // Foreign Layer 3 member: denied on Company B without explicit delete_* permissions
        $this->actingAs($foreignUser);
        $this->assertFalse($bulkDelete->getIndividualRecordAuthorizationResponse($branchB)->allowed());
        $this->assertFalse($bulkDelete->getIndividualRecordAuthorizationResponse($empB)->allowed());
        $this->assertFalse($bulkDelete->getIndividualRecordAuthorizationResponse($leaveB)->allowed());
    }

    public function test_sync_recipients_preserves_unacknowledged_recipients_outside_editors_scope(): void
    {
        $companyA = Company::create(['trade_name' => 'Company A']);
        $companyB = Company::create(['trade_name' => 'Company B']);
        $companyD = Company::create(['trade_name' => 'Company D (Out of Scope)']);

        $group = Department::create(['name' => 'Group', 'is_global' => true]);
        $main = Department::create(['name' => 'Main', 'is_global' => true, 'parent_id' => $group->id]);
        $sub = Department::create(['name' => 'Sub', 'is_global' => false, 'parent_id' => $main->id]);
        $sub->companies()->sync([$companyB->id]);

        $superAdmin = User::create([
            'name' => 'Super Admin',
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);

        $ahmed = User::create([
            'name' => 'Ahmed',
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);
        DB::table('owners')->insert(['user_id' => $ahmed->id, 'company_id' => $companyA->id]);
        Employee::create([
            'user_id' => $ahmed->id,
            'company_id' => $companyA->id,
            'department_id' => $sub->id,
        ]);

        $userB = User::create(['name' => 'Emp B', 'user_type' => UserType::SAUDI_EMPLOYEE]);
        $userD = User::create(['name' => 'Emp D', 'user_type' => UserType::SAUDI_EMPLOYEE]);
        $employeeInB = Employee::create(['user_id' => $userB->id, 'company_id' => $companyB->id]);
        $employeeInD = Employee::create(['user_id' => $userD->id, 'company_id' => $companyD->id]);

        $directive = Directive::create([
            'title' => 'Shared Directive',
            'body' => 'Body',
            'target_type' => Directive::TARGET_SELECTED,
            'created_by' => $superAdmin->id,
        ]);

        // Both recipients are UNACKNOWLEDGED
        $directive->recipients()->create([
            'user_id' => $userB->id,
            'employee_id' => $employeeInB->id,
            'acknowledged_at' => null,
        ]);
        $directive->recipients()->create([
            'user_id' => $userD->id,
            'employee_id' => $employeeInD->id,
            'acknowledged_at' => null,
        ]);

        // Ahmed edits and saves keeping employeeInB -> employeeInD (out of scope) must NOT be deleted
        $this->actingAs($ahmed);
        DirectiveService::syncRecipients($directive, [$employeeInB->id]);

        $remainingIds = $directive->recipients()->orderBy('employee_id')->pluck('employee_id')->all();
        $this->assertSame([$employeeInB->id, $employeeInD->id], $remainingIds);

        // Ahmed unselects employeeInB (in scope) -> employeeInB is removed, employeeInD is STILL preserved
        DirectiveService::syncRecipients($directive, []);

        $remainingAfterRemove = $directive->recipients()->pluck('employee_id')->all();
        $this->assertSame([$employeeInD->id], $remainingAfterRemove);

        // TARGET_ALL sync by Ahmed also preserves out-of-scope unacknowledged recipient D
        $directive->update(['target_type' => Directive::TARGET_ALL]);
        DirectiveService::syncRecipients($directive);

        $this->assertTrue(
            $directive->recipients()->where('employee_id', $employeeInD->id)->exists()
        );
    }
}
