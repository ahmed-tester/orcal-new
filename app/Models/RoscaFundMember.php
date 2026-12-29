<?php

namespace App\Models;

use App\Enums\RoscaInstallmentType;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaFundService;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class RoscaFundMember extends Model
{
    use HasFactory, HasHijriDates;

    public function getHijriDateFieldNames(): array
    {
        return [
            'payout_month',
            'payout_date',
        ];
    }

    protected $fillable = [
        'rosca_fund_id',
        'member_type',
        'employee_id',
        'full_name',
        'national_id',
        'phone',
        'address',
        'turn_order',
        'payout_month',
        'installments_count',
        'monthly_installment',
        'total_final_amount',
        'paid_amount',
        'remaining_amount',
        'has_received_payout',
        'payout_date',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'turn_order' => 'integer',
            'installments_count' => 'integer',
            'monthly_installment' => 'decimal:2',
            'total_final_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'remaining_amount' => 'decimal:2',
            'payout_month' => 'date',
            'payout_date' => 'date',
            'payout_amount' => 'decimal:2',
            'has_received_payout' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (RoscaFundMember $member) {
            if (! RoscaFundService::isInternalWrite()) {
                if ($member->status === 'dropped') {
                    throw ValidationException::withMessages([
                        'status' => __('funds.rosca_fund_members.validation.dropped_status_disabled'),
                    ]);
                }

                if ($member->has_received_payout || $member->payout_date !== null || $member->payout_amount !== null) {
                    throw ValidationException::withMessages([
                        'has_received_payout' => __('funds.rosca_fund_members.validation.payout_requires_confirmation_action'),
                    ]);
                }

                if (RoscaFundCalculator::toCents($member->paid_amount ?? 0) > 0) {
                    throw ValidationException::withMessages([
                        'paid_amount' => __('funds.rosca_fund_members.validation.paid_amount_from_vouchers_only'),
                    ]);
                }
            }

            if ($member->member_type === 'employee' && $member->employee_id) {
                $employee = Employee::find($member->employee_id);
                if ($employee) {
                    $member->full_name = $member->full_name ?: ($employee->user?->name ?? $employee->id);
                    $member->phone = $member->phone ?: ($employee->user?->phone ?? $employee->phone);
                    $member->national_id = $member->national_id ?: ($employee->details?->national_id ?? $employee->saudiDetail?->national_id);
                }
            }

            if ($member->roscaFund) {
                if (empty($member->installments_count)) {
                    $member->installments_count = $member->roscaFund->members_count;
                }
                if ($member->roscaFund->installment_type === RoscaInstallmentType::FIXED) {
                    $member->monthly_installment = $member->roscaFund->monthly_installment;
                } elseif (empty($member->monthly_installment)) {
                    $member->monthly_installment = $member->roscaFund->monthly_installment;
                }
                if (empty($member->payout_month) && $member->roscaFund->start_date) {
                    $member->payout_month = RoscaFund::calculatePayoutMonth(
                        $member->roscaFund->start_date,
                        max(1, (int) ($member->turn_order ?: 1))
                    );
                }
            }

            if (! RoscaFundService::isInternalWrite() && RoscaFundCalculator::toCents($member->monthly_installment ?? 0) <= 0) {
                throw ValidationException::withMessages([
                    'monthly_installment' => __('funds.rosca_fund_members.validation.monthly_installment_positive'),
                ]);
            }
        });

        static::updating(function (RoscaFundMember $member) {
            if (RoscaFundService::isInternalWrite()) {
                return;
            }

            if ($member->isDirty('rosca_fund_id')) {
                throw ValidationException::withMessages([
                    'rosca_fund_id' => __('funds.rosca_fund_members.validation.fund_immutable'),
                ]);
            }

            if ($member->isDirty('paid_amount')) {
                throw ValidationException::withMessages([
                    'paid_amount' => __('funds.rosca_fund_members.validation.paid_amount_from_vouchers_only'),
                ]);
            }

            if ($member->isDirty('status') && $member->status === 'dropped' && $member->getOriginal('status') !== 'dropped') {
                throw ValidationException::withMessages([
                    'status' => __('funds.rosca_fund_members.validation.dropped_status_disabled'),
                ]);
            }

            if ($member->isDirty('has_received_payout') || $member->isDirty('payout_date') || $member->isDirty('payout_amount')) {
                throw ValidationException::withMessages([
                    'has_received_payout' => __('funds.rosca_fund_members.validation.payout_requires_confirmation_action'),
                ]);
            }

            if ($member->roscaFund?->installment_type === RoscaInstallmentType::FIXED) {
                $member->monthly_installment = $member->roscaFund->monthly_installment;
            }

            $newTotalCents = RoscaFundCalculator::obligationCents(
                max(1, (int) $member->installments_count),
                RoscaFundCalculator::toCents($member->monthly_installment)
            );
            $actualPaidCents = RoscaFundCalculator::toCents(
                RoscaFundPayment::query()->where('rosca_fund_member_id', $member->id)->sum('paid_amount')
            );

            if ($newTotalCents < $actualPaidCents) {
                throw ValidationException::withMessages([
                    'monthly_installment' => __('funds.rosca_funds.validation.member_obligation_below_paid', [
                        'member' => $member->full_name,
                        'obligation' => number_format(RoscaFundCalculator::fromCents($newTotalCents), 2),
                        'paid' => number_format(RoscaFundCalculator::fromCents($actualPaidCents), 2),
                    ]),
                ]);
            }
        });

        static::saving(function (RoscaFundMember $member) {
            static::calculateMemberTotals($member);
        });

        static::saved(function (RoscaFundMember $member) {
            if (! RoscaFundService::isInternalWrite() && $member->roscaFund?->installment_type === RoscaInstallmentType::VARIABLE) {
                RoscaFundService::syncVariableFundPool($member->roscaFund);
            }
        });

        static::deleting(function (RoscaFundMember $member) {
            if (RoscaFundService::isInternalWrite()) {
                return;
            }

            if ($member->has_received_payout || $member->payout_amount !== null) {
                throw ValidationException::withMessages([
                    'delete' => __('funds.rosca_fund_members.validation.cannot_delete_with_payout', [
                        'member' => $member->full_name,
                    ]),
                ]);
            }

            if ($member->payments()->exists()) {
                throw ValidationException::withMessages([
                    'delete' => __('funds.rosca_fund_members.validation.cannot_delete_with_payments', [
                        'member' => $member->full_name,
                    ]),
                ]);
            }
        });

        static::deleted(function (RoscaFundMember $member) {
            if (! RoscaFundService::isInternalWrite() && $member->roscaFund?->installment_type === RoscaInstallmentType::VARIABLE) {
                RoscaFundService::syncVariableFundPool($member->roscaFund);
            }
        });
    }

    public static function calculateMemberTotals(RoscaFundMember $member): void
    {
        $member->installments_count = max(1, (int) ($member->installments_count ?: 1));
        $monthlyCents = RoscaFundCalculator::toCents($member->monthly_installment ?? 0);
        $paidCents = RoscaFundCalculator::toCents($member->paid_amount ?? 0);

        $totalCents = RoscaFundCalculator::obligationCents($member->installments_count, $monthlyCents);

        $member->monthly_installment = RoscaFundCalculator::fromCents($monthlyCents);
        $member->paid_amount = RoscaFundCalculator::fromCents($paidCents);
        $member->total_final_amount = RoscaFundCalculator::fromCents($totalCents);
        $member->remaining_amount = RoscaFundCalculator::fromCents(max(0, $totalCents - $paidCents));
    }

    public function roscaFund(): BelongsTo
    {
        return $this->belongsTo(RoscaFund::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(RoscaFundPayment::class);
    }
}
