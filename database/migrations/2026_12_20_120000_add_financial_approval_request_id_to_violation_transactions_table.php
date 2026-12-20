<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('violation_transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('violation_transactions', 'financial_approval_request_id')) {
                $table->foreignId('financial_approval_request_id')
                    ->nullable()
                    ->after('executed_by')
                    ->constrained('financial_approval_requests', indexName: 'vt_financial_approval_request_fk')
                    ->restrictOnDelete();

                $table->unique('financial_approval_request_id', 'vt_financial_approval_request_unique');
            }
        });
    }

    public function down(): void
    {
        Schema::table('violation_transactions', function (Blueprint $table) {
            if (Schema::hasColumn('violation_transactions', 'financial_approval_request_id')) {
                $table->dropUnique('vt_financial_approval_request_unique');
                $table->dropForeign('vt_financial_approval_request_fk');
                $table->dropColumn('financial_approval_request_id');
            }
        });
    }
};
