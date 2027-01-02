<?php

namespace Tests;

use App\Enums\AnnualLeaveType;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    private static ?string $lastSqliteDatabase = null;

    public function createApplication()
    {
        $connection = $_ENV['DB_CONNECTION'] ?? $_SERVER['DB_CONNECTION'] ?? getenv('DB_CONNECTION') ?: 'sqlite';
        $database = $_ENV['DB_DATABASE'] ?? $_SERVER['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: ':memory:';

        if ($connection === 'sqlite') {
            $normalizedDb = $this->normalizeSqlitePath((string) $database);

            if (self::$lastSqliteDatabase !== null && self::$lastSqliteDatabase !== $normalizedDb) {
                if ($normalizedDb !== ':memory:' || ! isset(RefreshDatabaseState::$inMemoryConnections['sqlite'])) {
                    RefreshDatabaseState::$migrated = false;
                }
            }

            self::$lastSqliteDatabase = $normalizedDb;
        }

        return parent::createApplication();
    }

    protected function setUpTraits()
    {
        $this->assertIsolatedTestingEnvironment();

        return parent::setUpTraits();
    }

    protected function tearDown(): void
    {
        $currentDb = $_ENV['DB_DATABASE'] ?? $_SERVER['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: ':memory:';
        $currentConn = $_ENV['DB_CONNECTION'] ?? $_SERVER['DB_CONNECTION'] ?? getenv('DB_CONNECTION') ?: 'sqlite';

        parent::tearDown();

        if ($currentConn === 'sqlite' && $currentDb !== ':memory:') {
            $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
            $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = ':memory:';
            putenv('DB_CONNECTION=sqlite');
            putenv('DB_DATABASE=:memory:');
        }

        AnnualLeaveType::clearCache();

        if (PHP_SAPI === 'cli') {
            @set_time_limit(0);
        }
    }

    /**
     * P1.2 isolation guard: abort immediately if a test attempts to run against
     * a non-testing environment, a non-isolated database, or a live mail driver.
     */
    protected function assertIsolatedTestingEnvironment(): void
    {
        if (! $this->app->environment('testing')) {
            throw new RuntimeException(
                'Refusing to run test outside testing environment (current: '.$this->app->environment().').'
            );
        }

        $connection = (string) config('database.default');
        $config = (array) config("database.connections.{$connection}");
        if (! empty($config['url']) || ! empty($config['read']) || ! empty($config['write'])
            || ($config['driver'] ?? null) !== $connection) {
            throw new RuntimeException('Refusing to run tests with an indirect database configuration.');
        }

        if ($connection === 'sqlite') {
            $database = (string) config('database.connections.sqlite.database');

            if ($database !== ':memory:') {
                $testingDir = $this->normalizeSqlitePath(storage_path('framework/testing'));
                $normalizedDb = $this->normalizeSqlitePath($database);

                if (! str_starts_with($normalizedDb, $testingDir.'/')
                    || ! preg_match('/^[a-z0-9_-]+\.sqlite$/i', substr($normalizedDb, strlen($testingDir) + 1))
                    || is_link($database)
                    || (file_exists($database) && realpath(dirname($database)) !== realpath($testingDir))) {
                    throw new RuntimeException(
                        "Refusing to run test against non-isolated SQLite database: {$database}"
                    );
                }
            }
        } elseif (in_array($connection, ['mariadb', 'mysql'], true)) {
            $allowMariaDb = filter_var(env('TESTING_ALLOW_MARIADB', false), FILTER_VALIDATE_BOOLEAN);
            $database = (string) config("database.connections.{$connection}.database");
            $host = (string) config("database.connections.{$connection}.host");

            if (! $allowMariaDb || ! preg_match('/test/i', $database) || ! in_array($host, ['127.0.0.1', 'localhost'], true)) {
                throw new RuntimeException(
                    "Refusing to run test against non-isolated {$connection} database '{$database}' on host '{$host}'. "
                    .'Set TESTING_ALLOW_MARIADB=1 with a dedicated local *test* database.'
                );
            }
        } else {
            throw new RuntimeException(
                "Refusing to run test against unsupported database connection: {$connection}"
            );
        }

        $mailDriver = (string) config('mail.default');
        if (! in_array($mailDriver, ['array', 'log', 'null'], true)) {
            throw new RuntimeException(
                "Refusing to run test with live mail driver: {$mailDriver}"
            );
        }
    }

    private function normalizeSqlitePath(string $path): string
    {
        if ($path === ':memory:') {
            return ':memory:';
        }

        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
