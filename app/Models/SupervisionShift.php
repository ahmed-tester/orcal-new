<?php

namespace App\Models;

use App\Observers\SupervisionShiftObserver;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

#[ObservedBy([SupervisionShiftObserver::class])]
class SupervisionShift extends Model
{
    use HasFactory, HasHijriDates;

    public const SCHEDULE_DAILY = 'daily';

    public const SCHEDULE_WEEKLY = 'weekly';

    public const SCHEDULE_MONTHLY = 'monthly';

    /** @var list<string> */
    public const SCHEDULE_TYPES = [
        self::SCHEDULE_DAILY,
        self::SCHEDULE_WEEKLY,
        self::SCHEDULE_MONTHLY,
    ];

    public function getHijriDateFieldNames(): array
    {
        return [
            'start_date',
            'end_date',
        ];
    }

    protected $table = 'supervision_shifts';

    protected $fillable = [
        'type',
        'schedule_type',
        'company_id',
        'supervisor_id',
        'task_id',
        'title',
        'tasks',
        'assigned_employees',
        'schedule_assignments',
        'start_date',
        'end_date',
        'start_time',
        'end_time',
        'status',
        'notes',
        'created_by',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'assigned_employees' => 'array',
            'schedule_assignments' => 'array',
            'start_date' => 'date',
            'end_date' => 'date',
            'metadata' => 'array',
        ];
    }

    protected $attributes = [
        'type' => 'supervision',
        'status' => 'active',
    ];

    public function scopeRotationSchedules(Builder $query): Builder
    {
        return $query
            ->whereIn($this->qualifyColumn('schedule_type'), self::SCHEDULE_TYPES)
            ->where($this->qualifyColumn('type'), 'shift')
            ->whereNull($this->qualifyColumn('company_id'))
            ->whereNull($this->qualifyColumn('task_id'));
    }

    public function scopeLegacyRecords(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('schedule_type'));
    }

    public function isRotationSchedule(): bool
    {
        return is_string($this->schedule_type)
            && in_array($this->schedule_type, self::SCHEDULE_TYPES, true);
    }

    public function isValidRotationSchedule(): bool
    {
        return $this->isRotationSchedule()
            && $this->type === 'shift'
            && $this->company_id === null
            && $this->task_id === null;
    }

    public function isLegacyRecord(): bool
    {
        return $this->schedule_type === null;
    }

    public function scheduleVersionToken(): string
    {
        return hash('sha256', json_encode([
            'id' => $this->getKey(),
            'type' => $this->type,
            'schedule_type' => $this->schedule_type,
            'supervisor_id' => $this->supervisor_id ? (int) $this->supervisor_id : null,
            'title' => $this->title,
            'tasks' => $this->tasks,
            'assigned_employees' => array_values(array_map('intval', (array) ($this->assigned_employees ?? []))),
            'schedule_assignments' => $this->schedule_assignments ?? [],
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'start_time' => $this->start_time ? substr((string) $this->start_time, 0, 5) : null,
            'end_time' => $this->end_time ? substr((string) $this->end_time, 0, 5) : null,
            'status' => $this->status,
            'notes' => $this->notes,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'supervisor_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the team members (assigned employees) collection.
     */
    public function getAssignedEmployeesModelsAttribute(): Collection
    {
        if (empty($this->assigned_employees) || ! is_array($this->assigned_employees)) {
            return collect();
        }

        return Employee::whereIn('id', $this->assigned_employees)->with('user', 'jobTitle', 'department')->get();
    }

    public function isSupervision(): bool
    {
        return $this->type === 'supervision';
    }

    public function isShift(): bool
    {
        return $this->type === 'shift';
    }
}
