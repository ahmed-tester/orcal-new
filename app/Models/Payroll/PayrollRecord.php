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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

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

    /** @var array<int, true> */
    private static array $uncommittedDeletedNumbersCompanies = [];

    // Direct creation (including imports) must hold the company lock through
    // the creating observer and the INSERT, just like the payroll sheet.
    protected function performInsert(Builder $query)
    {
        return $this->getConnection()->transaction(function () use ($query) {
            $companyId = $this->company_id ?: $this->employee?->company_id;
            if ($companyId) {
                $this->getConnection()->table('companies')->where('id', $companyId)->lockForUpdate()->firstOrFail();
            }

            return parent::performInsert($query);
        });
    }

    /**
     * Load retired payroll record numbers for a company once per request/process
     * so sequential code generation never reuses a deleted record number.
     *
     * When an uncommitted deletion exists in the current transaction (including
     * nested transactions / RefreshDatabase tests), reads live from unified_audit_logs
     * without mutating the static cache so a rollback can never pollute cached codes.
     *
     * @return list<string>
     */
    public static function deletedRecordNumbersForCompany(?int $companyId): array
    {
        $cacheKey = ($companyId !== null && $companyId > 0) ? $companyId : 0;
        $hasUncommitted = isset(self::$uncommittedDeletedNumbersCompanies[$cacheKey]);

        if (! $hasUncommitted && array_key_exists($cacheKey, self::$deletedRecordNumbersCache)) {
            return self::$deletedRecordNumbersCache[$cacheKey];
        }

        $numbers = self::queryDeletedRecordNumbers($cacheKey);

        if ($hasUncommitted) {
            if (DB::transactionLevel() === 0) {
                unset(self::$uncommittedDeletedNumbersCompanies[$cacheKey]);
                self::$deletedRecordNumbersCache[$cacheKey] = $numbers;
            }

            return $numbers;
        }

        return self::$deletedRecordNumbersCache[$cacheKey] = $numbers;
    }

    /**
     * Live check against unified_audit_logs for a candidate record number so concurrent
     * deletions committed on another DB connection can never cause code reuse even when
     * the per-request static cache was populated earlier.
     */
    public static function isDeletedRecordNumberLive(?int $companyId, string $recordNumber): bool
    {
        $recordNumber = trim($recordNumber);
        if ($recordNumber === '') {
            return false;
        }

        $cacheKey = ($companyId !== null && $companyId > 0) ? $companyId : 0;

        return UnifiedAuditLog::query()
            ->whereIn('action_type', [
                'payroll_collection_record_deleted',
                'payroll_record_deleted_permanently',
            ])
            ->when(
                $cacheKey > 0,
                fn ($query) => $query->where('company_id', $cacheKey),
            )
            ->where('payload->record_number', $recordNumber)
            ->sharedLock()
            ->get(['payload'])
            ->contains(function (UnifiedAuditLog $log) use ($cacheKey, $recordNumber): bool {
                $payload = $log->payload;
                if (! is_array($payload) || (string) ($payload['record_number'] ?? '') !== $recordNumber) {
                    return false;
                }

                $payloadCompanyId = isset($payload['company_id']) ? (int) $payload['company_id'] : null;
                if ($cacheKey > 0) {
                    return $payloadCompanyId === $cacheKey;
                }

                return $payloadCompanyId === null || $payloadCompanyId <= 0;
            });
    }

    /**
     * Read retired record numbers directly from unified_audit_logs without mutating
     * the request-scoped static cache (safe inside uncommitted transactions).
     *
     * @return list<string>
     */
    public static function freshDeletedRecordNumbersForCompany(?int $companyId): array
    {
        $cacheKey = ($companyId !== null && $companyId > 0) ? $companyId : 0;

        return self::queryDeletedRecordNumbers($cacheKey);
    }

    public static function markUncommittedDeletedRecordNumber(?int $companyId): void
    {
        $cacheKey = ($companyId !== null && $companyId > 0) ? $companyId : 0;
        self::$uncommittedDeletedNumbersCompanies[$cacheKey] = true;
    }

    public static function rememberDeletedRecordNumber(?int $companyId, string $recordNumber): void
    {
        $cacheKey = ($companyId !== null && $companyId > 0) ? $companyId : 0;
        unset(self::$uncommittedDeletedNumbersCompanies[$cacheKey]);

        $recordNumber = trim($recordNumber);
        if ($recordNumber === '') {
            return;
        }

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
            self::$uncommittedDeletedNumbersCompanies = [];

            return;
        }

        $cacheKey = $companyId > 0 ? $companyId : 0;
        unset(
            self::$deletedRecordNumbersCache[$cacheKey],
            self::$uncommittedDeletedNumbersCompanies[$cacheKey],
        );
    }

    /**
     * @return list<string>
     */
    private static function queryDeletedRecordNumbers(int $cacheKey): array
    {
        return UnifiedAuditLog::query()
            ->whereIn('action_type', [
                'payroll_collection_record_deleted',
                'payroll_record_deleted_permanently',
            ])
            ->when(
                $cacheKey > 0,
                fn ($query) => $query->where('company_id', $cacheKey),
            )
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->sharedLock())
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
                || ($useLoadedRelations && $this->relationLoaded('payments')
                    ? $this->payments->isNotEmpty()
                    : $this->payments()->exists())
                || ! empty($this->metadata['linked_payroll_deductions'])
                || ! empty($this->metadata['salary_deduction_allocations']);
        }

        return ($useLoadedRelations && $this->relationLoaded('payments') ? $this->payments->isNotEmpty() : $this->payments()->exists())
            || ! empty($this->metadata['linked_collection_deductions'])
            || ! empty($this->metadata['disbursement_requests'])
            || ! empty($this->metadata['pending_bank_transfers']);
    }
}
