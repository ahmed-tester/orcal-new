<?php

namespace App\Models;

use App\Contracts\HasAuthorizationCompany;
use App\Enums\InstallmentStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Services\CodeGeneratorService;
use App\Services\Installments\InstallmentApprovalExecutionService;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Installment extends Model implements HasAuthorizationCompany
{
    use HasFactory, HasHijriDates;

    public function getHijriDateFieldNames(): array
    {
        return [
            'installment_date',
            'start_due_date',
            'final_due_date',
        ];
    }

    protected $fillable = [
        'installment_number',
        'transaction_type',
        'beneficiary_type',
        'installment_date',
        'company_id',
        'employee_id',
        'external_name',
        'external_national_id',
        'external_phone',
        'external_email',
        'external_address',
        'guarantor_id',
        'installment_type_id',
        'total_amount',
        'down_payment',
        'monthly_amount',
        'paid_amount',
        'remaining_amount',
        'months_count',
        'start_due_date',
        'final_due_date',
        'notify_employee_id',
        'notification_notes',
        'description',
        'executed_by',
        'financial_approval_request_id',
        'treasury_transaction_id',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'installment_date' => 'date',
            'start_due_date' => 'date',
            'final_due_date' => 'date',
            'total_amount' => 'decimal:2',
            'down_payment' => 'decimal:2',
            'monthly_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'remaining_amount' => 'decimal:2',
            'status' => InstallmentStatus::class,
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Installment $installment) {
            if (empty($installment->transaction_type)) {
                $installment->transaction_type = 'installment';
            }

            if (empty($installment->beneficiary_type)) {
                $installment->beneficiary_type = ! empty($installment->external_name) ? 'external' : 'internal';
            }

            if ($installment->beneficiary_type !== 'external' && empty($installment->company_id)) {
                $installment->company_id = $installment->employee?->company_id ?? auth()->user()?->company_id ?? auth()->user()?->employee?->company_id;
            }

            if (empty($installment->installment_number)) {
                $prefix = ($installment->transaction_type === 'advance') ? 'ADV' : 'INS';
                $installment->installment_number = CodeGeneratorService::generate(
                    modelClass: static::class,
                    column: 'installment_number',
                    prefix: $prefix,
                    companyId: $installment->company_id,
                );
            }

            if (empty($installment->installment_date)) {
                $installment->installment_date = now()->toDateString();
            }

            if (empty($installment->executed_by)) {
                $installment->executed_by = auth()->user()?->employee?->id;
            }

            $approvalRequestId = $installment->financial_approval_request_id
                ? (int) $installment->financial_approval_request_id
                : null;
            $isExecuting = InstallmentApprovalExecutionService::isExecutingRequest($approvalRequestId);

            if (($approvalRequestId !== null || $installment->treasury_transaction_id !== null) && ! $isExecuting) {
                throw ValidationException::withMessages([
                    'financial_approval_request_id' => __('finance.installments.approval.errors.direct_disbursement_blocked'),
                ]);
            }

            if ((float) ($installment->paid_amount ?? 0) > 0 && ! $isExecuting) {
                throw ValidationException::withMessages([
                    'paid_amount' => __('finance.installments.approval.errors.direct_paid_amount_blocked'),
                ]);
            }
        });

        static::updating(function (Installment $installment) {
            $approvalRequestId = $installment->financial_approval_request_id
                ? (int) $installment->financial_approval_request_id
                : null;

            if (InstallmentApprovalExecutionService::isExecutingRequest($approvalRequestId)
                || InstallmentApprovalExecutionService::isRecalculatingInstallment((int) $installment->id)) {
                return;
            }

            if ($installment->isDirty(['financial_approval_request_id', 'treasury_transaction_id'])) {
                throw ValidationException::withMessages([
                    'financial_approval_request_id' => __('finance.installments.approval.errors.approved_link_immutable'),
                ]);
            }

            if ($installment->isDirty('paid_amount')) {
                throw ValidationException::withMessages([
                    'paid_amount' => __('finance.installments.approval.errors.direct_paid_amount_blocked'),
                ]);
            }

            $hasApprovedOrigin = $installment->getOriginal('financial_approval_request_id') !== null
                || $installment->getOriginal('treasury_transaction_id') !== null;
            $hasPayments = $installment->payments()->exists();
            $hasActiveReservations = $installment->approvalRequests()
                ->where('source_type', FinancialApprovalRequest::SOURCE_INSTALLMENT)
                ->whereIn('status', [
                    FinancialApprovalStatus::PENDING_TREASURY->value,
                    FinancialApprovalStatus::PENDING_MANAGER->value,
                ])
                ->exists();

            if ($hasApprovedOrigin || $hasPayments || $hasActiveReservations) {
                $lockedFields = [
                    'transaction_type',
                    'beneficiary_type',
                    'employee_id',
                    'total_amount',
                    'down_payment',
                    'months_count',
                    'monthly_amount',
                ];

                // Allow setting company_id once administratively on legacy contracts that had NULL company_id.
                if ($installment->getOriginal('company_id') !== null) {
                    $lockedFields[] = 'company_id';
                }

                if ($installment->isDirty($lockedFields)) {
                    throw ValidationException::withMessages([
                        'total_amount' => __('finance.installments.approval.errors.contract_terms_locked'),
                    ]);
                }
            }
        });

        static::deleting(function (Installment $installment) {
            if ($installment->financial_approval_request_id !== null
                || $installment->treasury_transaction_id !== null
                || $installment->payments()->exists()
                || $installment->approvalRequests()->exists()) {
                throw ValidationException::withMessages([
                    'installment' => __('finance.installments.approval.errors.approved_contract_cannot_delete'),
                ]);
            }
        });

        static::saving(function (Installment $installment) {
            static::calculateTotals($installment);
        });
    }

    public function getBeneficiaryNameAttribute(): string
    {
        if ($this->beneficiary_type === 'external' || ! empty($this->external_name)) {
            return $this->external_name ?? 'طرف خارجي';
        }

        return $this->employee?->user?->name ?? 'غير محدد';
    }

    public function getBeneficiaryPhoneAttribute(): ?string
    {
        if ($this->beneficiary_type === 'external' || ! empty($this->external_phone)) {
            return $this->external_phone;
        }

        return $this->employee?->user?->phone ?? $this->employee?->phone ?? null;
    }

    public function isAdvance(): bool
    {
        return $this->transaction_type === 'advance';
    }

    public function isExternal(): bool
    {
        return $this->beneficiary_type === 'external';
    }

    public static function calculateTotals(Installment $installment): void
    {
        $installment->total_amount = (float) ($installment->total_amount ?? 0);
        $installment->down_payment = (float) ($installment->down_payment ?? 0);
        $installment->paid_amount = (float) ($installment->paid_amount ?? 0);
        $installment->months_count = max(1, (int) ($installment->months_count ?: 1));

        $total = $installment->total_amount;
        $down = $installment->down_payment;
        $paid = $installment->paid_amount;
        $months = $installment->months_count;

        if (empty($installment->monthly_amount) || (float) $installment->monthly_amount == 0) {
            $netToDivide = max(0, $total - $down);
            $installment->monthly_amount = round($netToDivide / $months, 2);
        } else {
            $installment->monthly_amount = (float) $installment->monthly_amount;
        }

        $remaining = max(0, $total - $down - $paid);
        $installment->remaining_amount = round($remaining, 2);

        if ($remaining <= 0 && $total > 0) {
            $installment->status = InstallmentStatus::COMPLETED;
        } elseif ($installment->status === InstallmentStatus::COMPLETED && $remaining > 0) {
            $installment->status = InstallmentStatus::OPEN;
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

    public function installmentType(): BelongsTo
    {
        return $this->belongsTo(InstallmentType::class);
    }

    public function notifyEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'notify_employee_id');
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'executed_by');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(InstallmentSchedule::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(InstallmentPayment::class);
    }

    public function guarantor(): BelongsTo
    {
        return $this->belongsTo(Guarantor::class);
    }

    public function financialApprovalRequest(): BelongsTo
    {
        return $this->belongsTo(FinancialApprovalRequest::class, 'financial_approval_request_id');
    }

    public function treasuryTransaction(): BelongsTo
    {
        return $this->belongsTo(TreasuryTransaction::class, 'treasury_transaction_id');
    }

    public function approvalRequests(): HasMany
    {
        return $this->hasMany(FinancialApprovalRequest::class, 'installment_id');
    }

    public function authorizationCompanyId(bool $fresh = false): ?int
    {
        $attrs = $this->getAttributes();
        $needsReload = $this->exists && (
            $fresh
            || ! array_key_exists('company_id', $attrs)
            || ! array_key_exists('employee_id', $attrs)
        );

        $source = $needsReload
            ? static::query()->select(['id', 'company_id', 'employee_id'])->find($this->getKey())
            : $this;

        if (! $source) {
            return null;
        }

        $ownCompanyId = is_numeric($source->company_id) ? (int) $source->company_id : null;
        if ($ownCompanyId !== null && $ownCompanyId > 0) {
            return $ownCompanyId;
        }

        if ($source->employee_id) {
            $employee = (! $fresh && $source->relationLoaded('employee'))
                ? $source->getRelation('employee')
                : Employee::query()->select(['id', 'company_id'])->find($source->employee_id);

            $empCompanyId = is_numeric($employee?->company_id) ? (int) $employee->company_id : null;

            return $empCompanyId !== null && $empCompanyId > 0 ? $empCompanyId : null;
        }

        return null;
    }
}
