<?php

namespace App\Models;

use App\Enums\FundPaymentStatus;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaFundService;
use App\Services\Financial\Funds\RoscaPaymentHistory;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class RoscaFundPayment extends Model
{
    use HasFactory, HasHijriDates;

    public function getHijriDateFieldNames(): array
    {
        return [
            'period_month',
            'payment_date',
        ];
    }

    protected $fillable = [
        'rosca_fund_id',
        'rosca_fund_member_id',
        'period_month',
        'installment_order',
        'scheduled_amount',
        'paid_amount',
        'payment_status',
        'is_bond_closed',
        'payment_date',
        'received_by',
        'notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'period_month' => 'date',
            'payment_date' => 'date',
            'scheduled_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'installment_order' => 'integer',
            'payment_status' => FundPaymentStatus::class,
            'is_bond_closed' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (RoscaFundPayment $payment) {
            if ($payment->rosca_fund_member_id && empty($payment->rosca_fund_id)) {
                $payment->rosca_fund_id = $payment->member?->rosca_fund_id;
            }

            if ($payment->rosca_fund_member_id && $payment->rosca_fund_id) {
                $member = $payment->member;
                if ($member && (int) $member->rosca_fund_id !== (int) $payment->rosca_fund_id) {
                    throw ValidationException::withMessages([
                        'rosca_fund_member_id' => __('funds.rosca_fund_payments.validation.member_fund_mismatch'),
                    ]);
                }
            }

            if (empty($payment->received_by) && RoscaFundCalculator::toCents($payment->paid_amount ?? 0) > 0) {
                $payment->received_by = auth()->id();
            }

            if (empty($payment->scheduled_amount) && $payment->member) {
                $payment->scheduled_amount = $payment->member->monthly_installment;
            }
        });

        static::updating(function (RoscaFundPayment $payment) {
            if (RoscaFundService::isInternalWrite()) {
                return;
            }

            if ($payment->isDirty('rosca_fund_id') || $payment->isDirty('rosca_fund_member_id')) {
                throw ValidationException::withMessages([
                    'rosca_fund_member_id' => __('funds.rosca_fund_payments.validation.fund_and_member_immutable'),
                ]);
            }

            if (array_key_exists(RoscaPaymentHistory::KEY, $payment->getOriginal('metadata') ?? [])
                && ($payment->isDirty(['paid_amount', 'payment_date', 'received_by', 'period_month', 'installment_order'])
                    || ($payment->metadata[RoscaPaymentHistory::KEY] ?? null) !== ($payment->getOriginal('metadata')[RoscaPaymentHistory::KEY] ?? null))) {
                throw ValidationException::withMessages([
                    'paid_amount' => __('funds.rosca_fund_payments.validation.balance_mutation_requires_service'),
                ]);
            }

            $oldPaidCents = RoscaFundCalculator::toCents($payment->getOriginal('paid_amount'));
            $newPaidCents = RoscaFundCalculator::toCents($payment->paid_amount);
            if ($newPaidCents < $oldPaidCents) {
                throw ValidationException::withMessages([
                    'paid_amount' => __('funds.rosca_fund_payments.validation.balance_mutation_requires_service'),
                ]);
            }
        });

        static::saving(function (RoscaFundPayment $payment) {
            $payment->scheduled_amount = RoscaFundCalculator::fromCents(max(0, RoscaFundCalculator::toCents($payment->scheduled_amount ?? 0)));
            $payment->paid_amount = RoscaFundCalculator::fromCents(max(0, RoscaFundCalculator::toCents($payment->paid_amount ?? 0)));
            $payment->installment_order = max(1, (int) ($payment->installment_order ?: 1));
            static::determineStatus($payment);
        });

        static::saved(function (RoscaFundPayment $payment) {
            if (! RoscaFundService::isInternalWrite() && $payment->member) {
                RoscaFundService::reaggregateMemberPaid($payment->member);
            }
        });

        static::deleting(function (RoscaFundPayment $payment) {
            if (RoscaFundService::isInternalWrite()) {
                return;
            }

            throw ValidationException::withMessages([
                'delete' => __('funds.rosca_fund_payments.validation.balance_mutation_requires_service'),
            ]);
        });

        static::deleted(function (RoscaFundPayment $payment) {
            if (! RoscaFundService::isInternalWrite() && $payment->member) {
                RoscaFundService::reaggregateMemberPaid($payment->member);
            }
        });
    }

    public static function determineStatus(RoscaFundPayment $payment): void
    {
        $scheduled = (float) ($payment->scheduled_amount ?? 0);
        $paid = (float) ($payment->paid_amount ?? 0);

        if ($paid >= $scheduled && $scheduled > 0) {
            $payment->payment_status = FundPaymentStatus::PAID;
            if (empty($payment->payment_date)) {
                $payment->payment_date = now()->toDateString();
            }
        } elseif ($paid > 0) {
            $payment->payment_status = FundPaymentStatus::PARTIAL;
        } else {
            $payment->payment_status = FundPaymentStatus::UNPAID;
        }
    }

    public function roscaFund(): BelongsTo
    {
        return $this->belongsTo(RoscaFund::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(RoscaFundMember::class, 'rosca_fund_member_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
