<?php

namespace Tests\Feature;

use App\Enums\AnnualLeaveType;
use RuntimeException;
use Tests\TestCase;

class TestEnvironmentIsolationTest extends TestCase
{
    public function test_default_testing_environment_passes_isolation_guard(): void
    {
        $this->assertSame('testing', $this->app->environment());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $this->assertIsolatedTestingEnvironment();
        $this->addToAssertionCount(1);
    }

    public function test_guard_rejects_sqlite_file_outside_storage_framework_testing(): void
    {
        config(['database.connections.sqlite.database' => database_path('database.sqlite')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('non-isolated SQLite database');

        $this->assertIsolatedTestingEnvironment();
    }

    public function test_guard_allows_sqlite_file_inside_storage_framework_testing(): void
    {
        config(['database.connections.sqlite.database' => storage_path('framework/testing/sample_isolated.sqlite')]);

        $this->assertIsolatedTestingEnvironment();
        $this->addToAssertionCount(1);
    }

    public function test_guard_rejects_mariadb_without_explicit_opt_in_and_test_database_name(): void
    {
        config([
            'database.default' => 'mariadb',
            'database.connections.mariadb.host' => '127.0.0.1',
            'database.connections.mariadb.database' => 'orcal_production',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('non-isolated mariadb database');

        $this->assertIsolatedTestingEnvironment();
    }

    public function test_guard_rejects_url_overrides_before_database_refresh(): void
    {
        config(['database.connections.sqlite.url' => 'sqlite:///other.sqlite']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('indirect database configuration');
        $this->assertIsolatedTestingEnvironment();
    }

    public function test_guard_rejects_paths_that_escape_the_testing_directory(): void
    {
        config(['database.connections.sqlite.database' => storage_path('framework/testing/../other.sqlite')]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('non-isolated SQLite');
        $this->assertIsolatedTestingEnvironment();
    }

    public function test_guard_rejects_live_mail_driver(): void
    {
        config(['mail.default' => 'smtp']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('live mail driver');

        $this->assertIsolatedTestingEnvironment();
    }

    public function test_teardown_resets_cli_time_limit_and_clears_annual_leave_type_cache(): void
    {
        @set_time_limit(600);
        $this->assertSame('600', (string) ini_get('max_execution_time'));

        AnnualLeaveType::clearCache();
        $this->addToAssertionCount(1);
    }

    public function test_cli_time_limit_is_unlimited_after_previous_test_changed_it(): void
    {
        $this->assertSame('0', (string) ini_get('max_execution_time'));
    }
}
