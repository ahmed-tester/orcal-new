<?php

namespace App\Models\Payroll;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\InstallmentSchedule;
use App\Models\User;
use App\Models\ViolationTransaction;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class FinancialApprovalRequest extends Model
{
    use HasFactory;

    public const SOURCE_PAYROLL = 'payroll';

    public const SOURCE_VIOLATION_TRANSACTION = 'violation_transaction';

    public const SOURCE_INSTALLMENT = 'installment';

    protected $fillable = [
        'request_number',
        'source_type',
        'parent_request_id',
        'installment_id',
        'installment_schedule_id',
        'payroll_month',
        'version',
        'status',
        'submitted_by',
        'submitted_at',
        'treasury_reviewer_id',
        'treasury_reviewer_department_id',
        'treasury_reviewed_at',
        'manager_department_id',
        'manager_employee_id',
        'manager_user_id',
        'manager_decided_at',
        'executed_at',
        'employees_count',
        'total_amount',
        'notes',
        'attempt_key',
        'input_fingerprint',
        'last_error',
        'metadata',
    ];

    protected static function booted(): void
    {
        static::deleting(function (self $request): void {
            // Cascading deletes bypass the individual item observers.
            if ($request->items()->whereNull('payroll_record_id')->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages([
                    'request_id' => __('finance.payroll_records.permanent_deletion.errors.archived_request'),
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => FinancialApprovalStatus::class,
            'version' => 'integer',
            'employees_count' => 'integer',
            'total_amount' => 'decimal:2',
            'submitted_at' => 'datetime',
            'treasury_reviewed_at' => 'datetime',
            'manager_decided_at' => 'datetime',
            'executed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function treasuryReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'treasury_reviewer_id');
    }

    public function treasuryReviewerDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'treasury_reviewer_department_id');
    }

    public function managerDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'manager_department_id');
    }

    public function managerEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'manager_employee_id');
    }

    public function managerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_user_id');
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'financial_approval_request_companies', 'request_id', 'company_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(FinancialApprovalRequestItem::class, 'request_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(FinancialApprovalRequestLog::class, 'request_id')->orderByDesc('id');
    }

    public function parentRequest(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_request_id');
    }

    public function childRequests(): HasMany
    {
        return $this->hasMany(self::class, 'parent_request_id');
    }

    public function violationTransaction(): HasOne
    {
        return $this->hasOne(ViolationTransaction::class, 'financial_approval_request_id');
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(Installment::class, 'installment_id');
    }

    public function installmentSchedule(): BelongsTo
    {
        return $this->belongsTo(InstallmentSchedule::class, 'installment_schedule_id');
    }

    public function disbursedInstallment(): HasOne
    {
        return $this->hasOne(Installment::class, 'financial_approval_request_id');
    }

    public function installmentPayment(): HasOne
    {
        return $this->hasOne(InstallmentPayment::class, 'financial_approval_request_id');
    }

    public function isPayroll(): bool
    {
        return $this->source_type === self::SOURCE_PAYROLL;
    }

    public function isViolationTransaction(): bool
    {
        return $this->source_type === self::SOURCE_VIOLATION_TRANSACTION;
    }

    public function isInstallment(): bool
    {
        return $this->source_type === self::SOURCE_INSTALLMENT;
    }
}
