<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\UserType;
use App\Filament\Resources\Leaves\LeaveResource;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Layer3CompanySupervisionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Batch2ScopeDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeEmployee(Company $company, Branch $branch, Department $department, string $name): Employee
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

        EmployeeDetail::create(['employee_id' => $employee->id, 'nationality' => 'Saudi']);

        return $employee;
    }

    public function test_leave_badge_follows_supervised_companies_and_drops_after_revocation(): void
    {
        $companyA = Company::create(['trade_name' => 'Company A', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Company B', 'status' => 'active']);
        $branchA = Branch::create(['company_id' => $companyA->id, 'name' => 'A1', 'status' => 'active']);
        $branchB1 = Branch::create(['company_id' => $companyB->id, 'name' => 'B1', 'status' => 'active']);
        $branchB2 = Branch::create(['company_id' => $companyB->id, 'name' => 'B2', 'status' => 'active']);

        $layer1 = Department::create(['name' => 'Group', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'General', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3 = Department::create(['name' => 'Supervision B', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $layer3->companies()->sync([$companyB->id]);

        $supervisor = $this->makeEmployee($companyA, $branchA, $layer3, 'Supervisor')->user;
        $staffA = $this->makeEmployee($companyA, $branchA, $layer3, 'Staff A');
        $staffB1 = $this->makeEmployee($companyB, $branchB1, $layer3, 'Staff B1');
        $staffB2 = $this->makeEmployee($companyB, $branchB2, $layer3, 'Staff B2');

        $type = LeaveType::create(['name' => 'Annual', 'company_id' => null]);
        foreach ([$staffA, $staffB1, $staffB2] as $staff) {
            Leave::create([
                'employee_id' => $staff->id,
                'leave_type_id' => $type->id,
                'start_date' => now()->toDateString(),
                'end_date' => now()->toDateString(),
                'status' => 'pending',
            ]);
        }

        $this->actingAs($supervisor);
        app(CompanyAuthorizationService::class)->invalidateCache();
        Layer3CompanySupervisionService::clearCache();

        // Supervised company B: all of its branches; company A and its own branch are not covered.
        $this->assertSame('2', LeaveResource::getNavigationBadge());

        // Revoking supervision removes the managed scope immediately.
        $layer3->companies()->sync([]);
        app(CompanyAuthorizationService::class)->invalidateCache();
        Layer3CompanySupervisionService::clearCache();

        $this->assertNull(LeaveResource::getNavigationBadge());
    }
}
