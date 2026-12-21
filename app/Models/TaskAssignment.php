<?php

namespace App\Models;

use App\Enums\TaskStatus;
use App\Observers\TaskAssignmentObserver;
use App\Services\Authorization\AuthorizationRequestCache;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[ObservedBy([TaskAssignmentObserver::class])]
class TaskAssignment extends Model
{
    use HasFactory, HasHijriDates;

    private static int $renewalGuardBypassDepth = 0;

    public function getHijriDateFieldNames(): array
    {
        return [
            'assignment_date',
            'from_date',
            'to_date',
        ];
    }

    protected $fillable = [
        'transaction_number',
        'assignment_date',
        'employee_id',
        'from_date',
        'to_date',
        'is_completed',
        'total_weight',
        'total_score',
        'overall_percentage',
        'notes',
        'created_by',
        'metadata',
    ];

    protected $attributes = [
        'is_completed' => false,
        'total_weight' => 0.00,
        'total_score' => 0.00,
        'overall_percentage' => 0.00,
    ];

    protected static function booted(): void
    {
        static::saving(function (TaskAssignment $assignment) {
            $assignment->total_weight = (float) ($assignment->total_weight ?? 0);
            $assignment->total_score = (float) ($assignment->total_score ?? 0);
            $assignment->overall_percentage = (float) ($assignment->overall_percentage ?? 0);
        });
    }

    protected $casts = [
        'assignment_date' => 'date',
        'from_date' => 'date',
        'to_date' => 'date',
        'is_completed' => 'boolean',
        'total_weight' => 'decimal:2',
        'total_score' => 'decimal:2',
        'overall_percentage' => 'decimal:2',
        'metadata' => 'array',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TaskAssignmentItem::class);
    }

    public static function withoutRenewalGuard(callable $callback): mixed
    {
        self::$renewalGuardBypassDepth++;

        try {
            return $callback();
        } finally {
            self::$renewalGuardBypassDepth = max(0, self::$renewalGuardBypassDepth - 1);
        }
    }

    public static function isRenewalGuardBypassed(): bool
    {
        return self::$renewalGuardBypassDepth > 0;
    }

    public function isDocumentRenewal(): bool
    {
        $meta = is_array($this->metadata) ? $this->metadata : [];
        if (($meta['source'] ?? null) === 'document_renewal' || ! empty($meta['renewal_request_id'])) {
            return true;
        }

        if (! $this->exists) {
            return false;
        }

        if ($this->relationLoaded('items')) {
            return $this->items->contains(fn (TaskAssignmentItem $item): bool => $item->renewal_request_id !== null);
        }

        if (! app(AuthorizationRequestCache::class)->hasColumn('task_assignment_items', 'renewal_request_id')) {
            return false;
        }

        return $this->items()->whereNotNull('renewal_request_id')->exists();
    }

    public function recalculateTotals(): void
    {
        $this->loadMissing('items');

        $totalWeight = (float) $this->items->sum('weight');
        $eligibleItems = $this->items->filter(fn (TaskAssignmentItem $item) => $item->isEligibleForQuality());
        $eligibleWeight = (float) $eligibleItems->sum('weight');
        $totalScore = (float) $eligibleItems->sum('score');
        $overallPercentage = $eligibleWeight > 0 ? round(($totalScore / $eligibleWeight) * 100, 2) : 0.00;

        $this->updateQuietly([
            'total_weight' => $totalWeight,
            'total_score' => $totalScore,
            'overall_percentage' => $overallPercentage,
            'is_completed' => $this->items->isNotEmpty() && $this->items->every(fn ($item) => $item->status === TaskStatus::COMPLETED),
        ]);
    }
}
