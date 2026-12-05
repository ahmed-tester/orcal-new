<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'invoice_id',
        'service_id',
        'item_name',
        'quantity',
        'unit_price',
        'subtotal',
        'tax_rate',
        'tax_amount',
        'total_amount',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (InvoiceItem $item) {
            $item->quantity = (float) ($item->quantity ?: 1);
            $item->unit_price = (float) ($item->unit_price ?? 0);
            $item->tax_rate = (float) ($item->tax_rate ?? 0);
            $item->fill(static::calculateAmounts($item->quantity, $item->unit_price, $item->tax_rate));
        });
    }

    /** @return array{subtotal: float, tax_amount: float, total_amount: float} */
    public static function calculateAmounts(float $quantity, float $unitPrice, float $taxRate): array
    {
        $subtotal = round(round($quantity, 2) * round($unitPrice, 2), 2);
        $taxAmount = round($subtotal * (round($taxRate, 2) / 100), 2);

        return [
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'total_amount' => round($subtotal + $taxAmount, 2),
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
