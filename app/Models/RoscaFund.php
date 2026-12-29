<?php

namespace App\Models;

use App\Enums\RoscaAllocationMethod;
use App\Enums\RoscaInstallmentType;
use App\Services\CodeGeneratorService;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaFundService;
use App\Traits\HasHijriDates;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class RoscaFund extends Model
{
    use HasFactory, HasHijriDates;

    public function getHijriDateFieldNames(): array
    {
        return [
            'start_date',
            'end_date',
        ];
    }

    protected $fillable = [
        // 'company_id',
        'fund_number',
        'fund_name',
        'start_date',
        'end_date',
        'members_count',
        'installment_type',
        'monthly_installment',
        'total_pool_amount',
        'allocation_method',
        'status',
        'assigned_manager_id',
        'manager_name',
        'rules_and_conditions',
        'notes',
        'metadata',
    ];

    protected $attributes = [
        'members_count' => 0,
        'monthly_installment' => 0,
        'total_pool_amount' => 0,
        'allocation_method' => RoscaAllocationMethod::CONSENSUS,
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'members_count' => 'integer',
            'installment_type' => RoscaInstallmentType::class,
            'monthly_installment' => 'decimal:2',
            'total_pool_amount' => 'decimal:2',
            'allocation_method' => RoscaAllocationMethod::class,
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (RoscaFund $fund) {
            // if (empty($fund->company_id)) {
            //     $fund->company_id = auth()->user()?->company_id ?? auth()->user()?->employee?->company_id;
            // }

            if (empty($fund->fund_number)) {
                $fund->fund_number = CodeGeneratorService::generate(
                    modelClass: static::class,
                    column: 'fund_number',
                    prefix: 'RF',
                    // companyId: $fund->company_id,
                    companyId: null,
                );
            }

            if ($fund->installment_type === RoscaInstallmentType::FIXED && RoscaFundCalculator::toCents($fund->monthly_installment) <= 0) {
                throw ValidationException::withMessages([
                    'monthly_installment' => __('funds.rosca_funds.validation.fixed_installment_positive'),
                ]);
            }

            static::calculatePool($fund);
        });

        static::updating(function (RoscaFund $fund) {
            if (! RoscaFundService::isInternalWrite()) {
                if ($fund->isDirty('installment_type') || $fund->isDirty('monthly_installment')) {
                    throw ValidationException::withMessages([
                        'installment_type' => __('funds.rosca_funds.validation.change_type_requires_service'),
                    ]);
                }

                if ($fund->isDirty('start_date') && static::hasStartDateChanged($fund) && $fund->members()->exists()) {
                    throw ValidationException::withMessages([
                        'start_date' => __('funds.rosca_funds.validation.start_date_locked_with_members'),
                    ]);
                }
            }

            static::calculatePool($fund);
        });

        static::deleting(function (RoscaFund $fund) {
            if (RoscaFundService::isInternalWrite()) {
                return;
            }

            $hasPayments = RoscaFundPayment::query()
                ->where(function ($q) use ($fund): void {
                    $q->where('rosca_fund_id', $fund->id)
                        ->orWhereIn('rosca_fund_member_id', function ($sub) use ($fund): void {
                            $sub->select('id')->from('rosca_fund_members')->where('rosca_fund_id', $fund->id);
                        });
                })
                ->exists();
            $hasPayouts = $fund->members()
                ->where(fn ($q) => $q->where('has_received_payout', true)->orWhereNotNull('payout_amount'))
                ->exists();

            if ($hasPayments || $hasPayouts) {
                throw ValidationException::withMessages([
                    'delete' => __('funds.rosca_funds.validation.cannot_delete_with_transactions', [
                        'fund' => $fund->fund_name,
                    ]),
                ]);
            }
        });
    }

    public static function calculatePool(RoscaFund $fund): void
    {
        $count = (int) ($fund->members_count ?? 0);

        if ($fund->installment_type === RoscaInstallmentType::VARIABLE) {
            $fund->monthly_installment = 0.00;
            $fund->total_pool_amount = $fund->exists
                ? RoscaFundCalculator::fromCents(
                    RoscaFundCalculator::toCents($fund->members()->sum('monthly_installment'))
                )
                : 0.00;
        } else {
            $monthlyCents = RoscaFundCalculator::toCents($fund->monthly_installment ?? 0);
            $fund->total_pool_amount = RoscaFundCalculator::fromCents(max(0, $count) * $monthlyCents);
        }

        if ($fund->start_date && $count > 0 && (empty($fund->end_date) || ($fund->exists && ($fund->isDirty('start_date') || $fund->isDirty('members_count'))))) {
            $fund->end_date = static::calculateEndDate($fund->start_date, $count);
        }

        if ($fund->assigned_manager_id) {
            $manager = User::find($fund->assigned_manager_id);
            $fund->manager_name = $manager?->name;
        } else {
            $fund->manager_name = null;
        }
    }

    public static function calculateEndDate(mixed $startDate, int $monthsCount): string
    {
        return Carbon::parse($startDate)
            ->startOfMonth()
            ->addMonths(max(0, $monthsCount - 1))
            ->endOfMonth()
            ->toDateString();
    }

    public static function calculatePayoutMonth(mixed $startDate, int $turnOrder): ?string
    {
        if (blank($startDate)) {
            return null;
        }

        return Carbon::parse($startDate)
            ->startOfMonth()
            ->addMonths(max(0, $turnOrder - 1))
            ->toDateString();
    }

    private static function hasStartDateChanged(RoscaFund $fund): bool
    {
        $original = $fund->getRawOriginal('start_date');
        $originalDate = $original ? Carbon::parse($original)->toDateString() : null;
        $newDate = $fund->start_date ? Carbon::parse($fund->start_date)->toDateString() : null;

        return $originalDate !== $newDate;
    }

    public function isFixed(): bool
    {
        return $this->installment_type === RoscaInstallmentType::FIXED;
    }

    public function isVariable(): bool
    {
        return $this->installment_type === RoscaInstallmentType::VARIABLE;
    }

    public function isLegacyUntyped(): bool
    {
        return $this->installment_type === null;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function assignedManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_manager_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(RoscaFundMember::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(RoscaFundPayment::class);
    }
}
