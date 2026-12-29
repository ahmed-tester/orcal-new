<?php

namespace App\Services\Financial\Funds;

use App\Enums\FundGeneralStatus;
use App\Enums\FundPaymentStatus;
use App\Enums\RoscaAllocationMethod;
use App\Models\LoanFund;
use App\Models\LoanFundLoan;
use App\Models\LoanFundMember;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Services\Panel\FilterBarService;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

class FundFilterOptions
{
    public const ROSCA_MONTH_CONTEXT_FUNDS = 'funds';

    public const ROSCA_MONTH_CONTEXT_MEMBERS = 'members';

    public const ROSCA_MONTH_CONTEXT_PAYMENTS = 'payments';

    public const ROSCA_MONTH_CONTEXT_STATEMENT = 'statement';

    private const MAX_ROSCA_MONTH_OPTIONS = 120;

    /**
     * @return array<int, string>
     */
    public static function loanFunds(): array
    {
        return LoanFund::query()
            ->orderBy('fund_name')
            ->pluck('fund_name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function loanFundMembers(mixed $loanFundId = null): array
    {
        $query = LoanFundMember::query()->orderBy('full_name');
        $fundIds = FilterBarService::values($loanFundId);

        if ($fundIds !== []) {
            $query->whereIn('loan_fund_id', $fundIds);
        }

        return $query->pluck('full_name', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    public static function loanFundLoans(mixed $loanFundId = null, mixed $memberId = null): array
    {
        $query = LoanFundLoan::query()
            ->with('member:id,full_name')
            ->orderByDesc('id');

        $fundIds = FilterBarService::values($loanFundId);
        if ($fundIds !== []) {
            $query->whereIn('loan_fund_id', $fundIds);
        }

        $memberIds = FilterBarService::values($memberId);
        if ($memberIds !== []) {
            $query->whereIn('loan_fund_member_id', $memberIds);
        }

        return $query->get(['id', 'loan_number', 'loan_fund_member_id'])
            ->mapWithKeys(fn (LoanFundLoan $loan) => [
                $loan->id => trim($loan->loan_number.($loan->member?->full_name ? ' — '.$loan->member->full_name : '')),
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function roscaFunds(): array
    {
        return RoscaFund::query()
            ->orderBy('fund_name')
            ->pluck('fund_name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function roscaFundMembers(mixed $roscaFundId = null): array
    {
        $query = RoscaFundMember::query()->orderBy('full_name');
        $fundIds = FilterBarService::values($roscaFundId);

        if ($fundIds !== []) {
            $query->whereIn('rosca_fund_id', $fundIds);
        }

        return $query->pluck('full_name', 'id')->all();
    }

    /**
     * @return array<string, string>
     */
    public static function loanFundStatuses(): array
    {
        return collect(FundGeneralStatus::cases())
            ->mapWithKeys(fn (FundGeneralStatus $case) => [$case->value => $case->getLabel()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function paymentStatuses(): array
    {
        return collect(FundPaymentStatus::cases())
            ->mapWithKeys(fn (FundPaymentStatus $case) => [$case->value => $case->getLabel()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function paymentMethods(): array
    {
        return [
            'cash' => __('funds.loan_fund_member_payments.methods.cash'),
            'bank_transfer' => __('funds.loan_fund_member_payments.methods.bank_transfer'),
            'payroll_deduction' => __('funds.loan_fund_member_payments.methods.payroll_deduction'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function loanStatuses(): array
    {
        return [
            'active' => __('funds.enums.general_status.active'),
            'completed' => __('funds.enums.general_status.completed'),
            'defaulted' => __('funds.enums.general_status.defaulted'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function roscaFundStatuses(): array
    {
        return [
            'active' => __('funds.enums.general_status.active'),
            'completed' => __('funds.enums.general_status.completed'),
            'closed' => __('funds.enums.general_status.closed'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function roscaMemberStatuses(): array
    {
        return [
            'active' => __('funds.enums.general_status.active'),
            'completed' => __('funds.enums.general_status.completed'),
            'dropped' => __('funds.enums.general_status.dropped'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function roscaAllocationMethods(): array
    {
        return collect(RoscaAllocationMethod::cases())
            ->mapWithKeys(fn (RoscaAllocationMethod $case) => [$case->value => $case->getLabel()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function closureStatuses(): array
    {
        return [
            'open' => __('funds.filters.open'),
            'closed' => __('funds.filters.closed'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function payoutStatuses(): array
    {
        return [
            'received' => __('funds.filters.received'),
            'not_received' => __('funds.filters.not_received'),
        ];
    }

    public static function applyClosureFilter(Builder $query, ?string $closureStatus, string $column = 'is_closed'): void
    {
        if ($closureStatus === 'closed') {
            $query->where($column, true);
        } elseif ($closureStatus === 'open') {
            $query->where($column, false);
        }
    }

    public static function applyPayoutFilter(Builder $query, ?string $payoutStatus): void
    {
        if ($payoutStatus === 'received') {
            $query->where('has_received_payout', true);
        } elseif ($payoutStatus === 'not_received') {
            $query->where('has_received_payout', false);
        }
    }

    /**
     * Build ordered Month-Year options ("YYYY-MM" => localized "Month Year") for ROSCA filters.
     *
     * - When one or more ROSCA funds are selected, options start from the earliest
     *   selected fund's start month (falling back to created_at) and span through the
     *   end of its cycle / latest activity.
     * - When "All" (no specific fund) is selected, options span full calendar years
     *   (January through December) in chronological order.
     *
     * @return array<string, string>
     */
    public static function roscaMonths(
        mixed $roscaFundId = null,
        string $context = self::ROSCA_MONTH_CONTEXT_PAYMENTS,
    ): array {
        $fundIds = self::normalizePositiveIds($roscaFundId);

        [$start, $end] = $fundIds !== []
            ? self::resolveSelectedFundsMonthBounds($fundIds, $context)
            : self::resolveAllFundsMonthBounds($context);

        return self::buildMonthOptionsRange($start, $end);
    }

    /**
     * Keep a previously selected month only if it still exists in the newly scoped options.
     */
    public static function resolveSelectedRoscaMonth(
        ?string $selectedMonth,
        mixed $roscaFundId,
        string $context,
    ): ?string {
        $bounds = self::parseMonthBounds($selectedMonth);
        if ($bounds === null) {
            return null;
        }

        $options = self::roscaMonths($roscaFundId, $context);

        return array_key_exists($bounds['month_key'], $options) ? $bounds['month_key'] : null;
    }

    /**
     * Parse and strictly validate a "YYYY-MM" month key into calendar bounds.
     *
     * @return array{month_key: string, start: string, end: string, next_start: string}|null
     */
    public static function parseMonthBounds(?string $monthKey): ?array
    {
        if (! is_string($monthKey)) {
            return null;
        }

        $normalized = trim($monthKey);
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $normalized) !== 1) {
            return null;
        }

        $start = Carbon::createFromFormat('!Y-m', $normalized);
        if (! ($start instanceof Carbon)) {
            return null;
        }

        return [
            'month_key' => $start->format('Y-m'),
            'start' => $start->toDateString(),
            'end' => $start->copy()->endOfMonth()->toDateString(),
            'next_start' => $start->copy()->addMonth()->toDateString(),
        ];
    }

    /**
     * Apply an index-friendly half-open month range [start, next_start) to a DATE column.
     * Compatible with both MySQL DATE storage and SQLite Eloquent datetime strings.
     */
    public static function applyMonthFilter(Builder $query, mixed $monthKey, string $column): void
    {
        $ranges = [];
        foreach (FilterBarService::values($monthKey) as $value) {
            $bounds = self::parseMonthBounds(is_string($value) ? $value : (string) $value);
            if ($bounds !== null) {
                $ranges[$bounds['month_key']] = $bounds;
            }
        }

        if ($ranges === []) {
            return;
        }

        $ranges = array_values($ranges);

        if (count($ranges) === 1) {
            $query->where($column, '>=', $ranges[0]['start'])
                ->where($column, '<', $ranges[0]['next_start']);

            return;
        }

        $query->where(function (Builder $group) use ($column, $ranges): void {
            foreach ($ranges as $bounds) {
                $group->orWhere(function (Builder $range) use ($column, $bounds): void {
                    $range->where($column, '>=', $bounds['start'])
                        ->where($column, '<', $bounds['next_start']);
                });
            }
        });
    }

    /**
     * Format a localized Month + Year label (e.g. "January 2026" or its active locale equivalent).
     */
    public static function formatMonthYearLabel(Carbon $month): string
    {
        return trim(__('months.'.$month->month).' '.$month->year);
    }

    /**
     * Return a localized "Month Year" label when [dateFrom, dateTo] is an exact calendar month.
     */
    public static function formatExactMonthRange(?string $dateFrom, ?string $dateTo): ?string
    {
        if (blank($dateFrom) || blank($dateTo)) {
            return null;
        }

        $from = self::parseDateToMonthStart($dateFrom);
        if ($from === null) {
            return null;
        }

        if (trim((string) $dateFrom) !== $from->toDateString()) {
            return null;
        }

        if (trim((string) $dateTo) !== $from->copy()->endOfMonth()->toDateString()) {
            return null;
        }

        return self::formatMonthYearLabel($from);
    }

    /**
     * @param  array<int, int>  $fundIds
     * @return array{0: Carbon, 1: Carbon}
     */
    private static function resolveSelectedFundsMonthBounds(array $fundIds, string $context): array
    {
        /** @var Collection<int, RoscaFund> $funds */
        $funds = RoscaFund::query()
            ->whereIn('id', $fundIds)
            ->get(['id', 'start_date', 'end_date', 'members_count', 'status', 'created_at']);

        if ($funds->isEmpty()) {
            return self::resolveAllFundsMonthBounds($context);
        }

        $nowMonth = now()->startOfMonth();
        $start = null;
        $end = null;

        foreach ($funds as $fund) {
            $fundStart = self::parseDateToMonthStart($fund->start_date ?? $fund->created_at) ?? $nowMonth->copy();

            if ($start === null || $fundStart->lt($start)) {
                $start = $fundStart->copy();
            }

            $candidates = [
                $fundStart,
                $fundStart->copy()->addMonths(max(0, (int) $fund->members_count - 1)),
            ];

            if ($fundEnd = self::parseDateToMonthStart($fund->end_date)) {
                $candidates[] = $fundEnd;
            }

            if ($fund->status === 'active' && $nowMonth->gte($fundStart)) {
                $candidates[] = $nowMonth;
            }

            foreach ($candidates as $candidate) {
                if ($end === null || $candidate->gt($end)) {
                    $end = $candidate->copy();
                }
            }
        }

        $contextBounds = self::resolveContextDateBounds($fundIds, $context);
        if ($contextBounds['max'] !== null && ($end === null || $contextBounds['max']->gt($end))) {
            $end = $contextBounds['max']->copy();
        }

        $start ??= $nowMonth->copy();
        $end ??= $start->copy();

        return [$start, $end];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private static function resolveAllFundsMonthBounds(string $context): array
    {
        $fundStats = RoscaFund::query()
            ->selectRaw('MIN(COALESCE(start_date, created_at)) as min_start, MAX(COALESCE(start_date, created_at)) as max_start, MAX(end_date) as max_end')
            ->first();

        $contextBounds = self::resolveContextDateBounds([], $context);

        $candidates = array_values(array_filter([
            self::parseDateToMonthStart($fundStats?->min_start),
            self::parseDateToMonthStart($fundStats?->max_start),
            self::parseDateToMonthStart($fundStats?->max_end),
            $contextBounds['min'],
            $contextBounds['max'],
        ]));

        if ($candidates === []) {
            $year = now()->year;

            return [
                Carbon::create($year, 1, 1)->startOfMonth(),
                Carbon::create($year, 12, 1)->startOfMonth(),
            ];
        }

        $minYear = min(array_map(fn (Carbon $date): int => $date->year, $candidates));
        $maxYear = max(array_map(fn (Carbon $date): int => $date->year, $candidates));

        return [
            Carbon::create($minYear, 1, 1)->startOfMonth(),
            Carbon::create($maxYear, 12, 1)->startOfMonth(),
        ];
    }

    /**
     * @param  array<int, int>  $fundIds
     * @return array{min: ?Carbon, max: ?Carbon}
     */
    private static function resolveContextDateBounds(array $fundIds, string $context): array
    {
        if ($context === self::ROSCA_MONTH_CONTEXT_MEMBERS) {
            $row = RoscaFundMember::query()
                ->when($fundIds !== [], fn (Builder $q) => $q->whereIn('rosca_fund_id', $fundIds))
                ->whereNotNull('payout_month')
                ->selectRaw('MIN(payout_month) as min_date, MAX(payout_month) as max_date')
                ->first();

            return [
                'min' => self::parseDateToMonthStart($row?->min_date),
                'max' => self::parseDateToMonthStart($row?->max_date),
            ];
        }

        if ($context === self::ROSCA_MONTH_CONTEXT_PAYMENTS) {
            $row = RoscaFundPayment::query()
                ->when($fundIds !== [], fn (Builder $q) => $q->whereIn('rosca_fund_id', $fundIds))
                ->whereNotNull('period_month')
                ->selectRaw('MIN(period_month) as min_date, MAX(period_month) as max_date')
                ->first();

            return [
                'min' => self::parseDateToMonthStart($row?->min_date),
                'max' => self::parseDateToMonthStart($row?->max_date),
            ];
        }

        if ($context === self::ROSCA_MONTH_CONTEXT_STATEMENT) {
            $row = RoscaFundPayment::query()
                ->when($fundIds !== [], fn (Builder $q) => $q->whereIn('rosca_fund_id', $fundIds))
                ->selectRaw('MIN(period_month) as min_period, MAX(period_month) as max_period, MIN(payment_date) as min_paid, MAX(payment_date) as max_paid')
                ->first();

            $dates = array_values(array_filter([
                self::parseDateToMonthStart($row?->min_period),
                self::parseDateToMonthStart($row?->max_period),
                self::parseDateToMonthStart($row?->min_paid),
                self::parseDateToMonthStart($row?->max_paid),
            ]));

            if ($dates === []) {
                return ['min' => null, 'max' => null];
            }

            usort($dates, fn (Carbon $a, Carbon $b): int => $a->timestamp <=> $b->timestamp);

            return ['min' => $dates[0], 'max' => $dates[count($dates) - 1]];
        }

        return ['min' => null, 'max' => null];
    }

    /**
     * @return array<string, string>
     */
    private static function buildMonthOptionsRange(Carbon $start, Carbon $end): array
    {
        $cursor = $start->copy()->startOfMonth();
        $limit = $end->copy()->startOfMonth();

        if ($limit->lt($cursor)) {
            $limit = $cursor->copy();
        }

        $minAllowedStart = $limit->copy()->subMonths(self::MAX_ROSCA_MONTH_OPTIONS - 1);
        if ($cursor->lt($minAllowedStart)) {
            $cursor = $minAllowedStart;
        }

        $options = [];
        while ($cursor->lte($limit) && count($options) < self::MAX_ROSCA_MONTH_OPTIONS) {
            $options[$cursor->format('Y-m')] = self::formatMonthYearLabel($cursor);
            $cursor->addMonth();
        }

        return $options;
    }

    /**
     * @return array<int, int>
     */
    private static function normalizePositiveIds(mixed $value): array
    {
        $ids = [];
        foreach (FilterBarService::values($value) as $item) {
            if (is_numeric($item) && (int) $item > 0) {
                $ids[] = (int) $item;
            }
        }

        return array_values(array_unique($ids));
    }

    private static function parseDateToMonthStart(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            $parsed = $value instanceof DateTimeInterface
                ? Carbon::instance($value)
                : Carbon::parse((string) $value);

            return $parsed->copy()->startOfMonth();
        } catch (Throwable) {
            return null;
        }
    }
}
