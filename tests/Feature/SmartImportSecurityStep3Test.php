<?php

namespace Tests\Feature;

use App\Filament\Pages\SmartFileImport;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Faq;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SmartImportSecurityStep3Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'manage_smart_import',
            'create_faq',
            'create_branch',
            'create_company',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_can_access_is_not_widened_beyond_super_admin_and_manage_smart_import(): void
    {
        $regularUser = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        $regularUser->givePermissionTo('create_faq');

        $this->actingAs($regularUser);
        $this->assertFalse(SmartFileImport::canAccess());

        $importer = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        $importer->givePermissionTo('manage_smart_import');

        $this->actingAs($importer);
        $this->assertTrue(SmartFileImport::canAccess());

        $superAdmin = User::factory()->create(['user_type' => 'super_admin', 'status' => 'active']);
        $this->actingAs($superAdmin);
        $this->assertTrue(SmartFileImport::canAccess());
    }

    public function test_other_user_cannot_restore_or_hijack_cached_run_state(): void
    {
        $userA = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        $userA->givePermissionTo(['manage_smart_import', 'create_faq']);

        $userB = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        $userB->givePermissionTo(['manage_smart_import', 'create_faq']);

        $runId = 'run-owned-by-user-a';
        Cache::put('smart-import-run:'.$runId, [
            'id' => $runId,
            'owner_user_id' => $userA->id,
            'expires_at' => now()->addHour()->timestamp,
            'file_path' => 'smart-imports/a.csv',
            'disk' => 'public',
            'target_tool' => 'all',
            'tools' => null,
            'company_id' => null,
            'status' => 'completed',
            'total_pages' => 1,
            'processed_pages' => 1,
            'records' => [],
            'analysis' => [
                'success' => true,
                'first_tool' => 'create_faq_record',
                'total_count' => 1,
                'records' => [
                    [
                        'tool' => 'create_faq_record',
                        'title' => 'User A FAQ',
                        'arguments' => ['question' => 'Secret Q', 'answer' => 'Secret A'],
                    ],
                ],
            ],
        ], now()->addHour());

        // Even if userB's active-run pointer somehow references userA's runId, mount must reject it.
        Cache::put('smart-import-user-active-run:'.$userB->id, $runId, now()->addHour());

        $this->actingAs($userB);
        Livewire::test(SmartFileImport::class)
            ->assertSet('runId', null)
            ->assertSet('pendingAnalysis', null)
            ->call('confirmAndInsert')
            ->assertSet('processingReport', null);

        // Zero DB writes and User A's cached state was NOT deleted by User B!
        $this->assertSame(0, Faq::count());
        $this->assertIsArray(Cache::get('smart-import-run:'.$runId));
    }

    public function test_expired_cached_run_state_is_rejected_without_execution(): void
    {
        $user = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        $user->givePermissionTo(['manage_smart_import', 'create_faq']);

        $runId = 'run-expired-001';
        Cache::put('smart-import-run:'.$runId, [
            'id' => $runId,
            'owner_user_id' => $user->id,
            'expires_at' => now()->subMinute()->timestamp,
            'file_path' => 'smart-imports/expired.csv',
            'disk' => 'public',
            'target_tool' => 'all',
            'status' => 'completed',
            'analysis' => [
                'success' => true,
                'first_tool' => 'create_faq_record',
                'total_count' => 1,
                'records' => [
                    [
                        'tool' => 'create_faq_record',
                        'title' => 'Expired FAQ',
                        'arguments' => ['question' => 'Expired Q', 'answer' => 'Expired A'],
                    ],
                ],
            ],
        ], now()->addHour());
        Cache::put('smart-import-user-active-run:'.$user->id, $runId, now()->addHour());

        $this->actingAs($user);
        Livewire::test(SmartFileImport::class)
            ->assertSet('runId', null)
            ->assertSet('pendingAnalysis', null)
            ->call('confirmAndInsert')
            ->assertSet('processingReport', null);

        $this->assertSame(0, Faq::count());
        $this->assertNull(Cache::get('smart-import-run:'.$runId));
    }

    public function test_locked_server_run_properties_reject_client_tampering(): void
    {
        $user = User::factory()->create(['user_type' => 'super_admin', 'status' => 'active']);
        $this->actingAs($user);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(SmartFileImport::class)
            ->set('runId', 'tampered-run-id');
    }

    public function test_allowed_targets_and_company_scope_are_enforced_on_page_and_translations_match(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Co', 'legal_name' => 'Alpha Co LLC', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Beta Co', 'legal_name' => 'Beta Co LLC', 'status' => 'active']);

        $user = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $user->id,
            'company_id' => $companyA->id,
            'basic_salary' => 4000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $user->givePermissionTo(['manage_smart_import', 'create_faq']);

        $runId = 'run-owned-valid';
        Cache::put('smart-import-run:'.$runId, [
            'id' => $runId,
            'owner_user_id' => $user->id,
            'expires_at' => now()->addHour()->timestamp,
            'file_path' => 'smart-imports/valid.csv',
            'disk' => 'public',
            'target_tool' => 'all',
            'status' => 'completed',
            'total_pages' => 1,
            'processed_pages' => 1,
            'analysis' => [
                'success' => true,
                'first_tool' => 'create_faq_record',
                'total_count' => 1,
                'tools_summary' => [
                    ['tool' => 'create_faq_record', 'name' => 'FAQ', 'icon' => '❓', 'count' => 1],
                ],
                'records' => [
                    [
                        'tool' => 'create_faq_record',
                        'category' => 'FAQ',
                        'icon' => '❓',
                        'title' => 'Valid FAQ',
                        'arguments' => ['question' => 'Valid Q', 'answer' => 'Valid A'],
                    ],
                ],
            ],
        ], now()->addHour());
        Cache::put('smart-import-user-active-run:'.$user->id, $runId, now()->addHour());

        $this->actingAs($user);
        $component = Livewire::test(SmartFileImport::class)
            ->assertSet('runId', $runId);

        /** @var array<string, string> $targetOptions */
        $targetOptions = $component->instance()->allowedTargetOptions;
        $this->assertArrayHasKey('all', $targetOptions);
        $this->assertArrayHasKey('create_faq_record', $targetOptions);
        $this->assertArrayHasKey('create_ticket_record', $targetOptions);
        $this->assertArrayNotHasKey('create_company_record', $targetOptions);
        $this->assertArrayNotHasKey('create_supervision_shift', $targetOptions);
        $this->assertArrayNotHasKey('disburse_payroll_salary', $targetOptions);

        // Selecting out-of-scope companyB blocks confirmAndInsert without DB writes
        $component
            ->set('selectedCompanyId', $companyB->id)
            ->call('confirmAndInsert')
            ->assertSet('processingReport', null);

        $this->assertSame(0, Faq::count());

        // Another request is already executing this run. This request must leave it intact.
        $lock = Cache::lock('smart-import-batch-lock:'.$runId, 120);
        $this->assertTrue($lock->get());
        try {
            $component->set('selectedCompanyId', $companyA->id)->call('confirmAndInsert');
            $this->assertSame(0, Faq::count());
            $this->assertTrue(Cache::has('smart-import-run:'.$runId));
        } finally {
            $lock->release();
        }

        // Switching to authorized companyA succeeds
        $component
            ->set('selectedCompanyId', $companyA->id)
            ->call('confirmAndInsert');

        $this->assertSame(1, Faq::count());

        $this->assertFalse(Cache::has('smart-import-run:'.$runId));
        $component->call('confirmAndInsert');
        $this->assertSame(1, Faq::count());

        // Verify ar and en security translation keys are 100% symmetric
        $arSecurity = (require lang_path('ar/smart_import.php'))['security'] ?? [];
        $enSecurity = (require lang_path('en/smart_import.php'))['security'] ?? [];
        $this->assertNotEmpty($arSecurity);
        $this->assertSame(array_keys($arSecurity), array_keys($enSecurity));
    }
}
