<?php

namespace Tests\Feature;

use App\Filament\Pages\SystemDocumentationPage;
use App\Models\User;
use App\Services\Documentation\DocumentationSearchService;
use App\Services\Documentation\PermissionsDocumentationData;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class SystemDocumentationSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_index_service_indexes_sections_subguides_and_fallback_groups(): void
    {
        Cache::flush();

        $service = app(DocumentationSearchService::class);
        $index = $service->getIndex('ar');

        $this->assertArrayHasKey('version', $index);
        $this->assertArrayHasKey('items', $index);
        $this->assertNotEmpty($index['items']);

        $escalationsEntry = collect($index['items'])->first(
            fn (array $item): bool => $item['g'] === 'reports'
                && $item['s'] === 'performance'
                && $item['a'] === 'sec-escalations'
        );

        $this->assertNotNull($escalationsEntry, 'Performance escalations section must be indexed.');
        $this->assertStringContainsString('تصعيدات', $escalationsEntry['t'].' '.$escalationsEntry['b']);

        $fundsEntry = collect($index['items'])->first(
            fn (array $item): bool => $item['g'] === 'funds'
        );
        $this->assertNotNull($fundsEntry, 'Fallback documentation groups should also be searchable.');

        // Subsequent call should serve from cache with identical version & count
        $cached = $service->getIndex('ar');
        $this->assertSame($index['version'], $cached['version']);
        $this->assertCount(count($index['items']), $cached['items']);
    }

    public function test_permissions_guide_renders_outside_livewire_and_indexes_early_and_late_sections_in_both_locales(): void
    {
        $groups = SystemDocumentationPage::getDocumentationGroups();
        $this->assertArrayHasKey('permissions', $groups);
        $this->assertTrue($groups['permissions']['has_detailed_guide']);
        $this->assertSame(
            'filament.pages.documentation.permissions.permissions-guide',
            $groups['permissions']['view'],
        );

        // Standalone Blade rendering (matching DocumentationSearchService::renderGuideHtml outside Livewire)
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);

            $html = view($groups['permissions']['view'], [
                'groups' => $groups,
                'activeGroup' => 'permissions',
                'activeSub' => null,
                'current' => $groups['permissions'],
            ])->render();

            $this->assertNotEmpty($html);

            // Assert all section[id] anchors are unique
            $dom = new DOMDocument('1.0', 'UTF-8');
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="utf-8" ?><body>'.$html.'</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            $xpath = new DOMXPath($dom);

            $ids = [];
            foreach ($xpath->query('//section[@id]') ?: [] as $node) {
                $id = trim($node->getAttribute('id'));
                $this->assertNotSame('', $id);
                $ids[] = $id;
            }
            $this->assertSame(count($ids), count(array_unique($ids)), "Duplicate section IDs found in locale {$locale}.");

            if ($locale === 'ar') {
                $this->assertStringContainsString('إنشاء منشأة', $html);
                $this->assertStringContainsString('حذف حركات الخزينة', $html);
                $this->assertStringContainsString('طلبات الاعتماد المالية', $html);
                $this->assertStringContainsString('إشراف فريق المهام', $html);
                $this->assertStringContainsString('تمديد موعد المهمة', $html);
            } else {
                $this->assertStringContainsString('create_company', $html);
                $this->assertStringContainsString('treasury', strtolower($html));
                $this->assertStringContainsString('Financial Approval Requests', $html);
                $this->assertStringContainsString('Task Team Supervision', $html);
                $this->assertStringContainsString('Extending Task Due Dates', $html);
            }

            // Vertical top-to-bottom SVG chart and declarative Alpine window listeners (no leaked addEventListener)
            $this->assertStringContainsString('permDecisionArrowDown', $html);
            $this->assertStringContainsString('x-on:doc-permissions-reset-filters.window', $html);
            $this->assertStringContainsString('x-on:doc-permissions-set-module.window', $html);
            $this->assertStringNotContainsString('window.addEventListener', $html);
        }

        app()->setLocale('ar');
        Cache::flush();

        $service = app(DocumentationSearchService::class);
        $versionAr = $service->resolveVersion('ar');
        $expectedFingerprint = substr((string) hash_file('sha256', app_path('Services/Documentation/PermissionsDocumentationData.php')), 0, 12);
        $this->assertStringEndsWith('-'.$expectedFingerprint, $versionAr);

        $allResourceIds = array_column(PermissionsDocumentationData::matrixItems(), 'id');
        $this->assertCount(44, $allResourceIds);

        foreach (['ar', 'en'] as $locale) {
            $index = $service->getIndex($locale);
            $permItems = collect($index['items'])->where('g', 'permissions');
            $indexedAnchors = $permItems->pluck('a')->filter()->values()->all();

            // Every single matrix resource must be independently indexed without truncation or duplicates
            $this->assertSame(count($indexedAnchors), count(array_unique($indexedAnchors)), "Duplicate indexed anchors in {$locale}.");
            foreach ($allResourceIds as $resourceId) {
                $this->assertContains($resourceId, $indexedAnchors, "Resource {$resourceId} must be independently indexed in {$locale}.");
            }

            // Late HR resources that previously fell past the 900-char limit must be searchable by name
            $lateChecks = $locale === 'ar'
                ? [
                    'res-temporary-employees' => 'الموظفون المؤقتون',
                    'res-attendance' => 'الحضور والانصراف',
                    'res-attendance-devices' => 'أجهزة البصمة',
                    'res-leaves' => 'الإجازات',
                    'res-employee-rewards' => 'مكافآت الموظفين',
                    'sec-permissions-op-task-reviews' => 'تمديد موعد المهمة',
                ]
                : [
                    'res-temporary-employees' => 'Temporary Employees',
                    'res-attendance' => 'Attendance',
                    'res-attendance-devices' => 'Biometric Devices',
                    'res-leaves' => 'Leaves',
                    'res-employee-rewards' => 'Employee Rewards',
                    'sec-permissions-op-task-reviews' => 'Extending Task Due Dates',
                ];

            foreach ($lateChecks as $anchor => $expectedNeedle) {
                $entry = $permItems->first(fn (array $item): bool => $item['a'] === $anchor);
                $this->assertNotNull($entry, "Expected section {$anchor} in {$locale} index.");
                $this->assertStringContainsString($expectedNeedle, $entry['t'].' '.$entry['b']);
            }
        }
    }

    public function test_permissions_guide_translations_have_identical_keys_and_module_links_render(): void
    {
        $ar = require lang_path('ar/documentation.php');
        $en = require lang_path('en/documentation.php');

        $arKeys = array_keys(Arr::dot($ar['permissions_guide'] ?? []));
        $enKeys = array_keys(Arr::dot($en['permissions_guide'] ?? []));

        sort($arKeys);
        sort($enKeys);

        $this->assertNotEmpty($arKeys);
        $this->assertSame($arKeys, $enKeys, 'Arabic and English permissions_guide translation keys must match exactly.');

        // Verify module section links render cleanly outside Livewire
        $groups = SystemDocumentationPage::getDocumentationGroups();
        $hrHtml = view($groups['hr']['view'], [
            'groups' => $groups,
            'activeGroup' => 'hr',
            'activeSub' => null,
            'current' => $groups['hr'],
        ])->render();

        $this->assertStringContainsString('permissionsModule=hr', $hrHtml);
        $this->assertStringContainsString("openPermissionsGuide('hr'", $hrHtml);

        // Context-aware sub-section mapping in Finance, Contracts, and Approvals
        $this->assertSame('finance', PermissionsDocumentationData::resolveModuleForGuide('finance', 'payroll'));
        $this->assertSame('finance', PermissionsDocumentationData::resolveModuleForGuide('finance', 'treasury'));
        $this->assertSame('debts_installments', PermissionsDocumentationData::resolveModuleForGuide('finance', 'installments'));
        $this->assertSame('hr', PermissionsDocumentationData::resolveModuleForGuide('finance', 'rewards'));
        $this->assertSame('system_general', PermissionsDocumentationData::resolveModuleForGuide('finance', 'asset-funds'));
        $this->assertSame('invoices_services', PermissionsDocumentationData::resolveModuleForGuide('finance', 'service-transactions'));
        $this->assertSame('invoices_services', PermissionsDocumentationData::resolveModuleForGuide('contracts', 'invoices'));
        $this->assertSame('catalogs', PermissionsDocumentationData::resolveModuleForGuide('contracts', 'customers'));
        $this->assertSame('catalogs', PermissionsDocumentationData::resolveModuleForGuide('contracts', 'services'));
        $this->assertSame('contracts_letters', PermissionsDocumentationData::resolveModuleForGuide('contracts', 'sales-contracts'));
        $this->assertNull(PermissionsDocumentationData::resolveModuleForGuide('approvals', null));

        foreach ([
            'installments' => 'debts_installments',
            'rewards' => 'hr',
            'asset-funds' => 'system_general',
        ] as $subKey => $expectedModule) {
            $financeSubHtml = view($groups['finance']['view'], [
                'groups' => $groups,
                'activeGroup' => 'finance',
                'activeSub' => $subKey,
                'current' => $groups['finance'],
            ])->render();

            $this->assertStringContainsString('permissionsModule='.$expectedModule, $financeSubHtml);
            $this->assertStringContainsString("openPermissionsGuide('{$expectedModule}'", $financeSubHtml);
        }
    }

    public function test_permissions_module_whitelisting_and_search_result_filter_reset(): void
    {
        $this->assertSame('hr', PermissionsDocumentationData::normalizeModule('hr'));
        $this->assertNull(PermissionsDocumentationData::normalizeModule('invalid_module'));
        $this->assertNull(PermissionsDocumentationData::normalizeModule('../permissions'));

        $admin = User::factory()->create(['user_type' => 'super_admin']);
        $this->actingAs($admin);

        Livewire::test(SystemDocumentationPage::class)
            ->call('openPermissionsGuide', 'finance', 'sec-permissions-matrix')
            ->assertSet('activeGroup', 'permissions')
            ->assertSet('activeSub', null)
            ->assertSet('permissionsModule', 'finance')
            ->assertDispatched('doc-permissions-set-module', module: 'finance')
            ->assertDispatched('doc-scroll-to-anchor', anchor: 'sec-permissions-matrix')
            ->call('openSearchResult', 'permissions', null, 'sec-permissions-op-task-reviews')
            ->assertSet('activeGroup', 'permissions')
            ->assertSet('permissionsModule', null)
            ->assertDispatched('doc-permissions-reset-filters')
            ->assertDispatched('doc-scroll-to-anchor', anchor: 'sec-permissions-op-task-reviews');
    }

    public function test_search_index_endpoint_enforces_super_admin_access_and_returns_cached_json(): void
    {
        $url = route('system-documentation.search-index');

        // Guest is redirected to login
        $this->get($url)->assertRedirect();

        // Non-super-admin is forbidden
        $employee = User::factory()->create(['user_type' => 'saudi_employee']);
        $this->actingAs($employee)
            ->getJson($url)
            ->assertForbidden();

        // Super admin receives JSON index with private cache header
        $admin = User::factory()->create(['user_type' => 'super_admin']);
        $response = $this->actingAs($admin)
            ->getJson($url)
            ->assertOk()
            ->assertJsonStructure([
                'version',
                'items' => [
                    ['g', 's', 'a', 'gt', 'st', 't', 'b'],
                ],
            ]);

        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', (string) $response->headers->get('Cache-Control'));
    }

    public function test_open_search_result_switches_group_sub_and_dispatches_scroll_event(): void
    {
        $admin = User::factory()->create(['user_type' => 'super_admin']);
        $this->actingAs($admin);

        Livewire::test(SystemDocumentationPage::class)
            ->assertSet('activeGroup', 'letters')
            ->assertSet('activeSub', null)
            ->call('openSearchResult', 'reports', 'performance', 'sec-escalations')
            ->assertSet('activeGroup', 'reports')
            ->assertSet('activeSub', 'performance')
            ->assertDispatched('doc-scroll-to-anchor', anchor: 'sec-escalations');
    }
}
