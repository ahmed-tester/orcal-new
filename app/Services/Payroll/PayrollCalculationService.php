<?php

namespace App\Services\Payroll;

use App\Enums\AttendanceStatus;
use App\Enums\PaymentItemCategory;
use App\Enums\PaymentStatus;
use App\Enums\RewardStatus;
use App\Enums\TreasuryTransactionType;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeeReward;
use App\Models\PaymentCollectionItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Services\Attendance\AttendancePenaltyService;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PayrollCalculationService
{
    /**
     * Calculate all employee dues and deductions for a given month.
     */
    public static function calculateEmployeeFinancials(
        ?int $employeeId,
        ?string $monthStr = null,
        ?int $currentPayrollRecordId = null,
        ?PayrollRecord $existingRecord = null,
        bool $explicitRecalculate = false,
    ): array {
        if (! $employeeId) {
            return [
                'company_id' => null,
                'basic_salary' => 0,
                'rewards_amount' => 0,
                'overtime_amount' => 0,
                'additional_amount' => 0,
                'advance_deduction' => 0,
                'absence_deduction' => 0,
                'deduction_amount' => 0,
                'net_amount' => 0,
                'remaining_amount' => 0,
                'payment_status' => PaymentStatus::UNPAID->value,
            ];
        }

        $employee = Employee::with(['branch', 'company', 'user', 'details'])->find($employeeId);
        if (! $employee) {
            return [];
        }

        $basic = (float) $employee->basic_salary;
        $month = Carbon::parse($monthStr ?: now());
        $branch = $employee->branch;
        $branchConfig = AttendancePenaltyService::getBranchSettings($branch);

        $resolvedPolicy = SaudiPayrollPolicyService::resolveForPayrollMonth(
            $employee,
            $month->toDateString(),
            $existingRecord,
            $explicitRecalculate
        );
        if (! empty($resolvedPolicy['blocked'])) {
            throw ValidationException::withMessages([
                'daily_work_hours' => __('employees.salary_profile.errors.missing_daily_work_hours'),
            ]);
        }

        $useNewPolicy = (bool) ($resolvedPolicy['use_new_policy'] ?? false);

        // 1. Approved rewards
        $rewards = (float) EmployeeReward::where('employee_id', $employee->id)
            ->where('status', RewardStatus::APPROVED)
            ->whereYear('reward_date', $month->year)
            ->whereMonth('reward_date', $month->month)
            ->sum('net_amount');

        // 2. Loan installments and advances (separated from payroll per business rules - not deducted automatically)
        $advanceAmount = 0.0;

        $overtimeMinutes = (float) Attendance::where('employee_id', $employee->id)
            ->whereYear('date', $month->year)->whereMonth('date', $month->month)
            ->sum('overtime_hours');

        $lateAndComp = null;
        $legacyLateAmount = 0.0;
        if ($useNewPolicy) {
            $lateAndComp = SaudiCompensationGrantService::calculateMonthlyLateAndCompensation(
                $employee,
                $month->toDateString(),
                $resolvedPolicy,
                $currentPayrollRecordId
            );
            if (! empty($lateAndComp['blocked_missing_comp_rate'])) {
                throw ValidationException::withMessages([
                    'compensation_hourly_rate' => __('employees.compensation_grants.errors.missing_compensation_rate'),
                ]);
            }
        } elseif ($branchConfig['late_deduction_enabled']) {
            $dayRate = $basic > 0 ? ($basic / 30) : 0.0;
            $lateDeductionDays = AttendancePenaltyService::calculateMonthlyLateDeductionDays($employee, $month);
            $legacyLateAmount = round($lateDeductionDays * $dayRate, 2);
        } else {
            $hourRate = $basic > 0 ? ($basic / 240) : 0.0;
            $lateMinutes = (float) Attendance::where('employee_id', $employee->id)
                ->whereYear('date', $month->year)->whereMonth('date', $month->month)
                ->sum('late_hours');
            $lateHours = $lateMinutes > 0 ? ($lateMinutes / 60) : 0;
            $legacyLateAmount = round($lateHours * $hourRate, 2);
        }

        // Calculate absence deduction (applying branch multiplier if present)
        $rawAbsentDays = Attendance::where('employee_id', $employee->id)
            ->whereYear('date', $month->year)->whereMonth('date', $month->month)
            ->where('status', AttendanceStatus::ABSENT)
            ->count();

        $effectiveAbsentDays = AttendancePenaltyService::calculateAbsenceDeductionDays($rawAbsentDays, $branch);

        // 4. Deduct only legacy collections automatically; managed collections use explicit settlement allocations
        $collections = PayrollRecord::where('employee_id', $employee->id)
            ->where('operation_type', 'collection')
            ->whereYear('payroll_month', $month->year)
            ->whereMonth('payroll_month', $month->month)
            ->get()
            ->reject(fn (PayrollRecord $c) => $c->isManaged());

        $collectedDeduction = (float) $collections->sum(fn ($c) => (float) ($c->paid_amount > 0 ? $c->paid_amount : $c->net_amount));
        $currency = __('dashboard.stats.currency');
        $colLabel = __('finance.payroll_records.fields.operation_types.collection');
        $collectionNotes = $collections->map(function ($c) use ($currency, $colLabel) {
            $note = trim($c->notes ?? '');
            $amt = number_format((float) ($c->paid_amount > 0 ? $c->paid_amount : $c->net_amount), 2);

            return $note ? "{$note} ({$amt} {$currency})" : "{$colLabel} ({$amt} {$currency})";
        })->filter()->implode(' | ');

        $snapshotBase = $useNewPolicy
            ? EmployeeSalaryProfileService::buildCalculationSnapshot($employee, [
                'basic_salary' => (float) $resolvedPolicy['basic_salary'],
            ])
            : [];

        return PayrollEntitlementCalculator::calculateEntitlement([
            'company_id' => $employee->company_id,
            'month' => $month->format('Y-m'),
            'use_new_policy' => $useNewPolicy,
            'basic_salary' => $basic,
            'rewards_amount' => $rewards,
            'advance_deduction' => $advanceAmount,
            'overtime_minutes' => $overtimeMinutes,
            'absent_days' => $effectiveAbsentDays,
            'collected_deduction' => $collectedDeduction,
            'collection_notes' => $collectionNotes,
            'resolved_policy' => $resolvedPolicy,
            'late_and_comp' => $lateAndComp,
            'legacy_late_amount' => $legacyLateAmount,
            'snapshot_base' => $snapshotBase,
        ]);
    }

    /**
     * Recalculate net amount, remaining amount, and payment status.
     */
    public static function computeTotals(float $basic, float $additional, float $deductions, float $paid = 0): array
    {
        return PayrollEntitlementCalculator::computeTotals($basic, $additional, $deductions, $paid);
    }

    /**
     * Synchronize and recalculate totals for the given payroll record.
     */
    public static function syncTotalsForRecord(PayrollRecord $record): void
    {
        // Collection obligations are entered directly; retain existing historical component fields.
        if ($record->operation_type === 'collection') {
            $paid = (float) ($record->paid_amount ?? 0);
            $net = (float) ($record->net_amount ?? 0);
            foreach (['basic_salary', 'overtime_amount', 'rewards_amount', 'additional_amount', 'advance_deduction', 'absence_deduction', 'deduction_amount'] as $component) {
                $record->{$component} = $record->exists && $record->getOriginal('operation_type') === 'collection'
                    ? $record->getOriginal($component)
                    : 0;
            }
            $record->remaining_amount = round(max(0, $net - $paid), 2);
            $record->payment_status = ($paid >= $net && $net > 0)
                ? PaymentStatus::PAID
                : ($paid > 0 ? PaymentStatus::PARTIALLY_PAID : PaymentStatus::UNPAID);

            return;
        }

        $basic = (float) ($record->basic_salary ?? 0);
        $overtime = (float) ($record->overtime_amount ?? 0);
        $rewards = (float) ($record->rewards_amount ?? 0);

        $snapshot = is_array($record->metadata['calculation_snapshot'] ?? null) ? $record->metadata['calculation_snapshot'] : [];
        $fixedAllowances = ! empty($snapshot['use_new_policy']) ? (float) ($snapshot['fixed_allowances_total'] ?? 0) : 0.0;
        $compensationAmount = ! empty($snapshot['use_new_policy']) ? (float) ($snapshot['compensation_amount'] ?? 0) : 0.0;

        $sumAdditions = round($overtime + $rewards + $fixedAllowances + $compensationAmount, 2);
        if (! empty($snapshot['use_new_policy'])) {
            $record->additional_amount = $sumAdditions;
        } elseif ($sumAdditions > 0 || ! isset($record->additional_amount)) {
            $record->additional_amount = $sumAdditions;
        } else {
            $record->additional_amount = round((float) ($record->additional_amount ?? 0), 2);
        }

        $advance = (float) ($record->advance_deduction ?? 0);
        $absence = (float) ($record->absence_deduction ?? 0);
        $collected = (float) ($record->metadata['collected_deduction'] ?? 0);
        $sumDeductions = round($advance + $absence + $collected, 2);
        if (! empty($snapshot['use_new_policy'])) {
            $record->deduction_amount = $sumDeductions;
        } elseif ($sumDeductions > 0 || ! isset($record->deduction_amount)) {
            $record->deduction_amount = $sumDeductions;
        } else {
            $record->deduction_amount = round((float) ($record->deduction_amount ?? 0), 2);
        }

        $paid = (float) ($record->paid_amount ?? 0);
        $totals = static::computeTotals($basic, $record->additional_amount, $record->deduction_amount, $paid);

        $record->net_amount = $totals['net_amount'];
        $record->remaining_amount = $totals['remaining_amount'];
        $record->payment_status = $totals['payment_status'];
    }

    /**
     * Explicitly recalculate an existing non-financially-impacted payroll record under the current policy.
     */
    public static function recalculateExistingRecord(PayrollRecord $record): PayrollRecord
    {
        return PayrollEntitlementService::recalculateExistingRecord($record);
    }

    /**
     * Resolve unified payroll financial data for an employee (whether existing or calculated on-the-fly).
     */
    public static function resolveEmployeePayrollData(Employee $emp, ?PayrollRecord $existing, string $payrollMonth, bool $useLoadedRelations = false): array
    {
        if ($existing) {
            $basic = (float) $existing->basic_salary;
            $additional = (float) $existing->additional_amount;
            $deductions = (float) $existing->deduction_amount;
            $paid = (float) ($existing->paid_amount ?? 0.0);
            $recordNumber = $existing->record_number;
            $notes = $existing->notes ?? '';

            if ($existing->operation_type === 'collection') {
                if ($existing->isManaged()) {
                    $summary = PayrollRecordFinancialService::collectionSummary($existing);

                    return [
                        'basic_salary' => 0.0,
                        'additional_amount' => 0.0,
                        'deduction_amount' => 0.0,
                        'collected_deduction' => 0.0,
                        'collection_notes' => '',
                        'net_amount' => (float) $summary['due'],
                        'paid_amount' => (float) $summary['total_settled'],
                        'receipt_received' => (float) ($summary['receipt_received'] ?? 0.0),
                        'deduction_settled' => (float) ($summary['deduction_settled'] ?? 0.0),
                        'remaining_amount' => (float) $summary['remaining'],
                        'deduction_reserved' => (float) ($summary['deduction_reserved'] ?? 0.0),
                        'pending_receipts' => (float) ($summary['pending_receipts'] ?? 0.0),
                        'available_to_settle' => (float) ($summary['available_to_settle'] ?? $summary['remaining']),
                        'payment_status' => $existing->payment_status,
                        'record_number' => $recordNumber,
                        'notes' => $notes,
                    ];
                }

                $net = (float) $existing->net_amount;
                $remaining = (float) ($existing->remaining_amount ?? max(0.0, $net - $paid));

                return [
                    'basic_salary' => 0.0,
                    'additional_amount' => 0.0,
                    'deduction_amount' => 0.0,
                    'collected_deduction' => 0.0,
                    'collection_notes' => '',
                    'net_amount' => $net,
                    'paid_amount' => $paid,
                    'receipt_received' => $paid,
                    'deduction_settled' => 0.0,
                    'remaining_amount' => $remaining,
                    'deduction_reserved' => 0.0,
                    'pending_receipts' => 0.0,
                    'available_to_settle' => $remaining,
                    'payment_status' => $existing->payment_status,
                    'record_number' => $recordNumber,
                    'notes' => $notes,
                ];
            }

            if ($existing->isManaged()) {
                $summary = PayrollRecordFinancialService::payrollSummary($existing, $useLoadedRelations);

                return [
                    'basic_salary' => $basic,
                    'additional_amount' => $additional,
                    'deduction_amount' => round($deductions + $summary['deduction_confirmed'], 2),
                    'collected_deduction' => $summary['deduction_confirmed'],
                    'collection_notes' => $existing->metadata['collection_notes'] ?? '',
                    'net_amount' => $summary['effective_net'],
                    'paid_amount' => $summary['paid'],
                    'remaining_amount' => $summary['remaining'],
                    'deduction_reserved' => (float) ($summary['deduction_reserved'] ?? 0.0),
                    'available_for_disbursement' => (float) ($summary['available_for_disbursement'] ?? $summary['remaining']),
                    'payment_status' => $existing->payment_status,
                    'record_number' => $recordNumber,
                    'notes' => $notes,
                ];
            }

            $collectedDeduction = (float) ($existing->metadata['collected_deduction'] ?? 0);
            $collectionNotes = $existing->metadata['collection_notes'] ?? '';
            $totals = static::computeTotals($basic, $additional, $deductions, $paid);

            return [
                'basic_salary' => $basic,
                'additional_amount' => $additional,
                'deduction_amount' => $deductions,
                'collected_deduction' => $collectedDeduction,
                'collection_notes' => $collectionNotes,
                'net_amount' => $totals['net_amount'],
                'paid_amount' => $paid,
                'remaining_amount' => $totals['remaining_amount'],
                'payment_status' => $totals['payment_status'],
                'record_number' => $recordNumber,
                'notes' => $notes,
            ];
        } else {
            $financials = static::calculateEmployeeFinancials($emp->id, $payrollMonth);
            $basic = (float) ($emp->basic_salary ?? 0.0);
            $additional = (float) ($financials['additional_amount'] ?? 0.0);
            $deductions = (float) ($financials['deduction_amount'] ?? 0.0);
            $paid = 0.0;
            $recordNumber = null;
            $notes = '';
            $collectedDeduction = (float) ($financials['collected_deduction'] ?? 0);
            $collectionNotes = $financials['collection_notes'] ?? '';

            $totals = static::computeTotals($basic, $additional, $deductions, $paid);

            return [
                'basic_salary' => $basic,
                'additional_amount' => $additional,
                'deduction_amount' => $deductions,
                'collected_deduction' => $collectedDeduction,
                'collection_notes' => $collectionNotes,
                'net_amount' => $totals['net_amount'],
                'paid_amount' => $paid,
                'remaining_amount' => $totals['remaining_amount'],
                'payment_status' => $totals['payment_status'],
                'record_number' => $recordNumber,
                'notes' => $notes,
            ];
        }
    }

    /**
     * Validation rule to prevent duplicate payroll/collection records.
     */
    public static function uniquePayrollRule(callable $get, $record): Closure
    {
        return function (string $attribute, $value, Closure $fail) use ($get, $record) {
            $empId = $get('employee_id');
            if (! $empId || ! $value) {
                return;
            }

            $date = Carbon::parse($value);
            $companyId = $get('company_id') ?? auth()->user()?->company_id;
            $opType = $get('operation_type') ?? 'payroll';

            $exists = PayrollRecord::where('employee_id', $empId)
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->where('operation_type', $opType)
                ->whereYear('payroll_month', $date->year)
                ->whereMonth('payroll_month', $date->month)
                ->when($record, fn ($q) => $q->where('id', '!=', $record->id))
                ->exists();

            if ($exists) {
                $name = Employee::find($empId)?->user?->name ?? "#{$empId}";
                $fail("تنبيه: مسير الرواتب للموظف ({$name}) عن شهر ({$date->translatedFormat('F Y')}) مسجل مسبقاً في النظام ولا يمكن تكراره.");
            }
        };
    }

    /**
     * Process salary disbursement, create Treasury transaction and Payroll payment record
     */
    public static function disburseSalary(
        PayrollRecord $record,
        float $amount,
        ?string $paymentDate = null,
        string $paymentMethod = 'cash',
        ?string $notes = null
    ): PayrollPayment {
        if ($record->isCollection()) {
            if ($record->isManaged() || ! $record->hasFinancialImpact()) {
                throw ValidationException::withMessages([
                    'operation_type' => __('financial.errors.collection_uses_receipt_workflow'),
                ]);
            }
        } elseif ($record->isManaged()) {
            $res = PayrollDisbursementService::disburse($record, [
                'request_key' => PayrollDisbursementService::newRequestKey(),
                'amount' => $amount,
                'payment_date' => $paymentDate,
                'payment_method' => $paymentMethod,
                'notes' => $notes,
                'confirm' => true,
            ]);

            if (! $res['payment']) {
                throw ValidationException::withMessages([
                    'payment_method' => __('financial.errors.non_cash_destination_required'),
                ]);
            }

            return $res['payment'];
        }

        return DB::transaction(function () use ($record, $amount, $paymentDate, $paymentMethod, $notes) {
            $paymentDate = $paymentDate ?: now()->toDateString();
            $companyId = $record->company_id ?? auth()->user()?->company_id ?? $record->employee?->company_id;

            $isCollection = ($record->operation_type === 'collection');
            $mainCategory = $isCollection ? PaymentItemCategory::SALARY_COLLECTION : PaymentItemCategory::SALARY_PAYMENT;
            $subItemLabel = $isCollection
                ? __('finance.payment_collection_items.categories.salary_collection')
                : __('finance.payment_collection_items.categories.salary_payment');
            $txType = $isCollection ? TreasuryTransactionType::INCOMING : TreasuryTransactionType::OUTGOING;

            $item = PaymentCollectionItem::firstOrCreate(
                [
                    'company_id' => $companyId,
                    'main_item' => $mainCategory,
                ],
                [
                    'sub_item' => $subItemLabel,
                    'service_price' => 0,
                ]
            );

            $employeeName = $record->employee?->user?->name ?? "#{$record->employee_id}";
            $monthFormatted = Carbon::parse($record->payroll_month)->format('Y-m');
            $txTitle = $isCollection ? 'تحصيل رواتب' : 'تسليم رواتب';

            $treasuryTx = TreasuryTransaction::create([
                'company_id' => $companyId,
                'transaction_type' => $txType,
                'payment_collection_item_id' => $item->id,
                'recipient_or_payer' => $employeeName,
                'amount' => $amount,
                'description' => "{$txTitle}: {$employeeName} ({$monthFormatted}) [{$record->record_number}]",
                'executed_by' => auth()->user()?->employee?->id,
                'transaction_date' => $paymentDate,
            ]);

            $payment = PayrollPayment::create([
                'payroll_record_id' => $record->id,
                'company_id' => $companyId,
                'employee_id' => $record->employee_id,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'treasury_transaction_id' => $treasuryTx->id,
                'executed_by' => auth()->user()?->employee?->id,
                'notes' => $notes,
            ]);

            $totalPaid = (float) $record->payments()->sum('amount');
            $record->paid_amount = $totalPaid;
            $record->remaining_amount = round(max(0, (float) $record->net_amount - $totalPaid), 2);
            $record->payment_status = ($record->remaining_amount <= 0 && (float) $record->net_amount > 0)
                ? PaymentStatus::PAID
                : ($totalPaid > 0 ? PaymentStatus::PARTIALLY_PAID : PaymentStatus::UNPAID);
            $record->saveQuietly();

            Log::channel('payroll')->info("💵 [Salary Disbursed] Amount: {$amount} SAR for Employee: {$employeeName} (#{$record->employee_id}) - Payment: #{$payment->payment_number} | Treasury: #{$treasuryTx->transaction_number}");

            return $payment;
        });
    }

    /**
     * Reverse a single disbursement payment by generating an offsetting TreasuryTransaction.
     */
    public static function reverseDisbursementPayment(
        PayrollPayment $payment,
        ?string $reason = null
    ): ?TreasuryTransaction {
        $amount = (float) $payment->amount;
        if ($amount <= 0) {
            return null;
        }

        $record = $payment->payrollRecord;
        $companyId = $payment->company_id
            ?? $record?->company_id
            ?? auth()->user()?->company_id
            ?? $payment->employee?->company_id
            ?? $record?->employee?->company_id;

        $isCollection = ($record?->operation_type === 'collection');
        // If originally collection (INCOMING to treasury), reversing means refunding/paying OUT (OUTGOING)
        // If originally payroll payment (OUTGOING from treasury), reversing means depositing back IN (INCOMING)
        $txType = $isCollection ? TreasuryTransactionType::OUTGOING : TreasuryTransactionType::INCOMING;
        $mainCategory = $isCollection ? PaymentItemCategory::SALARY_COLLECTION : PaymentItemCategory::SALARY_PAYMENT;
        $subItemLabel = $isCollection
            ? __('finance.payment_collection_items.categories.salary_collection_refund')
            : __('finance.payment_collection_items.categories.salary_refund');

        $item = PaymentCollectionItem::firstOrCreate(
            [
                'company_id' => $companyId,
                'main_item' => $mainCategory,
            ],
            [
                'sub_item' => $subItemLabel,
                'service_price' => 0,
            ]
        );

        $employeeName = $payment->employee?->user?->name
            ?? $record?->employee?->user?->name
            ?? "#{$payment->employee_id}";

        $monthFormatted = $record?->payroll_month
            ? Carbon::parse($record->payroll_month)->format('Y-m')
            : now()->format('Y-m');

        $recordNumber = $record?->record_number ?? $payment->payment_number ?? ('#'.$payment->id);
        $descKey = $isCollection ? 'finance.payroll_records.reversal.collection_desc' : 'finance.payroll_records.reversal.salary_desc';
        $description = __($descKey, [
            'employee' => $employeeName,
            'month' => $monthFormatted,
            'number' => $recordNumber,
        ]);

        if ($reason) {
            $description .= " ({$reason})";
        }

        $treasuryTx = TreasuryTransaction::create([
            'company_id' => $companyId,
            'transaction_type' => $txType,
            'payment_collection_item_id' => $item->id,
            'recipient_or_payer' => $employeeName,
            'amount' => $amount,
            'description' => $description,
            'executed_by' => auth()->user()?->employee?->id,
            'transaction_date' => now()->toDateString(),
        ]);

        Log::channel('payroll')->info("🔄 [Disbursement Reversed] Amount: {$amount} SAR for Employee: {$employeeName} (#{$payment->employee_id}) - Payment: #{$payment->payment_number} | Reversal Treasury: #{$treasuryTx->transaction_number}");

        return $treasuryTx;
    }

    /**
     * Reverse all disbursement payments belonging to a PayrollRecord when deleted or cancelled.
     */
    public static function reverseDisbursementsForRecord(
        PayrollRecord $record,
        ?string $reason = null
    ): int {
        return DB::transaction(function () use ($record, $reason) {
            $reversedCount = 0;
            $payments = $record->payments()->get();

            foreach ($payments as $payment) {
                if ((float) $payment->amount > 0) {
                    static::reverseDisbursementPayment($payment, $reason);
                    $reversedCount++;
                }
            }

            // Fallback: If record had paid_amount > 0 but no separate payment rows exist in payroll_payments
            if ($reversedCount === 0 && (float) $record->paid_amount > 0) {
                $syntheticPayment = new PayrollPayment([
                    'payroll_record_id' => $record->id,
                    'company_id' => $record->company_id,
                    'employee_id' => $record->employee_id,
                    'amount' => (float) $record->paid_amount,
                    'payment_number' => $record->record_number,
                ]);
                $syntheticPayment->setRelation('payrollRecord', $record);
                $syntheticPayment->setRelation('employee', $record->employee);
                static::reverseDisbursementPayment($syntheticPayment, $reason);
                $reversedCount++;
            }

            return $reversedCount;
        });
    }
}
