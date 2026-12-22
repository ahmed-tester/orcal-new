<?php

namespace App\Models;

use App\Services\CodeGeneratorService;
use App\Services\CompanyFormService;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class UnifiedDeficiencyTask extends Model
{
    use HasFactory, HasHijriDates;

    public const TYPE_DOCUMENT_RENEWAL = 'document_renewal';

    public const RENEWAL_WORKFLOW_V1 = 1;

    public const RENEWAL_WORKFLOW_V2 = 2;

    public const RENEWAL_STATUS_AVAILABLE = 'available';

    public const RENEWAL_STATUS_CLAIMED = 'claimed';

    public const RENEWAL_STATUS_PENDING_TREASURY = 'pending_treasury';

    public const RENEWAL_STATUS_PENDING_MANAGER = 'pending_manager';

    public const RENEWAL_STATUS_RETURNED = 'returned';

    public const RENEWAL_STATUS_COMPLETED = 'completed';

    public const RENEWAL_STATUS_CANCELLED = 'cancelled';

    public function getHijriDateFieldNames(): array
    {
        return [
            'due_date',
        ];
    }

    protected $fillable = [
        'company_id',
        'taskable_type',
        'taskable_id',
        'service_transaction_id',
        'task_key',
        'task_code',
        'deficiency_type',
        'title',
        'description',
        'responsible_employee_id',
        'assigned_by_user_id',
        'status',
        'due_date',
        'resolved_at',
        'resolved_by_user_id',
        'resolution_notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'resolved_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (UnifiedDeficiencyTask $task) {
            if (empty($task->taskable_type) && ! empty($task->service_transaction_id)) {
                $task->taskable_type = ServiceTransaction::class;
                $task->taskable_id = $task->service_transaction_id;
            } elseif (! empty($task->taskable_type) && $task->taskable_type === ServiceTransaction::class && empty($task->service_transaction_id)) {
                $task->service_transaction_id = $task->taskable_id;
            }

            if (empty($task->task_code)) {
                $effectiveCompanyId = $task->company_id ?: CompanyFormService::getDefaultCompanyId();
                $reservedCodes = static::deletedTaskCodesForCompany($effectiveCompanyId ? (int) $effectiveCompanyId : null);

                $task->task_code = CodeGeneratorService::generate(
                    modelClass: static::class,
                    column: 'task_code',
                    prefix: 'TSK',
                    companyId: $task->company_id,
                    reservedCodes: $reservedCodes,
                );
            }

            if (empty($task->status)) {
                $task->status = $task->deficiency_type === self::TYPE_DOCUMENT_RENEWAL
                    ? self::RENEWAL_STATUS_AVAILABLE
                    : 'open';
            }

            if (empty($task->due_date) && $task->deficiency_type !== self::TYPE_DOCUMENT_RENEWAL) {
                $task->due_date = now()->addDays(2)->toDateString();
            }
        });
    }

    public function isDocumentRenewal(): bool
    {
        return $this->deficiency_type === self::TYPE_DOCUMENT_RENEWAL;
    }

    public function renewalWorkflowVersion(): int
    {
        $version = (int) ($this->metadata['workflow_version'] ?? self::RENEWAL_WORKFLOW_V1);

        return $version >= self::RENEWAL_WORKFLOW_V2 ? self::RENEWAL_WORKFLOW_V2 : self::RENEWAL_WORKFLOW_V1;
    }

    public function isRenewalV2(): bool
    {
        return $this->isDocumentRenewal() && $this->renewalWorkflowVersion() >= self::RENEWAL_WORKFLOW_V2;
    }

    public function taskAssignmentItem(): HasOne
    {
        return $this->hasOne(TaskAssignmentItem::class, 'renewal_request_id');
    }

    public function taskable(): MorphTo
    {
        return $this->morphTo();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(ServiceTransaction::class, 'service_transaction_id');
    }

    public function responsibleEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'responsible_employee_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', 'open');
    }

    public function scopeResolved(Builder $query): Builder
    {
        return $query->where('status', 'resolved');
    }

    public function scopeDocumentRenewals(Builder $query): Builder
    {
        return $query->where('deficiency_type', self::TYPE_DOCUMENT_RENEWAL);
    }

    public function scopeExcludingDocumentRenewals(Builder $query): Builder
    {
        return $query->where('deficiency_type', '!=', self::TYPE_DOCUMENT_RENEWAL);
    }

    /**
     * Collect task codes retired by obsolete V1 cleanup audit logs so sequential
     * task codes are never reused after hard deletion.
     *
     * @return array<int, string>
     */
    private static function deletedTaskCodesForCompany(?int $companyId): array
    {
        return UnifiedAuditLog::query()
            ->where('action_type', 'document_renewal_obsolete_v1_deleted')
            ->when(
                $companyId !== null && $companyId > 0,
                fn ($query) => $query->where('company_id', $companyId),
            )
            ->get(['payload'])
            ->map(function (UnifiedAuditLog $log) use ($companyId): ?string {
                $payload = $log->payload;
                if (! is_array($payload) || empty($payload['task_code'])) {
                    return null;
                }

                $payloadCompanyId = isset($payload['company_id']) ? (int) $payload['company_id'] : null;
                if ($companyId !== null && $companyId > 0 && $payloadCompanyId !== $companyId) {
                    return null;
                }

                if (($companyId === null || $companyId <= 0) && $payloadCompanyId !== null && $payloadCompanyId > 0) {
                    return null;
                }

                return (string) $payload['task_code'];
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
