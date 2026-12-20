<?php

namespace App\Models;

use App\Contracts\HasAuthorizationCompany;
use App\Enums\InstallmentPaymentSource;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\PayrollRecord;
use App\Services\CodeGeneratorService;
use App\Services\Installments\InstallmentApprovalExecutionService;
use App\Services\Installments\InstallmentApprovalService;
use App\Traits\HasApprovalStatus;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class InstallmentPayment extends Model implements HasAuthorizationCompany
{
    use HasApprovalStatus, HasFactory, HasHijriDates;

    public function getHijriDateFieldNames(): array
    {
        return [
            'payment_date',
        ];
    }

    protected $fillable = [
        'voucher_number',
        'company_id',
        'employee_id',
        'installment_id',
        'payment_type',
        'installment_schedule_id',
        'payment_date',
        'amount',
        'payment_source',
        'treasury_transaction_id',
        'payroll_record_id',
        'description',
        'executed_by',
        'financial_approval_request_id',
        'financial_receipt_id',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'payment_source' => InstallmentPaymentSource::class,
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (InstallmentPayment $payment) {
            $source = $payment->payment_source instanceof InstallmentPaymentSource
                ? $payment->payment_source
                : InstallmentPaymentSource::tryFrom((string) $payment->payment_source);

            if ($source === InstallmentPaymentSource::PAYROLL_DEDUCTION || $payment->payroll_record_id !== null) {
                throw ValidationException::withMessages([
                    'payment_source' => __('finance.installments.approval.errors.payroll_deduction_disabled'),
                ]);
            }

            $approvalRequestId = $payment->financial_approval_request_id
                ? (int) $payment->financial_approval_request_id
                : null;

            if (! InstallmentApprovalExecutionService::isExecutingRequest($approvalRequestId)) {
                throw ValidationException::withMessages([
                    'financial_approval_request_id' => __('finance.installments.approval.errors.direct_payment_blocked'),
                ]);
            }

            if ($payment->installment) {
                if (empty($payment->payment_type)) {
                    $payment->payment_type = $payment->installment->transaction_type ?? 'installment';
                }
                if (empty($payment->company_id)) {
                    $payment->company_id = $payment->installment->company_id;
                }
                if (empty($payment->employee_id)) {
                    $payment->employee_id = $payment->installment->employee_id;
                }
            }

            if (empty($payment->company_id)) {
                $payment->company_id = auth()->user()?->company_id ?? auth()->user()?->employee?->company_id;
            }

            if (empty($payment->voucher_number)) {
                $prefix = ($payment->payment_type === 'advance') ? 'PADV' : 'P';
                $payment->voucher_number = CodeGeneratorService::generate(
                    modelClass: static::class,
                    column: 'voucher_number',
                    prefix: $prefix,
                    companyId: $payment->company_id,
                );
            }

            if (empty($payment->payment_date)) {
                $payment->payment_date = now()->toDateString();
            }

            if (empty($payment->executed_by)) {
                $payment->executed_by = auth()->user()?->employee?->id;
            }
        });

        static::updating(function (InstallmentPayment $payment) {
            $dirtyKeys = array_keys($payment->getDirty());
            $allowedKeys = ['description', 'updated_at'];

            if (InstallmentApprovalService::isUpdatingDescription((int) $payment->id)) {
                $allowedKeys[] = 'metadata';
            }

            $disallowed = array_diff($dirtyKeys, $allowedKeys);
            if ($disallowed !== []) {
                throw ValidationException::withMessages([
                    'description' => __('finance.installments.approval.errors.payment_immutable'),
                ]);
            }

            if (in_array('metadata', $dirtyKeys, true)) {
                $oldMetaRaw = $payment->getOriginal('metadata');
                $oldMeta = is_string($oldMetaRaw) ? (json_decode($oldMetaRaw, true) ?? []) : ($oldMetaRaw ?? []);
                $newMeta = is_array($payment->metadata) ? $payment->metadata : [];

                unset($oldMeta['description_audit'], $newMeta['description_audit']);
                if ($oldMeta !== $newMeta) {
                    throw ValidationException::withMessages([
                        'description' => __('finance.installments.approval.errors.payment_immutable'),
                    ]);
                }
            }
        });

        static::deleting(function (InstallmentPayment $payment) {
            if ($payment->financial_approval_request_id !== null
                || $payment->financial_receipt_id !== null
                || $payment->treasury_transaction_id !== null) {
                throw ValidationException::withMessages([
                    'payment' => __('finance.installments.approval.errors.approved_payment_cannot_delete'),
                ]);
            }
        });

        static::saving(function (InstallmentPayment $payment) {
            $payment->amount = (float) ($payment->amount ?? 0);
        });

        static::saved(function (InstallmentPayment $payment) {
            if (InstallmentApprovalService::isUpdatingDescription((int) $payment->id)) {
                return;
            }

            static::syncBalancesFor($payment);
        });

        static::deleted(function (InstallmentPayment $payment) {
            static::syncBalancesFor($payment);
        });
    }

    public static function syncBalancesFor(InstallmentPayment $payment): void
    {
        $installment = $payment->installment()->first();
        if ($installment) {
            InstallmentApprovalExecutionService::withRecalculatingInstallment((int) $installment->id, function () use ($installment): void {
                $totalPaid = round((float) $installment->payments()->sum('amount'), 2);
                $installment->paid_amount = $totalPaid;
                $installment->save();
            });
        }

        $schedule = $payment->schedule()->first();
        if ($schedule) {
            $schedulePaid = round((float) $schedule->payments()->sum('amount'), 2);
            $schedule->paid_amount = $schedulePaid;
            $schedule->remaining_amount = round(max(0, (float) $schedule->amount - $schedulePaid), 2);
            if ($schedule->remaining_amount <= 0) {
                $schedule->status = 'paid';
            } elseif ($schedulePaid > 0) {
                $schedule->status = 'partial';
            } else {
                $schedule->status = 'pending';
            }
            $schedule->save();
        }
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(Installment::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(InstallmentSchedule::class, 'installment_schedule_id');
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'executed_by');
    }

    public function treasuryTransaction(): BelongsTo
    {
        return $this->belongsTo(TreasuryTransaction::class);
    }

    public function payrollRecord(): BelongsTo
    {
        return $this->belongsTo(PayrollRecord::class);
    }

    public function financialApprovalRequest(): BelongsTo
    {
        return $this->belongsTo(FinancialApprovalRequest::class, 'financial_approval_request_id');
    }

    public function financialReceipt(): BelongsTo
    {
        return $this->belongsTo(FinancialReceipt::class, 'financial_receipt_id');
    }

    public function authorizationCompanyId(bool $fresh = false): ?int
    {
        $attrs = $this->getAttributes();
        $needsReload = $this->exists && (
            $fresh
            || ! array_key_exists('company_id', $attrs)
            || ! array_key_exists('installment_id', $attrs)
        );

        $source = $needsReload
            ? static::query()->select(['id', 'company_id', 'installment_id'])->find($this->getKey())
            : $this;

        if (! $source) {
            return null;
        }

        $ownCompanyId = is_numeric($source->company_id) ? (int) $source->company_id : null;
        $parentCompanyId = null;

        if ($source->installment_id) {
            $installment = (! $fresh && $source->relationLoaded('installment'))
                ? $source->getRelation('installment')
                : Installment::query()->select(['id', 'company_id'])->find($source->installment_id);

            if (! $installment) {
                return null;
            }

            $parentCompanyId = is_numeric($installment->company_id) ? (int) $installment->company_id : null;
        }

        if ($ownCompanyId !== null && $parentCompanyId !== null && $ownCompanyId !== $parentCompanyId) {
            return null;
        }

        $resolved = $parentCompanyId ?? $ownCompanyId;

        return $resolved !== null && $resolved > 0 ? $resolved : null;
    }
}
