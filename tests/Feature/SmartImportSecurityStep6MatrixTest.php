<?php

namespace Tests\Feature;

use App\Filament\Pages\SmartFileImport;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\User;
use App\Services\AI\GeminiToolRegistry;
use App\Services\AI\Security\SmartImportAuthorizationService;
use App\Services\AI\Security\SmartImportToolCatalog;
use App\Services\AI\Security\SmartImportToolScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SmartImportSecurityStep6MatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $catalog = new SmartImportToolCatalog;
        foreach ($catalog->registered() as $definition) {
            if ($definition->permission !== null) {
                Permission::findOrCreate($definition->permission, 'web');
            }
        }
        Permission::findOrCreate('manage_smart_import', 'web');
    }

    public function test_full_45_tool_matrix_enforces_authorization_boundaries_across_all_actor_profiles(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Co', 'legal_name' => 'Alpha Co LLC', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Beta Co', 'legal_name' => 'Beta Co LLC', 'status' => 'active']);

        $superAdmin = User::factory()->create(['user_type' => 'super_admin', 'status' => 'active']);
        $inactiveSuperAdmin = User::factory()->create(['user_type' => 'super_admin', 'status' => 'inactive']);

        $zeroPermEmployee = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $zeroPermEmployee->id,
            'company_id' => $companyA->id,
            'basic_salary' => 4000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        $ownerA = User::factory()->create(['user_type' => 'owner', 'status' => 'active']);
        Owner::create(['user_id' => $ownerA->id, 'company_id' => $companyA->id]);

        $catalog = new SmartImportToolCatalog;
        $authorizer = new SmartImportAuthorizationService($catalog);
        $registered = $catalog->registered();
        $this->assertCount(45, $registered);

        foreach ($registered as $toolName => $definition) {
            // 1. Unauthenticated actor: every registered tool MUST be denied
            $unauthDecision = $authorizer->authorizeToolExecution($toolName, ['company_id' => $companyA->id], null);
            $this->assertFalse($unauthDecision->allowed, "Unauthenticated must be denied for {$toolName}");

            // 2. Inactive super admin: every registered tool MUST be denied
            $inactiveDecision = $authorizer->authorizeToolExecution($toolName, ['company_id' => $companyA->id], $inactiveSuperAdmin);
            $this->assertFalse($inactiveDecision->allowed, "Inactive super admin must be denied for {$toolName}");

            // 3. Zero-permission employee: only AUTHENTICATED_USER (create_ticket_record) allowed
            $empDecision = $authorizer->authorizeToolExecution($toolName, ['company_id' => $companyA->id], $zeroPermEmployee);
            if ($definition->scope === SmartImportToolScope::AUTHENTICATED_USER) {
                $this->assertTrue($empDecision->allowed, "Authenticated user should be allowed for {$toolName}");
            } else {
                $this->assertFalse($empDecision->allowed, "Zero-permission employee must be denied for {$toolName}");
            }

            // 4. Owner of Company A:
            //    - GLOBAL_EXPLICIT (sensitive, general, funds) MUST be denied without explicit permission,
            //      except create_company_record which Decision #2 allows for active owners via canCreateCompany()
            //    - DISABLED MUST be denied
            //    - COMPANY_SCOPED targeting Company B MUST be denied (company_out_of_scope)
            if ($definition->scope === SmartImportToolScope::GLOBAL_EXPLICIT) {
                $ownerGlobal = $authorizer->authorizeToolExecution($toolName, ['company_id' => $companyA->id], $ownerA);
                if ($toolName === 'create_company_record') {
                    $this->assertTrue($ownerGlobal->allowed, 'Active owner is allowed create_company_record per Decision #2');
                } else {
                    $this->assertFalse($ownerGlobal->allowed, "Owner without explicit permission must be denied global tool {$toolName}");
                    $this->assertSame('forbidden_global_permission', $ownerGlobal->errorCode);
                }
            } elseif ($definition->scope === SmartImportToolScope::COMPANY_SCOPED) {
                $ownerCrossCo = $authorizer->authorizeToolExecution($toolName, ['company_id' => $companyB->id], $ownerA);
                $this->assertFalse($ownerCrossCo->allowed, "Owner of Company A must be denied {$toolName} for Company B");
                $this->assertSame('company_out_of_scope', $ownerCrossCo->errorCode);
            }

            // 5. Active Super Admin with explicit Company A: all 44 active tools allowed; disabled tool still denied
            $adminDecision = $authorizer->authorizeToolExecution($toolName, ['company_id' => $companyA->id], $superAdmin);
            if ($definition->isDisabled()) {
                $this->assertFalse($adminDecision->allowed, "Disabled tool {$toolName} must remain denied even for super admin");
                $this->assertSame('tool_disabled', $adminDecision->errorCode);
            } else {
                $this->assertTrue($adminDecision->allowed, "Active super admin should be allowed for {$toolName} (got: {$adminDecision->errorCode})");
            }
        }
    }

    public function test_sensitive_user_tool_blocks_super_admin_privilege_escalation_and_entry_gate_stays_closed(): void
    {
        $adminCreator = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        $adminCreator->givePermissionTo('create_admin');

        $registry = new GeminiToolRegistry;
        $escalation = $registry->executeTool('create_user_record', [
            'name' => 'Rogue Super Admin',
            'email' => 'rogue@example.test',
            'user_type' => 'super_admin',
        ], $adminCreator);

        $this->assertFalse($escalation['success']);
        $this->assertDatabaseMissing('users', ['email' => 'rogue@example.test']);

        // Entry gate remains closed without explicit manage_smart_import permission
        $this->actingAs($adminCreator);
        $this->assertFalse(SmartFileImport::canAccess());
    }

    public function test_no_registered_ai_tool_falls_back_to_first_company(): void
    {
        $catalog = new SmartImportToolCatalog;

        foreach ($catalog->registered() as $toolName => $definition) {
            $reflection = new \ReflectionClass($definition->toolClass);
            $source = (string) file_get_contents((string) $reflection->getFileName());

            $this->assertStringNotContainsString(
                'Company::first()',
                $source,
                "Registered tool {$toolName} ({$definition->toolClass}) must not fall back to Company::first()."
            );
        }
    }
}
