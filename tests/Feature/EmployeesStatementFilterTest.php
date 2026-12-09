<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeesStatementFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_statement_nationality_filter_options_keep_requested_order_and_keys(): void
    {
        $expectedKeys = [
            'saudi',
            'owners_only',
            'saudi_and_owners',
            'foreign',
            'all',
        ];

        $this->assertSame($expectedKeys, array_keys(__('employees.statement.nationalities', [], 'ar')));
        $this->assertSame($expectedKeys, array_keys(__('employees.statement.nationalities', [], 'en')));
    }

    public function test_employees_statement_filters_saudi_owners_foreign_and_all_correctly(): void
    {
        $admin = User::factory()->create(['user_type' => UserType::SUPER_ADMIN->value]);

        $company = Company::create([
            'trade_name' => 'شركة اختبار الفلاتر',
            'company_number' => 'COM-777',
            'status' => 'active',
        ]);

        $saudiUser = User::factory()->create([
            'name' => 'موظف سعودي تجريبي',
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
        ]);
        Employee::create([
            'user_id' => $saudiUser->id,
            'company_id' => $company->id,
            'employee_number' => 'EMP-S-001',
            'status' => 'active',
        ]);

        $foreignUser = User::factory()->create([
            'name' => 'موظف أجنبي تجريبي',
            'user_type' => UserType::FOREIGN_EMPLOYEE->value,
        ]);
        Employee::create([
            'user_id' => $foreignUser->id,
            'company_id' => $company->id,
            'employee_number' => 'EMP-F-001',
            'status' => 'active',
        ]);

        $ownerUser = User::factory()->create([
            'name' => 'مالك منشأة تجريبي',
            'user_type' => UserType::OWNER->value,
        ]);
        Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $company->id,
            'national_id' => '1099999999',
            'status' => 'active',
        ]);

        // 1. Saudi employees only
        $this->actingAs($admin)
            ->get(route('exports.employees-statement', ['statement_type' => 'all', 'nationality' => 'saudi']))
            ->assertOk()
            ->assertSee('موظف سعودي تجريبي')
            ->assertDontSee('موظف أجنبي تجريبي')
            ->assertDontSee('مالك منشأة تجريبي');

        // 2. Owners only
        $this->actingAs($admin)
            ->get(route('exports.employees-statement', ['statement_type' => 'all', 'nationality' => 'owners_only']))
            ->assertOk()
            ->assertSee('مالك منشأة تجريبي')
            ->assertDontSee('موظف سعودي تجريبي')
            ->assertDontSee('موظف أجنبي تجريبي');

        // 3. Saudi employees and owners
        $this->actingAs($admin)
            ->get(route('exports.employees-statement', ['statement_type' => 'all', 'nationality' => 'saudi_and_owners']))
            ->assertOk()
            ->assertSee('موظف سعودي تجريبي')
            ->assertSee('مالك منشأة تجريبي')
            ->assertDontSee('موظف أجنبي تجريبي');

        // 4. Foreign employees only
        $this->actingAs($admin)
            ->get(route('exports.employees-statement', ['statement_type' => 'all', 'nationality' => 'foreign']))
            ->assertOk()
            ->assertSee('موظف أجنبي تجريبي')
            ->assertDontSee('موظف سعودي تجريبي')
            ->assertDontSee('مالك منشأة تجريبي');

        // 5. All
        $this->actingAs($admin)
            ->get(route('exports.employees-statement', ['statement_type' => 'all', 'nationality' => 'all']))
            ->assertOk()
            ->assertSee('موظف سعودي تجريبي')
            ->assertSee('موظف أجنبي تجريبي')
            ->assertSee('مالك منشأة تجريبي');
    }
}
