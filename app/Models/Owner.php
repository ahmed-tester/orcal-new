<?php

namespace App\Models;

use App\Enums\GeneralStatus;
use App\Observers\CompanyAuthorizationCacheObserver;
use App\Services\PersonCapacityService;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[ObservedBy(CompanyAuthorizationCacheObserver::class)]
class Owner extends Model
{
    use HasFactory, HasHijriDates;

    public function getHijriDateFieldNames(): array
    {
        return [
            'birth_date',
            'employment_date',
            'termination_date',
        ];
    }

    public function save(array $options = []): bool
    {
        $needsOwnershipLock = $this->company_id !== null
            && (! $this->exists || $this->isDirty(['ownership_percentage', 'company_id', 'status']));

        if (! $needsOwnershipLock) {
            return parent::save($options);
        }

        return DB::transaction(function () use ($options): bool {
            // Lock the company row so concurrent owner saves serialize their 100% cap check
            Company::query()->whereKey($this->company_id)->lockForUpdate()->first();

            return parent::save($options);
        });
    }

    protected static function booted(): void
    {
        static::saving(function (Owner $owner) {
            if (! $owner->exists || $owner->isDirty('ownership_percentage')) {
                $rawPercentage = $owner->ownership_percentage;
                if ($rawPercentage !== null && $rawPercentage !== '') {
                    $percentage = round((float) $rawPercentage, 2);
                    if ($percentage < 0 || $percentage > 100) {
                        throw ValidationException::withMessages([
                            'ownership_percentage' => __('owners.fields.errors.ownership_percentage_range'),
                        ]);
                    }
                }
            }

            $status = $owner->status instanceof GeneralStatus
                ? $owner->status->value
                : ($owner->status ?? GeneralStatus::ACTIVE->value);

            if ($status !== GeneralStatus::ACTIVE->value || ! $owner->company_id) {
                return;
            }

            if ($owner->exists && ! $owner->isDirty(['ownership_percentage', 'company_id', 'status'])) {
                return;
            }

            $percentage = round((float) ($owner->ownership_percentage ?? 0), 2);
            if ($percentage <= 0) {
                return;
            }

            $remaining = static::getRemainingOwnershipPercentage((int) $owner->company_id, $owner->id, lockForUpdate: true);
            if ($percentage > $remaining) {
                throw ValidationException::withMessages([
                    'ownership_percentage' => __('owners.fields.errors.ownership_percentage_exceeded', [
                        'remaining' => number_format($remaining, 2),
                    ]),
                ]);
            }
        });

        static::deleted(function (Owner $owner) {
            PersonCapacityService::cleanupOrphanedUser($owner->user_id, 'owner', $owner->id);
        });
    }

    public static function getAllocatedOwnershipPercentage(?int $companyId, ?int $ignoreOwnerId = null, bool $lockForUpdate = false): float
    {
        if (! $companyId) {
            return 0.0;
        }

        return round((float) static::query()
            ->where('company_id', $companyId)
            ->where('status', GeneralStatus::ACTIVE->value)
            ->when($ignoreOwnerId, fn ($q) => $q->where('id', '!=', $ignoreOwnerId))
            ->when($lockForUpdate, fn ($q) => $q->lockForUpdate())
            ->sum('ownership_percentage'), 2);
    }

    public static function getRemainingOwnershipPercentage(?int $companyId, ?int $ignoreOwnerId = null, bool $lockForUpdate = false): float
    {
        return max(0.0, round(100.0 - static::getAllocatedOwnershipPercentage($companyId, $ignoreOwnerId, $lockForUpdate), 2));
    }

    protected $fillable = [
        'user_id',
        'company_id',
        'nationality',
        'national_id',
        'birth_date',
        'employment_date',
        'termination_date',
        'image',
        'address',
        'ownership_percentage',
        'status',
        'metadata',
        'name_en',
        'monthly_deduction_percentage',
        'owner_advances',
        'debts',
        'other_amount',
        'basic_salary',
        'other_financials',
    ];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'employment_date' => 'date',
            'termination_date' => 'date',
            'ownership_percentage' => 'decimal:2',
            'status' => GeneralStatus::class,
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function getNameAttribute(): string
    {
        return $this->user?->name ?? "مالك #{$this->id}";
    }

    public function getPhoneAttribute(): ?string
    {
        return $this->user?->phone;
    }

    public function getIdentityNumberAttribute(): ?string
    {
        return $this->national_id;
    }

    public function getNameEnAttribute(): ?string
    {
        return $this->metadata['name_en'] ?? null;
    }

    public function setNameEnAttribute(?string $value): void
    {
        $meta = is_array($this->metadata) ? $this->metadata : [];
        if ($value !== null && trim($value) !== '') {
            $meta['name_en'] = trim($value);
        } else {
            unset($meta['name_en']);
        }
        $this->metadata = $meta;
    }

    public function getMonthlyDeductionPercentageAttribute(): ?float
    {
        return isset($this->metadata['monthly_deduction_percentage'])
            ? (float) $this->metadata['monthly_deduction_percentage']
            : null;
    }

    public function setMonthlyDeductionPercentageAttribute($value): void
    {
        $meta = $this->metadata ?? [];
        if ($value !== null && $value !== '') {
            $meta['monthly_deduction_percentage'] = (float) $value;
        } else {
            unset($meta['monthly_deduction_percentage']);
        }
        $this->metadata = $meta;
    }

    public function getOwnerAdvancesAttribute(): ?float
    {
        return isset($this->metadata['owner_advances'])
            ? (float) $this->metadata['owner_advances']
            : null;
    }

    public function setOwnerAdvancesAttribute($value): void
    {
        $meta = $this->metadata ?? [];
        if ($value !== null && $value !== '') {
            $meta['owner_advances'] = (float) $value;
        } else {
            unset($meta['owner_advances']);
        }
        $this->metadata = $meta;
    }

    public function getDebtsAttribute(): ?float
    {
        return isset($this->metadata['debts'])
            ? (float) $this->metadata['debts']
            : null;
    }

    public function setDebtsAttribute($value): void
    {
        $meta = $this->metadata ?? [];
        if ($value !== null && $value !== '') {
            $meta['debts'] = (float) $value;
        } else {
            unset($meta['debts']);
        }
        $this->metadata = $meta;
    }

    public function getOtherAmountAttribute(): ?float
    {
        $amount = $this->metadata['other_amount'] ?? null;

        return $amount === null ? null : (float) $amount;
    }

    public function setOtherAmountAttribute(mixed $value): void
    {
        $this->setFinancialAmount('other_amount', $value);
    }

    public function getBasicSalaryAttribute(): ?float
    {
        $amount = $this->metadata['basic_salary'] ?? null;

        return $amount === null ? null : (float) $amount;
    }

    public function setBasicSalaryAttribute(mixed $value): void
    {
        $this->setFinancialAmount('basic_salary', $value);
    }

    public function getOtherFinancialsAttribute(): ?string
    {
        return $this->metadata['other_financials'] ?? null;
    }

    public function setOtherFinancialsAttribute($value): void
    {
        $meta = $this->metadata ?? [];
        if ($value !== null && $value !== '') {
            $meta['other_financials'] = is_string($value) ? trim($value) : (string) $value;
        } else {
            unset($meta['other_financials']);
        }
        $this->metadata = $meta;
    }

    private function setFinancialAmount(string $key, mixed $value): void
    {
        $metadata = $this->metadata ?? [];
        if ($value === null || $value === '') {
            unset($metadata[$key]);
        } else {
            $metadata[$key] = round((float) $value, 2);
        }

        $this->metadata = $metadata;
    }
}
