<?php

namespace App\Models;

use App\Contracts\HasAuthorizationCompany;
use App\Enums\ViolationTransactionType;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Services\Violations\ViolationApprovalService;
use App\Services\Violations\ViolationTransactionService;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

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
        'financial_approval_request_id',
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
            $approvalRequestId = $transaction->financial_approval_request_id
                ? (int) $transaction->financial_approval_request_id
                : null;

            if (! ViolationApprovalService::isExecutingRequest($approvalRequestId)) {
                throw ValidationException::withMessages([
                    'financial_approval_request_id' => __('violations.transactions.errors.direct_creation_blocked'),
                ]);
            }

            // Auto generate voucher number
            if (empty($transaction->voucher_number)) {
                $transaction->voucher_number = ViolationTransactionService::generateVoucherNumber($transaction->company_id);
            }

            // Validate multiple-violation amount against locked DB rows before insert
            ViolationTransactionService::validateMultipleSettlementAmount($transaction, false);

            // Calculate running balance only when not explicitly supplied (0.00 is a valid balance)
            if ($transaction->balance_after === null) {
                $transaction->balance_after = ViolationTransactionService::calculateBalanceAfter($transaction);
            }
        });

        static::created(function (ViolationTransaction $transaction) {
            // Settle linked violation(s) once after the outgoing transaction is persisted
            ViolationTransactionService::settleLinkedViolations($transaction);
        });

        static::updating(function (ViolationTransaction $transaction) {
            $dirtyKeys = array_keys($transaction->getDirty());
            $allowedKeys = ['description', 'updated_at'];

            if (ViolationApprovalService::isUpdatingDescription((int) $transaction->id)) {
                $allowedKeys[] = 'metadata';
            }

            $disallowed = array_diff($dirtyKeys, $allowedKeys);
            if ($disallowed !== []) {
                throw ValidationException::withMessages([
                    'description' => __('violations.transactions.errors.only_description_editable'),
                ]);
            }

            if (in_array('metadata', $dirtyKeys, true)) {
                $oldMetaRaw = $transaction->getOriginal('metadata');
                $oldMeta = is_string($oldMetaRaw) ? (json_decode($oldMetaRaw, true) ?? []) : ($oldMetaRaw ?? []);
                $newMeta = is_array($transaction->metadata) ? $transaction->metadata : [];

                unset($oldMeta['description_audit'], $newMeta['description_audit']);
                if ($oldMeta !== $newMeta) {
                    throw ValidationException::withMessages([
                        'description' => __('violations.transactions.errors.only_description_editable'),
                    ]);
                }
            }
        });

        static::updated(function (ViolationTransaction $transaction) {
            // Description-only edits never trigger financial recalculation or re-settlement.
            if (ViolationApprovalService::isUpdatingDescription((int) $transaction->id)) {
                return;
            }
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

    public function financialApprovalRequest(): BelongsTo
    {
        return $this->belongsTo(FinancialApprovalRequest::class, 'financial_approval_request_id');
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
