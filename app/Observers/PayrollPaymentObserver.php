<?php

namespace App\Observers;

use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Services\CodeGeneratorService;
use App\Services\Payroll\PayrollCalculationService;
use App\Services\Payroll\PayrollRecordDeletionService;
use App\Services\Payroll\PayrollRecordFinancialService;
use Illuminate\Validation\ValidationException;

class PayrollPaymentObserver
{
    /**
     * Handle the PayrollPayment "creating" event.
     */
    public function creating(PayrollPayment $payment): void
    {
        if ($payment->payroll_record_id === null || (int) $payment->payroll_record_id <= 0) {
            throw ValidationException::withMessages([
                'payroll_record_id' => __('financial.errors.source_payroll_record_deleted'),
            ]);
        }

        if (empty($payment->payment_number)) {
            $payment->payment_number = CodeGeneratorService::generate(
                modelClass: PayrollPayment::class,
                column: 'payment_number',
                prefix: 'PAY',
                companyId: $payment->company_id,
                padLength: 4,
                datePart: 'Ym',
            );
        }

        if (empty($payment->payment_date)) {
            $payment->payment_date = now()->toDateString();
        }

        if (empty($payment->executed_by)) {
            $payment->executed_by = auth()->user()?->employee?->id;
        }
    }

    /**
     * Handle the PayrollPayment "updating" event.
     */
    public function updating(PayrollPayment $payment): void
    {
        $originalRecordId = $payment->getOriginal('payroll_record_id');

        if ($originalRecordId === null) {
            throw ValidationException::withMessages([
                'payroll_record_id' => __('financial.errors.source_payroll_record_deleted'),
            ]);
        }

        if ($payment->isDirty('payroll_record_id')) {
            $isAuthorizedArchiving = $payment->payroll_record_id === null
                && PayrollRecordDeletionService::isAuthorizedPaymentArchivingInProgress((int) $payment->id);

            if (! $isAuthorizedArchiving) {
                throw ValidationException::withMessages([
                    'payroll_record_id' => __('financial.errors.cannot_delete_with_financial_records'),
                ]);
            }
        }
    }

    /**
     * Handle the PayrollPayment "saved" event.
     */
    public function saved(PayrollPayment $payment): void
    {
        $this->syncRecordPaidAmount($payment);
    }

    /**
     * Handle the PayrollPayment "deleting" event.
     */
    public function deleting(PayrollPayment $payment): void
    {
        if ($payment->getOriginal('payroll_record_id') === null) {
            throw ValidationException::withMessages([
                'payment' => __('financial.errors.source_payroll_record_deleted'),
            ]);
        }

        if ($payment->payrollRecord?->isManaged()
            || ($payment->metadata['financial_flow'] ?? null) === PayrollRecord::FLOW_MANAGED) {
            throw ValidationException::withMessages([
                'payment' => __('financial.errors.cannot_delete_with_financial_records'),
            ]);
        }

        if (! ($payment->payrollRecord?->isDeletingRecord ?? false)) {
            PayrollCalculationService::reverseDisbursementPayment($payment, 'إلغاء وحذف دفعة مسير');
        }
    }

    /**
     * Handle the PayrollPayment "deleted" event.
     */
    public function deleted(PayrollPayment $payment): void
    {
        $this->syncRecordPaidAmount($payment);
    }

    /**
     * Synchronize total paid amount on the parent PayrollRecord.
     */
    protected function syncRecordPaidAmount(PayrollPayment $payment): void
    {
        $record = $payment->payrollRecord;
        if (! $record) {
            return;
        }

        if ($record->isManaged()) {
            if ($record->isPayroll()) {
                PayrollRecordFinancialService::syncPayroll($record);
            } else {
                PayrollRecordFinancialService::syncCollection($record);
            }

            return;
        }

        $totalPaid = (float) $record->payments()->sum('amount');
        $record->paid_amount = $totalPaid;
        $record->save();
    }
}
