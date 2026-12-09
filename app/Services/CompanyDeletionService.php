<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CompanyDeletionService
{
    /**
     * In-memory cache of table names containing a company_id column, keyed by connection name.
     *
     * @var array<string, list<string>>
     */
    protected static array $companyScopedTablesCache = [];

    /**
     * Atomically lock the company row, verify it has no linked records, and delete it
     * within a single database transaction. Returns false when linked records exist.
     */
    public static function deleteIfEmpty(Company $company): bool
    {
        return DB::transaction(function () use ($company): bool {
            $locked = Company::query()->whereKey($company->getKey())->lockForUpdate()->first();
            if (! $locked) {
                return false;
            }

            if (static::hasLinkedRecords($locked)) {
                return false;
            }

            return (bool) $locked->delete();
        });
    }

    /**
     * Check whether the company has any linked records in any table (including
     * tables with ON DELETE CASCADE such as invoices, branches, and employees)
     * or any child sub-companies.
     */
    public static function hasLinkedRecords(Company $company): bool
    {
        $companyId = (int) $company->getKey();
        if ($companyId <= 0) {
            return false;
        }

        if (Schema::hasColumn('companies', 'parent_id')
            && Company::query()->where('parent_id', $companyId)->exists()) {
            return true;
        }

        foreach (static::getTablesWithCompanyId() as $table) {
            if (DB::table($table)->where('company_id', $companyId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reset the cached table list (useful in tests when SQLite schemas change between cases).
     */
    public static function clearTableCache(): void
    {
        static::$companyScopedTablesCache = [];
    }

    /**
     * Discover all tables in the current database that have a `company_id` column.
     *
     * @return list<string>
     */
    protected static function getTablesWithCompanyId(): array
    {
        $connection = DB::connection();
        $connectionName = $connection->getName();

        if (isset(static::$companyScopedTablesCache[$connectionName])) {
            return static::$companyScopedTablesCache[$connectionName];
        }

        $driver = $connection->getDriverName();
        $tables = [];

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $rows = DB::select(
                'SELECT DISTINCT TABLE_NAME AS table_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = ? AND TABLE_NAME != ?',
                ['company_id', 'companies']
            );

            foreach ($rows as $row) {
                $name = $row->table_name ?? $row->TABLE_NAME ?? null;
                if (is_string($name) && $name !== '') {
                    $tables[] = $name;
                }
            }
        } else {
            foreach (Schema::getTableListing() as $tableName) {
                $shortName = str_contains($tableName, '.')
                    ? substr($tableName, strrpos($tableName, '.') + 1)
                    : $tableName;

                if ($shortName === 'companies') {
                    continue;
                }

                if (Schema::hasColumn($shortName, 'company_id')) {
                    $tables[] = $shortName;
                }
            }
        }

        return static::$companyScopedTablesCache[$connectionName] = array_values(array_unique($tables));
    }
}
