<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Filament\Pages\CompanyDepartmentPerformance;
use App\Models\User;
use App\Services\Performance\PerformanceDashboardCacheService;
use App\Services\Performance\PerformanceDashboardDiagnostics;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class PerformanceDashboardDiagnosticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['performance.cache_enabled' => true]);
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'performance.cache_store' => 'array',
            'performance.diagnostics_enabled' => true,
        ]);
        DB::purge();

        Route::get('/company-department-performance', function () {
            (new CompanyDepartmentPerformance)->boot();
            DB::select('select ? as marker', ['private-diagnostic-binding']);
            PerformanceDashboardDiagnostics::measure('context', fn () => DB::select('select 2'));
            $result = app(PerformanceDashboardCacheService::class)->remember('diagnostic-test', [], [], fn () => ['value' => 42]);

            return response()->json($result['value']);
        });
        Route::get('/unrelated-dashboard', fn () => response()->json(['unrelated' => true]));
        Route::post('/diagnostic-livewire-test', function (Request $request) {
            if ($request->input('mark_dashboard', false)) {
                (new CompanyDepartmentPerformance)->boot();
            }

            return response()->json(['unchanged' => true]);
        });
    }

    public function test_super_admin_receives_numeric_timings_and_hit_miss_counts_without_sql_or_bindings(): void
    {
        $this->viewer(UserType::SUPER_ADMIN);
        $cold = $this->get('/company-department-performance')->assertOk()->assertExactJson(['value' => 42]);
        $header = $cold->headers->get('Server-Timing');
        $this->assertStringNotContainsString('private-diagnostic-binding', $header);
        $this->assertStringContainsString('pd-queries;desc="2"', $header);
        $this->assertStringContainsString('pd-misses;desc="1"', $header);
        $this->assertStringContainsString('pd-hits;desc="0"', $header);
        $this->assertMatchesRegularExpression('/pd-context;dur=[0-9.]+/', $header);
        $this->assertMatchesRegularExpression('/pd-sql;dur=[0-9.]+/', $header);
        $this->assertStringNotContainsString('select ', $header);
        $this->assertStringNotContainsString('42', preg_replace('/dur=[0-9.]+/', 'dur=0', $header));
        $this->assertStringContainsString('private', $cold->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $cold->headers->get('Cache-Control'));

        $warm = $this->get('/company-department-performance')->assertOk()->assertExactJson(['value' => 42]);
        $this->assertStringContainsString('pd-hits;desc="1"', $warm->headers->get('Server-Timing'));
        $this->assertStringContainsString('pd-misses;desc="0"', $warm->headers->get('Server-Timing'));
        $this->assertStringContainsString('pd-build;dur=0.000', $warm->headers->get('Server-Timing'));
        $this->assertNull(PerformanceDashboardDiagnostics::current());
    }

    public function test_disabled_diagnostics_and_other_pages_do_not_emit_or_retain_metrics(): void
    {
        $this->viewer(UserType::SUPER_ADMIN);
        config(['performance.diagnostics_enabled' => false]);
        $this->get('/company-department-performance')->assertOk()->assertHeaderMissing('Server-Timing')->assertExactJson(['value' => 42]);
        $this->assertNull(PerformanceDashboardDiagnostics::current());
        config(['performance.diagnostics_enabled' => true]);
        $this->get('/unrelated-dashboard')->assertOk()->assertHeaderMissing('Server-Timing');
    }

    public function test_owner_regular_user_anonymous_and_inactive_admin_do_not_receive_timings(): void
    {
        foreach ([UserType::OWNER, UserType::SAUDI_EMPLOYEE] as $type) {
            $this->viewer($type);
            $this->get('/company-department-performance')->assertOk()->assertHeaderMissing('Server-Timing');
        }
        $this->viewer(UserType::SUPER_ADMIN, 'inactive');
        $this->get('/company-department-performance')->assertOk()->assertHeaderMissing('Server-Timing');
        auth()->forgetGuards();
        $this->get('/company-department-performance')->assertOk()->assertHeaderMissing('Server-Timing');
    }

    public function test_livewire_hint_needs_actual_dashboard_mark_and_rejects_other_components(): void
    {
        $this->viewer(UserType::SUPER_ADMIN);
        $snapshot = json_encode(['memo' => ['name' => CompanyDepartmentPerformance::class]]);
        $payload = ['components' => [['snapshot' => $snapshot]], 'mark_dashboard' => false];
        $this->withHeader('X-Livewire', 'true')->postJson('/diagnostic-livewire-test', $payload)
            ->assertOk()->assertHeaderMissing('Server-Timing');

        $payload['mark_dashboard'] = true;
        $this->postJson('/diagnostic-livewire-test', $payload)->assertOk()->assertHeader('Server-Timing');
        $payload['components'][] = ['snapshot' => json_encode(['memo' => ['name' => 'another-component']])];
        $this->postJson('/diagnostic-livewire-test', $payload)->assertOk()->assertHeaderMissing('Server-Timing');
    }

    public function test_failed_requests_do_not_emit_and_calculation_exceptions_are_not_retried(): void
    {
        $this->viewer(UserType::SUPER_ADMIN);
        Route::get('/failure/company-department-performance', function () {
            (new CompanyDepartmentPerformance)->boot();
            abort(403);
        });
        $this->get('/failure/company-department-performance')->assertForbidden()->assertHeaderMissing('Server-Timing');
        $this->assertNull(PerformanceDashboardDiagnostics::current());

        $calls = 0;
        Route::get('/exception/company-department-performance', function () use (&$calls) {
            (new CompanyDepartmentPerformance)->boot();
            app(PerformanceDashboardCacheService::class)->remember('error', [], [], function () use (&$calls) {
                $calls++;
                throw new RuntimeException('Expected business error');
            });
        });
        $this->withoutExceptionHandling();
        try {
            $this->get('/exception/company-department-performance');
            $this->fail('Expected calculation exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Expected business error', $exception->getMessage());
        }
        $this->assertSame(1, $calls);
        $this->assertNull(PerformanceDashboardDiagnostics::current());
    }

    public function test_disabled_cache_and_store_failure_are_distinguishable(): void
    {
        $this->viewer(UserType::SUPER_ADMIN);
        config(['performance.cache_enabled' => false]);
        $disabled = $this->get('/company-department-performance')->assertOk();
        $this->assertStringContainsString('pd-disabled;desc="1"', $disabled->headers->get('Server-Timing'));
        config(['performance.cache_enabled' => true, 'performance.cache_store' => 'unavailable-diagnostic-store']);
        $failure = $this->get('/company-department-performance')->assertOk()->assertExactJson(['value' => 42]);
        $this->assertStringContainsString('pd-cache-errors;desc="1"', $failure->headers->get('Server-Timing'));
        $this->assertStringContainsString('pd-misses;desc="1"', $failure->headers->get('Server-Timing'));
    }

    private function viewer(UserType $type, string $status = 'active'): void
    {
        $user = new User(['user_type' => $type, 'status' => $status]);
        $user->setRelation('roles', new Collection);
        $this->actingAs($user);
    }
}
