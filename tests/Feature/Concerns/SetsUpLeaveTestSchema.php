<?php

namespace Tests\Feature\Concerns;

use App\Enums\AnnualLeaveType;
use App\Services\Leaves\LeaveBalanceService;
use App\Services\Leaves\LeaveTypeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

trait SetsUpLeaveTestSchema
{
    protected function setUpLeaveTestSchema(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        foreach (['0001_01_01_000000_create_users_table.php', '2026_09_17_123833_create_permission_tables.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        Schema::table('employees', function (Blueprint $table) {
            $table->integer('annual_leave_days')->default(30);
            $table->softDeletes();
        });

        foreach (['companies', 'branches', 'departments', 'job_titles'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('trade_name')->nullable();
                $table->unsignedBigInteger('company_id')->nullable();
            });
        }

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('type')->default('string');
            $table->timestamps();
        });

        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name')->unique();
            $table->integer('annual_balance')->default(0);
            $table->boolean('is_paid')->default(true);
            $table->boolean('requires_approval')->default(true);
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('leaves', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('leave_type_id')->default(1);
            $table->date('start_date');
            $table->date('end_date');
            $table->date('actual_return_date')->nullable();
            $table->integer('days');
            $table->string('status')->default('pending');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('reason')->nullable();
            $table->string('attachment_file')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        DB::table('leave_types')->insert([
            'id' => 1,
            'name' => AnnualLeaveType::DEDICATED_NAME,
            'annual_balance' => 21,
            'is_paid' => true,
            'requires_approval' => true,
            'status' => 'active',
        ]);

        AnnualLeaveType::clearCache();
        LeaveTypeService::clearCache();
        LeaveBalanceService::clearBalanceCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
