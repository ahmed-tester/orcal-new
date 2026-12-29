<?php

namespace App\Models\Payroll;

use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\UnifiedAuditLog;
use App\Models\User;
use App\Observers\PayrollRecordObserver;
use App\Services\Payroll\PayrollCalculationService;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[ObservedBy([PayrollRecordObserver::class])]
class PayrollRecord extends Model
{
    use HasFactory, HasHijriDates;

    public const FLOW_KEY = 'financial_workflow_version';

    public const WORKFLOW_VERSION = 1;

    public const FLOW_MANAGED = 'managed';

    public bool $skipObserverTotalsSync = false;

    /** @var array<int, list<string>> */
    private static array $deletedRecordNumbersCache = [];

    /**
     * Load retired payroll record numbers for a company once per request/process
     * so sequential code generation never reuses a deleted record number.
     *
     * @return list<string>
     */
    public static function deletedRecordNumbersForCompany(?int $companyId): array
    {
        $cacheKey = ($companyId !== null && $companyId > 0) ? $companyId : 0;
        if (array_key_exists($cacheKey, self::$deletedRecordNumbersCache)) {
            return self::$deletedRecordNumbersCache[$cacheKey];
        }

        $numbers = UnifiedAuditLog::query()
            ->whereIn('action_type', [
                'payroll_collection_record_deleted',
                'payroll_record_deleted_permanently',
            ])
            ->when(
                $cacheKey > 0,
                fn ($query) => $query->where('company_id', $cacheKey),
            )
            ->get(['payload'])
            ->map(function (UnifiedAuditLog $log) use ($cacheKey): ?string {
                $payload = $log->payload;
                if (! is_array($payload) || empty($payload['record_number'])) {
                    return null;
                }

                $payloadCompanyId = isset($payload['company_id']) ? (int) $payload['company_id'] : null;
                if ($cacheKey > 0 && $payloadCompanyId !== $cacheKey) {
                    return null;
                }

                if ($cacheKey === 0 && $payloadCompanyId !== null && $payloadCompanyId > 0) {
                    return null;
                }

                return (string) $payload['record_number'];
            })
            ->filter()
            ->unique()
            ->values()
            ->all();

        return self::$deletedRecordNumbersCache[$cacheKey] = $numbers;
    }

    public static function rememberDeletedRecordNumber(?int $companyId, string $recordNumber): void
    {
        $recordNumber = trim($recordNumber);
        if ($recordNumber === '') {
            return;
        }

        $cacheKey = ($companyId !== null && $companyId > 0) ? $companyId : 0;
        if (! array_key_exists($cacheKey, self::$deletedRecordNumbersCache)) {
            return;
        }

        if (! in_array($recordNumber, self::$deletedRecordNumbersCache[$cacheKey], true)) {
            self::$deletedRecordNumbersCache[$cacheKey][] = $recordNumber;
        }
    }

    public static function clearDeletedRecordNumbersCache(?int $companyId = null): void
    {
        if ($companyId === null) {
            self::$deletedRecordNumbersCache = [];

            return;
        }

        $cacheKey = $companyId > 0 ? $companyId : 0;
        unset(self::$deletedRecordNumbersCache[$cacheKey]);
    }

    public function getHijriDateFieldNames(): array
    {
        return [
            'payroll_month',
            'record_date',
        ];
    }

    protected $fillable = [
        'record_number',
        'company_id',
        'employee_id',
        'operation_type',
        'payroll_month',
        'record_date',
        'basic_salary',
        'overtime_amount',
        'rewards_amount',
        'additional_amount',
        'advance_deduction',
        'absence_deduction',
        'deduction_amount',
        'net_amount',
        'paid_amount',
        'remaining_amount',
        'payment_status',
        'created_by',
        'notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'payroll_month' => 'date',
            'record_date' => 'date',
            'basic_salary' => 'decimal:2',
            'overtime_amount' => 'decimal:2',
            'rewards_amount' => 'decimal:2',
            'additional_amount' => 'decimal:2',
            'advance_deduction' => 'decimal:2',
            'absence_deduction' => 'decimal:2',
            'deduction_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'remaining_amount' => 'decimal:2',
            'payment_status' => PaymentStatus::class,
            'metadata' => 'array',
        ];
    }

    public static function calculateTotals(PayrollRecord $record): void
    {
        PayrollCalculationService::syncTotalsForRecord($record);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PayrollPayment::class);
    }

    public function approvalRequestItems(): HasMany
    {
        return $this->hasMany(FinancialApprovalRequestItem::class, 'payroll_record_id');
    }

    public function hasActiveApprovalRequest(): bool
    {
        if (! $this->exists) {
            return false;
        }

        return $this->approvalRequestItems()
            ->where('status', FinancialApprovalItemStatus::PENDING->value)
            ->whereHas('request', fn ($query) => $query->whereIn('status', [
                FinancialApprovalStatus::PENDING_TREASURY->value,
                FinancialApprovalStatus::PENDING_MANAGER->value,
            ]))
            ->exists();
    }

    public function financialReceipts(): HasMany
    {
        return $this->hasMany(FinancialReceipt::class, 'source_id')
            ->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION);
    }

    public function financialSourceType(): string
    {
        return FinancialReceipt::SOURCE_PAYROLL_COLLECTION;
    }

    public function isManaged(): bool
    {
        return (int) ($this->metadata[self::FLOW_KEY] ?? 0) === self::WORKFLOW_VERSION;
    }

    public function isCollection(): bool
    {
        return $this->operation_type === 'collection';
    }

    public function isPayroll(): bool
    {
        return $this->operation_type !== 'collection';
    }

    public function hasFinancialImpact(bool $useLoadedRelations = false): bool
    {
        if (! $this->exists) {
            return false;
        }

        if ($this->isCollection()) {
            return ($useLoadedRelations && $this->relationLoaded('financialReceipts')
                ? $this->financialReceipts->isNotEmpty()
                : $this->financialReceipts()->exists())
                || ! empty($this->metadata['linked_payroll_deductions']);
        }

        return ($useLoadedRelations && $this->relationLoaded('payments') ? $this->payments->isNotEmpty() : $this->payments()->exists())
            || ! empty($this->metadata['linked_collection_deductions'])
            || ! empty($this->metadata['disbursement_requests'])
            || ! empty($this->metadata['pending_bank_transfers']);
    }
}
