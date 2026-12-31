<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeReward;
use App\Models\Leave;
use App\Models\User;
use App\Services\AI\EmployeeNameMatcher;
use App\Services\AI\GeminiToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SmartImportSecurityStep4Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        EmployeeNameMatcher::reset();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'create_attendance',
            'create_leave',
            'create_employee_reward',
            'create_saudi_employee',
            'create_foreign_employee',
            'create_branch',
            'create_attendance_device',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
    }

    public function test_employee_name_matcher_never_matches_similar_or_companyless_employees_outside_scope(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Co', 'legal_name' => 'Alpha Co LLC', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Beta Co', 'legal_name' => 'Beta Co LLC', 'status' => 'active']);

        $userB = User::factory()->create(['name' => 'محمد أحمد السالم', 'user_type' => 'saudi_employee', 'status' => 'active']);
        $empB = Employee::create([
            'user_id' => $userB->id,
            'company_id' => $companyB->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
            'metadata' => ['name_en' => 'MOHAMMED AHMED ALSALEM'],
        ]);

        // Company-less employee (company_id = null) must never leak into a company-scoped lookup
        $userNoCo = User::factory()->create(['name' => 'خالد فهد العتيبي', 'user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $userNoCo->id,
            'company_id' => null,
            'basic_salary' => 4500,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        EmployeeNameMatcher::reset();

        // Scoped to Company A: exact, fuzzy, bilingual, and company-less names must all return null
        $this->assertNull(EmployeeNameMatcher::resolveEmployee('محمد أحمد السالم', $companyA->id));
        $this->assertNull(EmployeeNameMatcher::resolveEmployee('محمد احمد سالم', $companyA->id));
        $this->assertNull(EmployeeNameMatcher::resolveEmployee('MOHAMMED AHMED ALSALEM', $companyA->id));
        $this->assertNull(EmployeeNameMatcher::find('خالد فهد العتيبي', $companyA->id));

        // Allowed company allow-list also blocks Company B and company-less records
        $this->assertNull(EmployeeNameMatcher::resolveEmployee('محمد أحمد السالم', null, [$companyA->id]));
        $this->assertNull(EmployeeNameMatcher::resolveEmployee('محمد أحمد السالم', $companyB->id, [$companyA->id]));
        $this->assertNull(EmployeeNameMatcher::resolveEmployee('محمد أحمد السالم', null, []));

        // Inside Company B scope: matches cleanly (including hamza-normalized Arabic name)
        $matched = EmployeeNameMatcher::resolveEmployee('محمد احمد السالم', $companyB->id, [$companyB->id]);
        $this->assertNotNull($matched);
        $this->assertSame($empB->id, $matched->id);
    }

    public function test_hr_tools_reject_out_of_scope_employee_names_without_creating_phantom_employees(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Co', 'legal_name' => 'Alpha Co LLC', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Beta Co', 'legal_name' => 'Beta Co LLC', 'status' => 'active']);

        // Actor scoped strictly to Company A
        $actorA = User::factory()->create(['name' => 'HR Alpha', 'user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $actorA->id,
            'company_id' => $companyA->id,
            'basic_salary' => 6000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $actorA->givePermissionTo(['create_attendance', 'create_leave', 'create_employee_reward']);

        // Target employee exists ONLY in Company B
        $userB = User::factory()->create(['name' => 'سعد عبدالله القحطاني', 'user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $userB->id,
            'company_id' => $companyB->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        EmployeeNameMatcher::reset();
        $initialEmployeeCount = Employee::count();
        $registry = new GeminiToolRegistry;

        $attRes = $registry->executeTool('create_attendance_record', [
            'employee_identifier' => 'سعد عبدالله القحطاني',
            'date' => '2026-12-30',
        ], $actorA);

        $leaveRes = $registry->executeTool('create_leave_record', [
            'employee_identifier' => 'سعد عبدالله القحطاني',
            'start_date' => '2026-12-30',
            'end_date' => '2026-12-31',
        ], $actorA);

        $rewardRes = $registry->executeTool('create_employee_reward', [
            'employee_identifier' => 'سعد عبدالله القحطاني',
            'amount' => 500,
        ], $actorA);

        $this->assertFalse($attRes['success']);
        $this->assertFalse($leaveRes['success']);
        $this->assertFalse($rewardRes['success']);

        // Zero attendance/leave/reward rows AND zero phantom employees created
        $this->assertSame(0, Attendance::count());
        $this->assertSame(0, Leave::count());
        $this->assertSame(0, EmployeeReward::count());
        $this->assertSame($initialEmployeeCount, Employee::count());
    }

    public function test_saudi_employee_tool_cannot_auto_create_unauthorized_company_and_uses_authorized_scope(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Co', 'legal_name' => 'Alpha Co LLC', 'status' => 'active']);

        $actorA = User::factory()->create(['name' => 'HR Alpha', 'user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $actorA->id,
            'company_id' => $companyA->id,
            'basic_salary' => 6000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $actorA->givePermissionTo('create_saudi_employee');

        $registry = new GeminiToolRegistry;

        // Providing an unknown company_name must NOT auto-create a new company
        $denied = $registry->executeTool('create_saudi_employee', [
            'name' => 'فهد ناصر الدوسري',
            'national_id' => '1099887766',
            'company_name' => 'Ghost Unapproved Co',
        ], $actorA);

        $this->assertFalse($denied['success']);
        $this->assertSame('company_not_found_in_scope', $denied['error_code']);
        $this->assertSame(1, Company::count());

        // Without company_name, auto-resolves to actor's single authorized company (Company A)
        $allowed = $registry->executeTool('create_saudi_employee', [
            'name' => 'فهد ناصر الدوسري',
            'national_id' => '1099887766',
            'basic_salary' => 5500,
        ], $actorA);

        $this->assertTrue($allowed['success'], (string) ($allowed['message'] ?? 'unknown error'));
        $this->assertSame(1, Company::count());
        $created = Employee::whereHas('user', fn ($q) => $q->where('name', 'فهد ناصر الدوسري'))->first();
        $this->assertNotNull($created);
        $this->assertSame($companyA->id, $created->company_id);
    }
}
