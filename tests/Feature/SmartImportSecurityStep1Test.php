<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\User;
use App\Services\AI\Contracts\GeminiToolInterface;
use App\Services\AI\GeminiToolRegistry;
use App\Services\AI\Security\SmartImportCompanyResolver;
use App\Services\AI\Security\SmartImportToolCatalog;
use App\Services\AI\Security\SmartImportToolScope;
use App\Services\AI\Security\SmartImportUserContext;
use App\Services\AI\Tools\CreateEmployeeTool;
use App\Services\AI\Tools\CreateSupervisionShiftTool;
use App\Services\AI\Tools\DisburseSalaryTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class SmartImportSecurityStep1Test extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_covers_all_47_tool_files_with_unique_names_and_matches_registry(): void
    {
        $catalog = new SmartImportToolCatalog;
        $registry = new GeminiToolRegistry;

        $toolFiles = glob(app_path('Services/AI/Tools/*.php')) ?: [];
        $this->assertCount(47, $toolFiles);
        $this->assertCount(47, $catalog->all());
        $this->assertCount(45, $catalog->registered());
        $this->assertCount(44, $catalog->exposedToGemini());
        $this->assertCount(2, $catalog->unregisteredExceptions());

        // Verify every tool file on disk is mapped in the catalog with matching getName().
        foreach ($toolFiles as $file) {
            $className = 'App\\Services\\AI\\Tools\\'.basename($file, '.php');
            $this->assertTrue(class_exists($className), "Tool class {$className} should exist.");

            $instance = new $className;
            $this->assertInstanceOf(GeminiToolInterface::class, $instance);

            $definition = $catalog->getOrFail($instance->getName());
            $this->assertSame($className, $definition->toolClass);
        }

        // Verify 1-to-1 parity between catalog and live GeminiToolRegistry + declarations.
        $catalog->validateAgainstRegistry($registry);

        // Verify known disabled & unregistered exceptions explicitly.
        $disburse = $catalog->getOrFail('disburse_payroll_salary');
        $this->assertSame(DisburseSalaryTool::class, $disburse->toolClass);
        $this->assertTrue($disburse->registered);
        $this->assertFalse($disburse->exposedToGemini);
        $this->assertTrue($disburse->isDisabled());

        $legacyEmployee = $catalog->getOrFail('create_employee_record');
        $this->assertSame(CreateEmployeeTool::class, $legacyEmployee->toolClass);
        $this->assertFalse($legacyEmployee->registered);
        $this->assertFalse($legacyEmployee->exposedToGemini);
        $this->assertSame(SmartImportToolScope::DISABLED, $legacyEmployee->scope);

        $supervisionShift = $catalog->getOrFail('create_supervision_shift');
        $this->assertSame(CreateSupervisionShiftTool::class, $supervisionShift->toolClass);
        $this->assertFalse($supervisionShift->registered);
        $this->assertFalse($supervisionShift->exposedToGemini);
        $this->assertSame(SmartImportToolScope::DISABLED, $supervisionShift->scope);
    }

    public function test_catalog_fails_closed_for_unknown_tool_name(): void
    {
        $catalog = new SmartImportToolCatalog;

        $this->assertNull($catalog->find('non_existent_tool'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown Smart Import tool definition: non_existent_tool');

        $catalog->getOrFail('non_existent_tool');
    }

    public function test_registry_rejects_duplicate_tool_name_registration(): void
    {
        $registry = new GeminiToolRegistry;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Duplicate Gemini tool name registered: disburse_payroll_salary');

        $registry->register(new DisburseSalaryTool);
    }

    public function test_company_resolver_enforces_user_scope_and_never_falls_back_to_first_company(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Trading', 'legal_name' => 'Alpha Trading LLC', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Beta Logistics', 'legal_name' => 'Beta Logistics LLC', 'status' => 'active']);
        $companyC = Company::create(['trade_name' => 'Alpha Holdings', 'legal_name' => 'Alpha Holdings LLC', 'status' => 'active']);

        $branchA = Branch::create(['company_id' => $companyA->id, 'name' => 'Riyadh Branch', 'status' => 'active']);

        // 1. Single-company employee with branch restriction
        $employeeUser = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $employeeUser->id,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'basic_salary' => 4000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        $employeeContext = SmartImportUserContext::forUser($employeeUser, fresh: true);
        $resolver = new SmartImportCompanyResolver;

        $this->assertFalse($employeeContext->isSuperAdmin);
        $this->assertSame([$companyA->id], $employeeContext->accessibleCompanyIds);
        $this->assertTrue($employeeContext->hasSingleAccessibleCompany());

        // Auto-resolves unambiguous single accessible company
        $implicit = $resolver->resolve($employeeContext, []);
        $this->assertTrue($implicit->resolved);
        $this->assertSame($companyA->id, $implicit->companyId);

        // Rejects explicit company_id outside user scope
        $outOfScopeId = $resolver->resolve($employeeContext, ['company_id' => $companyB->id]);
        $this->assertFalse($outOfScopeId->resolved);
        $this->assertSame('company_out_of_scope', $outOfScopeId->errorCode);

        // Rejects explicit company_name belonging to unauthorized company
        $outOfScopeName = $resolver->resolve($employeeContext, ['company_name' => 'Beta Logistics']);
        $this->assertFalse($outOfScopeName->resolved);
        $this->assertSame('company_not_found_in_scope', $outOfScopeName->errorCode);

        // Resolves authorized company by name
        $inScopeName = $resolver->resolve($employeeContext, ['company_name' => 'Alpha Trading']);
        $this->assertTrue($inScopeName->resolved);
        $this->assertSame($companyA->id, $inScopeName->companyId);

        // 2. Multi-company owner: missing company must fail closed (never Company::first())
        $ownerUser = User::factory()->create(['user_type' => 'owner', 'status' => 'active']);
        Owner::create(['user_id' => $ownerUser->id, 'company_id' => $companyA->id]);
        Owner::create(['user_id' => $ownerUser->id, 'company_id' => $companyC->id]);

        $ownerContext = SmartImportUserContext::forUser($ownerUser, fresh: true);
        $this->assertFalse($ownerContext->hasSingleAccessibleCompany());

        $missingRequired = $resolver->resolve($ownerContext, [], required: true);
        $this->assertFalse($missingRequired->resolved);
        $this->assertSame('company_required', $missingRequired->errorCode);

        // Optional catalog allows null company when not required
        $missingOptional = $resolver->resolve($ownerContext, [], required: false);
        $this->assertTrue($missingOptional->resolved);
        $this->assertNull($missingOptional->companyId);

        // Ambiguous partial match across two accessible companies fails closed
        $ambiguous = $resolver->resolve($ownerContext, ['company_name' => 'Alpha']);
        $this->assertFalse($ambiguous->resolved);
        $this->assertSame('company_ambiguous', $ambiguous->errorCode);

        // Exact match disambiguates cleanly
        $exact = $resolver->resolve($ownerContext, ['company_name' => 'Alpha Holdings']);
        $this->assertTrue($exact->resolved);
        $this->assertSame($companyC->id, $exact->companyId);

        // 3. Inactive user is rejected
        $inactiveUser = User::factory()->create(['user_type' => 'super_admin', 'status' => 'inactive']);
        $inactiveContext = SmartImportUserContext::forUser($inactiveUser, fresh: true);
        $inactiveRes = $resolver->resolve($inactiveContext, ['company_id' => $companyA->id]);
        $this->assertFalse($inactiveRes->resolved);
        $this->assertSame('inactive_user', $inactiveRes->errorCode);
    }
}
