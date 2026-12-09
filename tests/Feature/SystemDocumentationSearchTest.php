<?php

namespace Tests\Feature;

use App\Filament\Pages\SystemDocumentationPage;
use App\Models\User;
use App\Services\Documentation\DocumentationSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
