<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('rosca_funds', function (Blueprint $table) {
            if (! Schema::hasColumn('rosca_funds', 'installment_type')) {
                $table->string('installment_type', 20)->nullable()->after('members_count');
                $table->index('installment_type');
            }
        });

        Schema::table('rosca_fund_members', function (Blueprint $table) {
            if (! Schema::hasColumn('rosca_fund_members', 'payout_amount')) {
                $table->decimal('payout_amount', 14, 2)->nullable()->after('payout_date');
            }
        });
    }

    /**
     * Reverse the migrations.
     *
     * Note: On production, do not drop columns containing confirmed payout amounts
     * without exporting/backing up data and explicit approval.
     */
    public function down(): void
    {
        Schema::table('rosca_fund_members', function (Blueprint $table) {
            if (Schema::hasColumn('rosca_fund_members', 'payout_amount')) {
                $table->dropColumn('payout_amount');
            }
        });

        Schema::table('rosca_funds', function (Blueprint $table) {
            if (Schema::hasColumn('rosca_funds', 'installment_type')) {
                $table->dropIndex(['installment_type']);
                $table->dropColumn('installment_type');
            }
        });
    }
};
