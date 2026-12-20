<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installments', function (Blueprint $table): void {
            if (! Schema::hasColumn('installments', 'financial_approval_request_id')) {
                $table->foreignId('financial_approval_request_id')
                    ->nullable()
                    ->after('executed_by')
                    ->constrained('financial_approval_requests', indexName: 'inst_far_fk')
                    ->restrictOnDelete();
                $table->unique('financial_approval_request_id', 'inst_far_unique');
            }

            if (! Schema::hasColumn('installments', 'treasury_transaction_id')) {
                $table->foreignId('treasury_transaction_id')
                    ->nullable()
                    ->after('financial_approval_request_id')
                    ->constrained('treasury_transactions', indexName: 'inst_treasury_fk')
                    ->restrictOnDelete();
                $table->unique('treasury_transaction_id', 'inst_treasury_unique');
            }
        });

        Schema::table('installment_schedules', function (Blueprint $table): void {
            $table->foreignId('employee_id')->nullable()->change();
        });

        Schema::table('installment_payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('installment_payments', 'financial_approval_request_id')) {
                $table->foreignId('financial_approval_request_id')
                    ->nullable()
                    ->after('executed_by')
                    ->constrained('financial_approval_requests', indexName: 'inst_pay_far_fk')
                    ->restrictOnDelete();
                $table->unique('financial_approval_request_id', 'inst_pay_far_unique');
            }

            if (! Schema::hasColumn('installment_payments', 'financial_receipt_id')) {
                $table->foreignId('financial_receipt_id')
                    ->nullable()
                    ->after('financial_approval_request_id')
                    ->constrained('financial_receipts', indexName: 'inst_pay_receipt_fk')
                    ->restrictOnDelete();
                $table->unique('financial_receipt_id', 'inst_pay_receipt_unique');
            }
        });

        Schema::table('financial_approval_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('financial_approval_requests', 'installment_id')) {
                $table->foreignId('installment_id')
                    ->nullable()
                    ->after('parent_request_id')
                    ->constrained('installments', indexName: 'far_installment_fk')
                    ->restrictOnDelete();
            }

            if (! Schema::hasColumn('financial_approval_requests', 'installment_schedule_id')) {
                $table->foreignId('installment_schedule_id')
                    ->nullable()
                    ->after('installment_id')
                    ->constrained('installment_schedules', indexName: 'far_inst_schedule_fk')
                    ->restrictOnDelete();
            }

            $table->index(['source_type', 'installment_id', 'status'], 'far_src_inst_status_idx');
            $table->index(['source_type', 'installment_schedule_id', 'status'], 'far_src_sched_status_idx');
        });

        Schema::table('financial_receipts', function (Blueprint $table): void {
            if (! Schema::hasColumn('financial_receipts', 'normalized_reference_number')) {
                $table->string('normalized_reference_number', 120)
                    ->nullable()
                    ->after('reference_number');
                $table->index(['company_id', 'normalized_reference_number'], 'fin_rec_co_norm_ref_idx');
            }
        });

        DB::table('financial_receipts')
            ->whereNotNull('reference_number')
            ->whereNull('normalized_reference_number')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $collapsed = preg_replace('/\s+/u', ' ', trim((string) $row->reference_number));
                    $normalized = ($collapsed !== null && $collapsed !== '') ? mb_strtoupper($collapsed, 'UTF-8') : null;
                    DB::table('financial_receipts')
                        ->where('id', $row->id)
                        ->update(['normalized_reference_number' => $normalized]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('installments', 'financial_approval_request_id')
            && DB::table('installments')->whereNotNull('financial_approval_request_id')->exists()) {
            throw new RuntimeException('Cannot roll back installment approval migration while installments remain linked to approval requests.');
        }

        if (Schema::hasColumn('installments', 'treasury_transaction_id')
            && DB::table('installments')->whereNotNull('treasury_transaction_id')->exists()) {
            throw new RuntimeException('Cannot roll back installment approval migration while installments remain linked to treasury transactions.');
        }

        if (Schema::hasColumn('installment_payments', 'financial_approval_request_id')
            && DB::table('installment_payments')->whereNotNull('financial_approval_request_id')->exists()) {
            throw new RuntimeException('Cannot roll back installment approval migration while installment payments remain linked to approval requests.');
        }

        if (Schema::hasColumn('installment_payments', 'financial_receipt_id')
            && DB::table('installment_payments')->whereNotNull('financial_receipt_id')->exists()) {
            throw new RuntimeException('Cannot roll back installment approval migration while installment payments remain linked to financial receipts.');
        }

        if (Schema::hasColumn('financial_approval_requests', 'installment_id')
            && DB::table('financial_approval_requests')->whereNotNull('installment_id')->exists()) {
            throw new RuntimeException('Cannot roll back installment approval migration while approval requests remain linked to installments.');
        }

        if (DB::table('installment_schedules')->whereNull('employee_id')->exists()) {
            throw new RuntimeException('Cannot revert installment_schedules.employee_id to NOT NULL while external schedules without an employee exist.');
        }

        Schema::table('financial_receipts', function (Blueprint $table): void {
            if (Schema::hasColumn('financial_receipts', 'normalized_reference_number')) {
                $table->dropIndex('fin_rec_co_norm_ref_idx');
                $table->dropColumn('normalized_reference_number');
            }
        });

        Schema::table('financial_approval_requests', function (Blueprint $table): void {
            if (Schema::hasColumn('financial_approval_requests', 'installment_schedule_id')) {
                $table->dropIndex('far_src_sched_status_idx');
                $table->dropForeign('far_inst_schedule_fk');
                $table->dropColumn('installment_schedule_id');
            }

            if (Schema::hasColumn('financial_approval_requests', 'installment_id')) {
                $table->dropIndex('far_src_inst_status_idx');
                $table->dropForeign('far_installment_fk');
                $table->dropColumn('installment_id');
            }
        });

        Schema::table('installment_payments', function (Blueprint $table): void {
            if (Schema::hasColumn('installment_payments', 'financial_receipt_id')) {
                $table->dropUnique('inst_pay_receipt_unique');
                $table->dropForeign('inst_pay_receipt_fk');
                $table->dropColumn('financial_receipt_id');
            }

            if (Schema::hasColumn('installment_payments', 'financial_approval_request_id')) {
                $table->dropUnique('inst_pay_far_unique');
                $table->dropForeign('inst_pay_far_fk');
                $table->dropColumn('financial_approval_request_id');
            }
        });

        Schema::table('installment_schedules', function (Blueprint $table): void {
            $table->foreignId('employee_id')->nullable(false)->change();
        });

        Schema::table('installments', function (Blueprint $table): void {
            if (Schema::hasColumn('installments', 'treasury_transaction_id')) {
                $table->dropUnique('inst_treasury_unique');
                $table->dropForeign('inst_treasury_fk');
                $table->dropColumn('treasury_transaction_id');
            }

            if (Schema::hasColumn('installments', 'financial_approval_request_id')) {
                $table->dropUnique('inst_far_unique');
                $table->dropForeign('inst_far_fk');
                $table->dropColumn('financial_approval_request_id');
            }
        });
    }
};
