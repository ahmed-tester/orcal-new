<?php

namespace App\Models;

use App\Enums\GeneralStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class InvoiceType extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'description',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'status' => GeneralStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (InvoiceType $invoiceType): void {
            if (! $invoiceType->isDirty('company_id') || $invoiceType->company_id === null) {
                return;
            }

            $companyId = $invoiceType->company_id;
            $hasIncompatibleInvoices = $invoiceType->invoices()
                ->where(fn ($query) => $query->whereNull('company_id')->orWhere('company_id', '!=', $companyId))
                ->exists();

            if ($hasIncompatibleInvoices) {
                throw ValidationException::withMessages([
                    'company_id' => __('invoices.type_actions.company_change_conflicts_with_invoices'),
                ]);
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
