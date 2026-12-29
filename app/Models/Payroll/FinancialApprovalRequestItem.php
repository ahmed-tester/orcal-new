<?php

namespace App\Models\Payroll;

use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Services\Payroll\PayrollRecordDeletionService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class FinancialApprovalRequestItem extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (FinancialApprovalRequestItem $item): void {
            if ($item->payroll_record_id === null || (int) $item->payroll_record_id <= 0) {
                throw ValidationException::withMessages([
                    'payroll_record_id' => __('financial.errors.source_payroll_record_deleted'),
                ]);
            }
        });

        static::updating(function (FinancialApprovalRequestItem $item): void {
            $originalRecordId = $item->getOriginal('payroll_record_id');

            if ($originalRecordId === null) {
                throw ValidationException::withMessages([
                    'payroll_record_id' => __('financial.errors.source_payroll_record_deleted'),
                ]);
            }

            if ($item->isDirty('payroll_record_id')) {
                $isAuthorizedArchiving = $item->payroll_record_id === null
                    && PayrollRecordDeletionService::isAuthorizedApprovalItemArchivingInProgress((int) $item->id);

                if (! $isAuthorizedArchiving) {
                    throw ValidationException::withMessages([
                        'payroll_record_id' => __('financial.errors.cannot_delete_with_financial_records'),
                    ]);
                }
            }
        });

        static::deleting(function (FinancialApprovalRequestItem $item): void {
            if ($item->getOriginal('payroll_record_id') === null) {
                throw ValidationException::withMessages([
                    'payroll_record_id' => __('financial.errors.source_payroll_record_deleted'),
                ]);
            }
        });
    }

    protected $fillable = [
        'request_id',
        'version',
        'payroll_record_id',
        'employee_id',
        'company_id',
        'branch_id',
        'payroll_month',
        'employee_name_snapshot',
        'employee_number_snapshot',
        'net_amount',
        'previously_paid_amount',
        'requested_amount',
        'payment_method',
        'destination_reference',
        'reference_number',
        'proof_path',
        'reason_description',
        'data_fingerprint',
        'idempotency_key',
        'status',
        'payroll_payment_id',
        'error_message',
        'snapshot',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'net_amount' => 'decimal:2',
            'previously_paid_amount' => 'decimal:2',
            'requested_amount' => 'decimal:2',
            'status' => FinancialApprovalItemStatus::class,
            'snapshot' => 'array',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(FinancialApprovalRequest::class, 'request_id');
    }

    public function payrollRecord(): BelongsTo
    {
        return $this->belongsTo(PayrollRecord::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function payrollPayment(): BelongsTo
    {
        return $this->belongsTo(PayrollPayment::class);
    }

    public function isArchivedDeletedPayrollSource(): bool
    {
        return $this->payroll_record_id === null
            && is_array($this->snapshot['deleted_payroll_record'] ?? null);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function archivedPayrollSource(): ?array
    {
        return $this->isArchivedDeletedPayrollSource()
            ? $this->snapshot['deleted_payroll_record']
            : null;
    }
}
