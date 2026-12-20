<?php

namespace App\Models;

use App\Contracts\HasAuthorizationCompany;
use App\Enums\ViolationTransactionType;
use App\Services\Violations\ViolationTransactionService;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ViolationTransaction extends Model implements HasAuthorizationCompany
{
    use HasFactory, HasHijriDates;

    public function getHijriDateFieldNames(): array
    {
        return [
            'transaction_date',
        ];
    }

    protected $fillable = [
        'voucher_number',
        'transaction_date',
        'company_id',
        'violation_id',
        'transaction_type',
        'amount',
        'description',
        'executed_by',
        'balance_after',
        'metadata',
        'link_type',
    ];

    public function getLinkTypeAttribute(): string
    {
        return $this->metadata['link_type'] ?? 'single';
    }

    public function setLinkTypeAttribute(?string $value): void
    {
        $meta = $this->metadata ?? [];
        $meta['link_type'] = $value ?? 'single';
        $this->metadata = $meta;
    }

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'transaction_type' => ViolationTransactionType::class,
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Prevent deletion of violation treasury transactions
        static::deleting(fn () => false);

        static::creating(function (ViolationTransaction $transaction) {
            // Auto generate voucher number
            if (empty($transaction->voucher_number)) {
                $transaction->voucher_number = ViolationTransactionService::generateVoucherNumber($transaction->company_id);
            }

            // Validate multiple-violation amount against locked DB rows before insert
            ViolationTransactionService::validateMultipleSettlementAmount($transaction, false);

            // Calculate running balance
            if (empty($transaction->balance_after) || (float) $transaction->balance_after === 0.0) {
                $transaction->balance_after = ViolationTransactionService::calculateBalanceAfter($transaction);
            }
        });

        static::created(function (ViolationTransaction $transaction) {
            // Settle linked violation(s) once after the outgoing transaction is persisted
            ViolationTransactionService::settleLinkedViolations($transaction);
        });

        static::updating(function (ViolationTransaction $transaction) {
            // Validate multiple-violation amount against locked DB rows before update
            ViolationTransactionService::validateMultipleSettlementAmount($transaction, true);
        });

        static::updated(function (ViolationTransaction $transaction) {
            // Reverse old financial effects, apply new settlement, and recalculate balances
            ViolationTransactionService::syncUpdatedTransaction($transaction);
        });
    }

    /**
     * Settle linked violation(s) on transaction.
     */
    public function settleViolations(): void
    {
        ViolationTransactionService::settleLinkedViolations($this);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function violation(): BelongsTo
    {
        return $this->belongsTo(Violation::class);
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    public function authorizationCompanyId(bool $fresh = false): ?int
    {
        $attrs = $this->getAttributes();
        $needsReload = $this->exists && (
            $fresh
            || ! array_key_exists('company_id', $attrs)
            || ! array_key_exists('violation_id', $attrs)
        );

        $source = $needsReload
            ? static::query()->select(['id', 'company_id', 'violation_id'])->find($this->getKey())
            : $this;

        if (! $source) {
            return null;
        }

        $ownCompanyId = is_numeric($source->company_id) ? (int) $source->company_id : null;
        $parentCompanyId = null;

        if ($source->violation_id) {
            $violation = (! $fresh && $source->relationLoaded('violation'))
                ? $source->getRelation('violation')
                : Violation::query()->select(['id', 'company_id'])->find($source->violation_id);

            if (! $violation) {
                return null;
            }

            $parentCompanyId = is_numeric($violation->company_id) ? (int) $violation->company_id : null;
        }

        if ($ownCompanyId !== null && $parentCompanyId !== null && $ownCompanyId !== $parentCompanyId) {
            return null;
        }

        $resolved = $parentCompanyId ?? $ownCompanyId;

        return $resolved !== null && $resolved > 0 ? $resolved : null;
    }
}
