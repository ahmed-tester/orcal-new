<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->checkSchema('payroll_payments', false, 'cascade');
        $this->checkSchema('financial_approval_request_items', false, 'restrict');
        $this->assertNoOrphanPayrollRecordIds('payroll_payments');
        $this->assertNoOrphanPayrollRecordIds('financial_approval_request_items');

        $this->alterPayrollRecordFk('payroll_payments', nullable: true, onDelete: 'restrict');
        $this->alterPayrollRecordFk('financial_approval_request_items', nullable: true, onDelete: 'restrict');
        $this->checkSchema('payroll_payments', true, 'restrict');
        $this->checkSchema('financial_approval_request_items', true, 'restrict');
    }

    public function down(): void
    {
        $this->checkSchema('payroll_payments', true, 'restrict');
        $this->checkSchema('financial_approval_request_items', true, 'restrict');
        $nullPayments = Schema::hasTable('payroll_payments')
            ? DB::table('payroll_payments')->whereNull('payroll_record_id')->count()
            : 0;

        $nullApprovalItems = Schema::hasTable('financial_approval_request_items')
            ? DB::table('financial_approval_request_items')->whereNull('payroll_record_id')->count()
            : 0;

        if ($nullPayments > 0 || $nullApprovalItems > 0) {
            throw new RuntimeException(sprintf(
                'Cannot roll back migration while archived NULL payroll_record_id rows exist (payroll_payments=%d, financial_approval_request_items=%d).',
                $nullPayments,
                $nullApprovalItems,
            ));
        }

        $this->alterPayrollRecordFk('payroll_payments', nullable: false, onDelete: 'cascade');
        $this->alterPayrollRecordFk('financial_approval_request_items', nullable: false, onDelete: 'restrict');
        $this->checkSchema('payroll_payments', false, 'cascade');
        $this->checkSchema('financial_approval_request_items', false, 'restrict');
    }

    private function checkSchema(string $table, bool $nullable, string $onDelete): void
    {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'payroll_record_id');
        $parent = collect(Schema::getColumns('payroll_records'))->firstWhere('name', 'id');
        $keys = collect(Schema::getForeignKeys($table))
            ->filter(fn ($fk) => in_array('payroll_record_id', $fk['columns'], true));
        $fk = $keys->first();
        $requiresIndex = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if (! $column || ! $parent || $column['type'] !== $parent['type']
            || $column['nullable'] !== $nullable || $keys->count() !== 1
            || $fk['columns'] !== ['payroll_record_id'] || $fk['foreign_table'] !== 'payroll_records'
            || $fk['foreign_columns'] !== ['id'] || strtolower($fk['on_delete']) !== $onDelete
            || ($requiresIndex && ! collect(Schema::getIndexes($table))
                ->contains(fn ($index) => ($index['columns'][0] ?? null) === 'payroll_record_id'))) {
            throw new RuntimeException("Unexpected schema for {$table}.payroll_record_id. Check column, index and foreign key before retrying.");
        }
    }

    private function assertNoOrphanPayrollRecordIds(string $tableName): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasTable('payroll_records')) {
            return;
        }

        $orphans = DB::table($tableName)
            ->whereNotNull('payroll_record_id')
            ->whereNotExists(function ($query) use ($tableName): void {
                $query->select(DB::raw(1))
                    ->from('payroll_records')
                    ->whereColumn('payroll_records.id', "{$tableName}.payroll_record_id");
            })
            ->count();

        if ($orphans > 0) {
            throw new RuntimeException(sprintf(
                'Cannot migrate %s.payroll_record_id: found %d orphan row(s) referencing missing payroll_records.',
                $tableName,
                $orphans,
            ));
        }
    }

    private function alterPayrollRecordFk(string $tableName, bool $nullable, string $onDelete): void
    {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        $existingForeignKeys = array_values(array_filter(
            Schema::getForeignKeys($tableName),
            static fn (array $fk): bool => ($fk['columns'] ?? []) === ['payroll_record_id'],
        ));

        Schema::table($tableName, function (Blueprint $table) use ($existingForeignKeys, $nullable, $onDelete): void {
            if ($existingForeignKeys !== []) {
                foreach ($existingForeignKeys as $fk) {
                    $name = $fk['name'] ?? null;
                    if (is_string($name) && $name !== '') {
                        $table->dropForeign($name);
                    } else {
                        $table->dropForeign(['payroll_record_id']);
                    }
                }
            }

            $table->unsignedBigInteger('payroll_record_id')->nullable($nullable)->change();

            $foreign = $table->foreign('payroll_record_id')->references('id')->on('payroll_records');
            if ($onDelete === 'cascade') {
                $foreign->cascadeOnDelete();
            } else {
                $foreign->restrictOnDelete();
            }
        });
    }
};
