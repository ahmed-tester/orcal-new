<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class ViolationType extends Model
{
    use HasFactory;

    protected $fillable = [
        'violation_category_id',
        'name',
        'name_en',
        'description',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (ViolationType $type): void {
            if ($type->isDirty('violation_category_id') && $type->violations()->exists()) {
                throw ValidationException::withMessages([
                    'violation_category_id' => __('violations.quick_actions.type_category_in_use'),
                ]);
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ViolationCategory::class, 'violation_category_id');
    }

    public function violations(): HasMany
    {
        return $this->hasMany(Violation::class);
    }
}
