<?php

namespace App\Models;

use App\Contracts\HasAuthorizationCompany;
use App\Enums\TaskStatus;
use App\Observers\TaskAssignmentItemObserver;
use App\Services\Authorization\AuthorizationRequestCache;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[ObservedBy([TaskAssignmentItemObserver::class])]
class TaskAssignmentItem extends Model implements HasAuthorizationCompany
{
    use HasFactory, HasHijriDates;

    private static int $reviewGuardBypassDepth = 0;

    public function getHijriDateFieldNames(): array
    {
        return [
            'due_date',
            'completed_at',
            'original_due_date',
        ];
    }

    protected $fillable = [
        'task_assignment_id',
        'task_id',
        'renewal_request_id',
        'company_id',
        'status',
        'requires_review',
        'weight',
        'score',
        'score_percentage',
        'due_date',
        'original_due_date',
        'completed_at',
        'submitted_at',
        'accepted_submission_at',
        'approved_at',
        'approved_by',
        'returned_count',
        'defect_return_count',
        'latest_submission_note',
        'latest_return_reason',
        'due_date_extended_at',
        'due_date_extended_by',
        'due_date_extension_reason',
        'notes',
        'metadata',
    ];

    protected $attributes = [
        'status' => TaskStatus::PENDING,
        'requires_review' => true,
        'weight' => 0.00,
        'score' => 0.00,
        'score_percentage' => 0.00,
        'returned_count' => 0,
        'defect_return_count' => 0,
    ];

    protected static function booted(): void
    {
        static::saving(function (TaskAssignmentItem $item) {
            $item->weight = (float) ($item->weight ?? 0);
            $item->score = (float) ($item->score ?? 0);
            $item->score_percentage = (float) ($item->score_percentage ?? 0);
        });
    }

    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'requires_review' => 'boolean',
            'weight' => 'decimal:2',
            'score' => 'decimal:2',
            'score_percentage' => 'decimal:2',
            'due_date' => 'date',
            'original_due_date' => 'date',
            'completed_at' => 'date',
            'submitted_at' => 'datetime',
            'accepted_submission_at' => 'datetime',
            'approved_at' => 'datetime',
            'returned_count' => 'integer',
            'defect_return_count' => 'integer',
            'due_date_extended_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public static function withoutReviewGuard(callable $callback): mixed
    {
        self::$reviewGuardBypassDepth++;

        try {
            return $callback();
        } finally {
            self::$reviewGuardBypassDepth = max(0, self::$reviewGuardBypassDepth - 1);
        }
    }

    public static function isReviewGuardBypassed(): bool
    {
        return self::$reviewGuardBypassDepth > 0;
    }

    public function isEligibleForQuality(): bool
    {
        return ! $this->requires_review || $this->status === TaskStatus::COMPLETED;
    }

    public function taskAssignment(): BelongsTo
    {
        return $this->belongsTo(TaskAssignment::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function renewalRequest(): BelongsTo
    {
        return $this->belongsTo(UnifiedDeficiencyTask::class, 'renewal_request_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isDocumentRenewal(): bool
    {
        return $this->renewal_request_id !== null;
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(TaskAssignmentItemReview::class)->orderBy('attempt_number');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function dueDateExtender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'due_date_extended_by');
    }

    public function authorizationCompanyId(bool $fresh = false): ?int
    {
        $hasRenewalColumn = app(AuthorizationRequestCache::class)->hasColumn('task_assignment_items', 'renewal_request_id');
        $attrs = $this->getAttributes();
        $needsReload = $this->exists && (
            $fresh
            || ! array_key_exists('company_id', $attrs)
            || ! array_key_exists('task_assignment_id', $attrs)
            || ($hasRenewalColumn && ! array_key_exists('renewal_request_id', $attrs))
        );

        $columns = ['id', 'company_id', 'task_assignment_id'];
        if ($hasRenewalColumn) {
            $columns[] = 'renewal_request_id';
        }

        $source = $needsReload
            ? static::query()->select($columns)->find($this->getKey())
            : $this;

        if (! $source) {
            return null;
        }

        $ownCompanyId = is_numeric($source->company_id) ? (int) $source->company_id : null;

        // Cross-company document renewal items are authoritative on the document's company_id,
        // even when the executing employee's home company differs.
        if ($source->renewal_request_id !== null && $ownCompanyId !== null && $ownCompanyId > 0) {
            return $ownCompanyId;
        }

        $parentCompanyId = null;

        if ($source->task_assignment_id) {
            $assignment = (! $fresh && $source->relationLoaded('taskAssignment'))
                ? $source->getRelation('taskAssignment')
                : TaskAssignment::query()->with('employee:id,company_id')->find($source->task_assignment_id);

            if (! $assignment) {
                return null;
            }

            $employee = (! $fresh && $assignment->relationLoaded('employee'))
                ? $assignment->getRelation('employee')
                : ($assignment->employee_id ? Employee::query()->select(['id', 'company_id'])->find($assignment->employee_id) : null);

            $parentCompanyId = ($employee && is_numeric($employee->company_id))
                ? (int) $employee->company_id
                : null;
        }

        if ($ownCompanyId !== null && $parentCompanyId !== null && $ownCompanyId !== $parentCompanyId) {
            return null;
        }

        $resolved = $parentCompanyId ?? $ownCompanyId;

        return $resolved !== null && $resolved > 0 ? $resolved : null;
    }
}
