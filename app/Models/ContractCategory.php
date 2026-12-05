<?php

namespace App\Models;

use App\Services\Offers\ContractCategoryService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContractCategory extends Model
{
    use HasFactory;

    public const PROTECTED_QUOTATION_CODE = 'QUOTATION';

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'default_template',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $category): void {
            ContractCategoryService::assertUpdateCompatible($category);
        });

        static::deleting(function (self $category): void {
            ContractCategoryService::assertDeletable($category);
        });
    }

    public function isProtectedQuotation(): bool
    {
        return strtoupper((string) $this->code) === self::PROTECTED_QUOTATION_CODE;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }
}
