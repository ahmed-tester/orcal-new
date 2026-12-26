<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supervision_shifts', function (Blueprint $table) {
            if (! Schema::hasColumn('supervision_shifts', 'schedule_type')) {
                $table->string('schedule_type', 20)->nullable()->after('type');
            }

            if (! Schema::hasColumn('supervision_shifts', 'schedule_assignments')) {
                $table->json('schedule_assignments')->nullable()->after('assigned_employees');
            }

            $table->index(
                ['schedule_type', 'status', 'start_date', 'end_date'],
                'ss_schedule_active_dates_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('supervision_shifts', function (Blueprint $table) {
            $table->dropIndex('ss_schedule_active_dates_idx');

            $columns = array_values(array_filter([
                Schema::hasColumn('supervision_shifts', 'schedule_assignments') ? 'schedule_assignments' : null,
                Schema::hasColumn('supervision_shifts', 'schedule_type') ? 'schedule_type' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
