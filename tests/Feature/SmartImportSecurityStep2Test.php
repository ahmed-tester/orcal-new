<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Faq;
use App\Models\User;
use App\Services\AI\GeminiProcessorService;
use App\Services\AI\GeminiToolRegistry;
use App\Services\AI\Security\SmartImportAuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SmartImportSecurityStep2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'create_branch',
            'create_faq',
            'create_company',
            'create_saudi_employee',
            'create_customer',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
    }

    public function test_unauthenticated_calls_fail_closed_across_direct_confirmed_and_automatic_paths(): void
    {
        $company = Company::create(['trade_name' => 'Auth Co', 'legal_name' => 'Auth Co LLC', 'status' => 'active']);
        $registry = new GeminiToolRegistry;

        // 1. Direct registry call
        $direct = $registry->executeTool('create_faq_record', [
            'question' => 'Unauthenticated Q',
            'answer' => 'Should not be created',
        ]);

        // 2. Confirmed batch call
        $processor = new GeminiProcessorService($registry);
        $confirmed = $processor->executeExtractedRecords([
            [
                'tool' => 'create_faq_record',
                'title' => 'FAQ 1',
                'arguments' => [
                    'question' => 'Unauthenticated Q',
                    'answer' => 'Should not be created',
                ],
            ],
        ], ['company_id' => $company->id]);

        // 3. Automatic processFile path (stubbing analyzeFile to return extracted record)
        $autoProcessor = new class($registry) extends GeminiProcessorService
        {
            public function analyzeFile(string $filePath, string $disk = 'public', ?array $allowedTools = null, ?User $actor = null): array
            {
                return [
                    'success' => true,
                    'records' => [
                        [
                            'tool' => 'create_faq_record',
                            'title' => 'FAQ Auto',
                            'arguments' => [
                                'question' => 'Unauthenticated Auto Q',
                                'answer' => 'Should not be created',
                            ],
                        ],
                    ],
                ];
            }
        };
        $auto = $autoProcessor->processFile('dummy.csv', 'local', null, ['company_id' => $company->id]);

        $this->assertFalse($direct['success']);
        $this->assertSame('unauthenticated', $direct['error_code']);

        $this->assertFalse($confirmed['success']);
        $this->assertSame('unauthenticated', $confirmed['results'][0]['result']['error_code'] ?? null);

        $this->assertFalse($auto['success']);
        $this->assertSame('unauthenticated', $auto['results'][0]['result']['error_code'] ?? null);

        // Zero side effects in DB
        $this->assertSame(0, Faq::count());
    }

    public function test_same_authorization_decision_across_direct_confirmed_and_auto_for_forbidden_and_allowed_actors(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Co', 'legal_name' => 'Alpha Co LLC', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Beta Co', 'legal_name' => 'Beta Co LLC', 'status' => 'active']);

        // Restricted employee in Company A without create_faq and without access to Company B
        $restrictedUser = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $restrictedUser->id,
            'company_id' => $companyA->id,
            'basic_salary' => 4000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $restrictedUser->givePermissionTo('create_branch');

        $registry = new GeminiToolRegistry;
        $processor = new GeminiProcessorService($registry);
        $autoProcessor = new class($registry) extends GeminiProcessorService
        {
            public array $stubRecords = [];

            public function analyzeFile(string $filePath, string $disk = 'public', ?array $allowedTools = null, ?User $actor = null): array
            {
                return [
                    'success' => true,
                    'records' => $this->stubRecords,
                ];
            }
        };

        // Case A: Forbidden global permission (create_faq) -> identical denial across all 3 paths
        $faqArgs = ['question' => 'Blocked FAQ', 'answer' => 'No permission'];
        $autoProcessor->stubRecords = [['tool' => 'create_faq_record', 'title' => 'Blocked FAQ', 'arguments' => $faqArgs]];

        $directDeny = $registry->executeTool('create_faq_record', $faqArgs, $restrictedUser);
        $confirmedDeny = $processor->executeExtractedRecords($autoProcessor->stubRecords, [], $restrictedUser);
        $autoDeny = $autoProcessor->processFile('dummy.csv', 'local', null, [], $restrictedUser);

        $this->assertFalse($directDeny['success']);
        $this->assertSame('forbidden_global_permission', $directDeny['error_code']);
        $this->assertSame($directDeny['error_code'], $confirmedDeny['results'][0]['result']['error_code'] ?? null);
        $this->assertSame($directDeny['error_code'], $autoDeny['results'][0]['result']['error_code'] ?? null);
        $this->assertSame(0, Faq::count());

        // Case B: Out-of-scope company_id for company-scoped tool -> identical denial across all 3 paths
        $branchArgs = ['name' => 'Cross Company Branch', 'company_id' => $companyB->id];
        $autoProcessor->stubRecords = [['tool' => 'create_branch_record', 'title' => 'Branch B', 'arguments' => $branchArgs]];

        $directScopeDeny = $registry->executeTool('create_branch_record', $branchArgs, $restrictedUser);
        $confirmedScopeDeny = $processor->executeExtractedRecords($autoProcessor->stubRecords, [], $restrictedUser);
        $autoScopeDeny = $autoProcessor->processFile('dummy.csv', 'local', null, [], $restrictedUser);

        $this->assertFalse($directScopeDeny['success']);
        $this->assertSame('company_out_of_scope', $directScopeDeny['error_code']);
        $this->assertSame($directScopeDeny['error_code'], $confirmedScopeDeny['results'][0]['result']['error_code'] ?? null);
        $this->assertSame($directScopeDeny['error_code'], $autoScopeDeny['results'][0]['result']['error_code'] ?? null);

        // Case C: Authorized actor with explicit create_faq permission -> allowed across all 3 paths
        $authorizedUser = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        $authorizedUser->givePermissionTo('create_faq');

        $directAllow = $registry->executeTool('create_faq_record', ['question' => 'Allowed Direct', 'answer' => 'Yes 1'], $authorizedUser);
        $confirmedAllow = $processor->executeExtractedRecords([
            ['tool' => 'create_faq_record', 'title' => 'FAQ Confirmed', 'arguments' => ['question' => 'Allowed Confirmed', 'answer' => 'Yes 2']],
        ], [], $authorizedUser);
        $autoProcessor->stubRecords = [
            ['tool' => 'create_faq_record', 'title' => 'FAQ Auto', 'arguments' => ['question' => 'Allowed Auto', 'answer' => 'Yes 3']],
        ];
        $autoAllow = $autoProcessor->processFile('dummy.csv', 'local', null, [], $authorizedUser);

        $this->assertTrue($directAllow['success']);
        $this->assertTrue($confirmedAllow['success']);
        $this->assertTrue($autoAllow['success']);
        $this->assertSame(3, Faq::count());
    }

    public function test_gemini_declarations_are_filtered_to_actor_permitted_tools(): void
    {
        $company = Company::create(['trade_name' => 'Scoped Co', 'legal_name' => 'Scoped Co LLC', 'status' => 'active']);
        $user = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'basic_salary' => 3500,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $user->givePermissionTo('create_faq');

        $registry = new GeminiToolRegistry;
        $declarations = $registry->getDeclarationsForGemini(null, $user);
        $declaredNames = array_column($declarations[0]['function_declarations'] ?? [], 'name');

        $this->assertContains('create_faq_record', $declaredNames);
        $this->assertContains('create_ticket_record', $declaredNames);
        $this->assertNotContains('create_company_record', $declaredNames);
        $this->assertNotContains('create_user_record', $declaredNames);
        $this->assertNotContains('disburse_payroll_salary', $declaredNames);

        // Inactive user receives zero declarations
        $inactiveUser = User::factory()->create(['user_type' => 'super_admin', 'status' => 'inactive']);
        $authService = new SmartImportAuthorizationService;
        $this->assertSame([], $authService->allowedToolNamesForUser($inactiveUser));
    }
}
