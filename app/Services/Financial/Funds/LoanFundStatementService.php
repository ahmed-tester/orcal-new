<?php

namespace App\Services\Financial\Funds;

use App\Enums\FundPaymentStatus;
use App\Models\LoanFund;
use App\Models\LoanFundLoan;
use App\Models\LoanFundLoanPayment;
use App\Models\LoanFundMember;
use App\Models\LoanFundMemberPayment;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Single source of truth for Salifni (LoanFund) statement calculations,
 * SQL-backed filtering/pagination, columns, cards, presets, sorting, and PDF data.
 */
class LoanFundStatementService
{
    public const MAX_EXPORT_ROWS = 2000;

    public const NONE_SENTINEL = '__none__';

    public const PERMISSION_VIEW_STATEMENT = 'view_loan_fund_statement';

    public static function canAccessStatement(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isSuperAdmin()
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, self::PERMISSION_VIEW_STATEMENT);
    }

    /**
     * @return array<int, string>
     */
    public static function fundOptions(): array
    {
        return LoanFund::query()
            ->orderBy('fund_name')
            ->get(['id', 'fund_number', 'fund_name'])
            ->mapWithKeys(fn (LoanFund $f) => [$f->id => trim($f->fund_name.' ('.$f->fund_number.')')])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function memberOptions(int $fundId): array
    {
        return LoanFundMember::query()
            ->where('loan_fund_id', $fundId)
            ->orderBy('full_name')
            ->pluck('full_name', 'id')
            ->all();
    }

    public static function resolveMemberForFund(int $fundId, mixed $memberId): ?LoanFundMember
    {
        if (! is_numeric($memberId) || (int) $memberId <= 0) {
            return null;
        }

        return LoanFundMember::query()
            ->where('loan_fund_id', $fundId)
            ->where('id', (int) $memberId)
            ->first();
    }

    /**
     * @return array{date_from: ?string, date_to: ?string, error: ?string}
     */
    public static function normalizeDateRange(?string $dateFrom, ?string $dateTo): array
    {
        $from = self::parseDate($dateFrom);
        $to = self::parseDate($dateTo);

        if ($from && $to && $from->gt($to)) {
            return [
                'date_from' => $from->toDateString(),
                'date_to' => $to->toDateString(),
                'error' => __('funds.print.invalid_date_range'),
            ];
        }

        return [
            'date_from' => $from?->toDateString(),
            'date_to' => $to?->toDateString(),
            'error' => null,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function filterTypes(): array
    {
        return [
            'all' => __('funds.loan_statement.types.all'),
            'members' => __('funds.loan_statement.types.members'),
            'subscriptions' => __('funds.loan_statement.types.subscriptions'),
            'loans' => __('funds.loan_statement.types.loans'),
            'loan_payments' => __('funds.loan_statement.types.loan_payments'),
            'overdue' => __('funds.loan_statement.types.overdue'),
        ];
    }

    public static function presets(): array
    {
        return [
            'all' => [
                'label' => __('funds.loan_statement.presets.all'),
                'filter_type' => 'all',
                'cards' => self::defaultSummaryCards(),
                'members' => array_keys(self::membersColumns()),
                'subscriptions' => array_keys(self::subscriptionsColumns()),
                'loans' => array_keys(self::loansColumns()),
                'loan_payments' => array_keys(self::loanPaymentsColumns()),
                'overdue' => array_keys(self::overdueColumns()),
            ],
            'members' => [
                'label' => __('funds.loan_statement.presets.members'),
                'filter_type' => 'members',
                'cards' => ['fund_net_balance', 'members_count', 'loans_count', 'subscriptions_collected_amount', 'overdue_total_count', 'overdue_total_amount'],
                'members' => array_keys(self::membersColumns()),
                'subscriptions' => [],
                'loans' => [],
                'loan_payments' => [],
                'overdue' => [],
            ],
            'loans_collection' => [
                'label' => __('funds.loan_statement.presets.loans_collection'),
                'filter_type' => 'all',
                'cards' => ['fund_net_balance', 'fund_available_for_lending', 'loans_disbursed_amount', 'loans_count', 'loan_payments_collected_count', 'cumulative_loan_paid_installments', 'loan_payments_collected_amount'],
                'members' => ['member_name', 'loans_count', 'loans_total', 'loans_paid', 'loans_remaining', 'loan_paid_installments', 'loan_partial_installments', 'loan_remaining_installments'],
                'subscriptions' => ['voucher_number', 'member_name', 'payment_date', 'amount'],
                'loans' => array_keys(self::loansColumns()),
                'loan_payments' => array_keys(self::loanPaymentsColumns()),
                'overdue' => [],
            ],
            'overdue' => [
                'label' => __('funds.loan_statement.presets.overdue'),
                'filter_type' => 'overdue',
                'cards' => ['fund_net_balance', 'members_count', 'overdue_total_count', 'overdue_total_amount'],
                'members' => ['member_name', 'phone', 'loans_count', 'overdue_count', 'overdue_amount'],
                'subscriptions' => [],
                'loans' => [],
                'loan_payments' => [],
                'overdue' => array_keys(self::overdueColumns()),
            ],
        ];
    }

    public static function defaultSummaryCards(): array
    {
        return [
            'fund_available_for_lending',
            'members_count',
            'cumulative_sub_paid_installments',
            'subscriptions_collected_amount',
            'loans_count',
            'loans_disbursed_amount',
            'cumulative_loan_paid_installments',
            'loan_payments_collected_amount',
            'overdue_total_count',
            'overdue_total_amount',
        ];
    }

    public static function summaryCards(): array
    {
        return [
            'fund_net_balance' => ['label' => __('funds.loan_statement.cards.fund_net_balance'), 'format' => 'money', 'color' => 'navy'],
            'fund_available_for_lending' => ['label' => __('funds.loan_statement.cards.fund_available_for_lending'), 'format' => 'money', 'color' => 'emerald'],
            'opening_balance' => ['label' => __('funds.loan_statement.cards.opening_balance'), 'format' => 'money', 'color' => 'slate'],
            'period_inflows' => ['label' => __('funds.loan_statement.cards.period_inflows'), 'format' => 'money', 'color' => 'green'],
            'period_outflows' => ['label' => __('funds.loan_statement.cards.period_outflows'), 'format' => 'money', 'color' => 'red'],
            'closing_balance' => ['label' => __('funds.loan_statement.cards.closing_balance'), 'format' => 'money', 'color' => 'blue'],
            'subscriptions_collected_count' => ['label' => __('funds.loan_statement.cards.subscriptions_collected_count'), 'format' => 'int', 'color' => 'teal'],
            'cumulative_sub_paid_installments' => ['label' => __('funds.loan_statement.cards.cumulative_sub_paid_installments'), 'format' => 'int', 'color' => 'teal'],
            'subscriptions_collected_amount' => ['label' => __('funds.loan_statement.cards.subscriptions_collected_amount'), 'format' => 'money', 'color' => 'green'],
            'loan_payments_collected_count' => ['label' => __('funds.loan_statement.cards.loan_payments_collected_count'), 'format' => 'int', 'color' => 'cyan'],
            'cumulative_loan_paid_installments' => ['label' => __('funds.loan_statement.cards.cumulative_loan_paid_installments'), 'format' => 'int', 'color' => 'cyan'],
            'loan_payments_collected_amount' => ['label' => __('funds.loan_statement.cards.loan_payments_collected_amount'), 'format' => 'money', 'color' => 'emerald'],
            'loans_disbursed_amount' => ['label' => __('funds.loan_statement.cards.loans_disbursed_amount'), 'format' => 'money', 'color' => 'red'],
            'loans_count' => ['label' => __('funds.loan_statement.cards.loans_count'), 'format' => 'int', 'color' => 'amber'],
            'members_count' => ['label' => __('funds.loan_statement.cards.members_count'), 'format' => 'int', 'color' => 'indigo'],
            'overdue_total_count' => ['label' => __('funds.loan_statement.cards.overdue_total_count'), 'format' => 'int', 'color' => 'rose'],
            'overdue_total_amount' => ['label' => __('funds.loan_statement.cards.overdue_total_amount'), 'format' => 'money', 'color' => 'rose'],
        ];
    }

    /**
     * Non-loan member columns safe for users holding only `view_any_loan_fund_member`.
     *
     * @return array<int, string>
     */
    public static function memberBasicColumnKeys(): array
    {
        return [
            'member_name',
            'phone',
            'joined_date',
            'monthly_installment',
            'sub_paid_installments',
            'sub_partial_installments',
            'sub_remaining_installments',
            'subscriptions_paid',
            'subscriptions_remaining',
        ];
    }

    public static function membersColumns(): array
    {
        return [
            'member_name' => ['label' => __('funds.loan_statement.cols.member_name'), 'sortable' => true],
            'phone' => ['label' => __('funds.loan_statement.cols.phone'), 'sortable' => false],
            'joined_date' => ['label' => __('funds.loan_statement.cols.joined_date'), 'sortable' => true],
            'monthly_installment' => ['label' => __('funds.loan_statement.cols.monthly_installment'), 'sortable' => true],
            'sub_paid_installments' => ['label' => __('funds.loan_statement.cols.sub_paid_installments'), 'sortable' => true],
            'sub_partial_installments' => ['label' => __('funds.loan_statement.cols.sub_partial_installments'), 'sortable' => true],
            'sub_remaining_installments' => ['label' => __('funds.loan_statement.cols.sub_remaining_installments'), 'sortable' => true],
            'subscriptions_paid' => ['label' => __('funds.loan_statement.cols.subscriptions_paid'), 'sortable' => true],
            'subscriptions_remaining' => ['label' => __('funds.loan_statement.cols.subscriptions_remaining'), 'sortable' => true],
            'loans_count' => ['label' => __('funds.loan_statement.cols.loans_count'), 'sortable' => true],
            'loans_total' => ['label' => __('funds.loan_statement.cols.loans_total'), 'sortable' => true],
            'loans_paid' => ['label' => __('funds.loan_statement.cols.loans_paid'), 'sortable' => true],
            'loans_remaining' => ['label' => __('funds.loan_statement.cols.loans_remaining'), 'sortable' => true],
            'loan_paid_installments' => ['label' => __('funds.loan_statement.cols.loan_paid_installments'), 'sortable' => true],
            'loan_partial_installments' => ['label' => __('funds.loan_statement.cols.loan_partial_installments'), 'sortable' => true],
            'loan_remaining_installments' => ['label' => __('funds.loan_statement.cols.loan_remaining_installments'), 'sortable' => true],
            'overdue_count' => ['label' => __('funds.loan_statement.cols.overdue_count'), 'sortable' => true],
            'overdue_amount' => ['label' => __('funds.loan_statement.cols.overdue_amount'), 'sortable' => true],
        ];
    }

    public static function subscriptionsColumns(): array
    {
        return [
            'voucher_number' => ['label' => __('funds.loan_statement.cols.voucher_number'), 'sortable' => true],
            'member_name' => ['label' => __('funds.loan_statement.cols.member_name'), 'sortable' => true],
            'payment_date' => ['label' => __('funds.loan_statement.cols.payment_date'), 'sortable' => true],
            'period_month' => ['label' => __('funds.loan_statement.cols.period_month'), 'sortable' => true],
            'installment_order' => ['label' => __('funds.loan_statement.cols.installment_order'), 'sortable' => true],
            'amount' => ['label' => __('funds.loan_statement.cols.amount'), 'sortable' => true],
            'payment_method' => ['label' => __('funds.loan_statement.cols.payment_method'), 'sortable' => false],
            'payment_status' => ['label' => __('funds.loan_statement.cols.payment_status'), 'sortable' => false],
            'notes' => ['label' => __('funds.loan_statement.cols.notes'), 'sortable' => false],
        ];
    }

    public static function loansColumns(): array
    {
        return [
            'loan_number' => ['label' => __('funds.loan_statement.cols.loan_number'), 'sortable' => true],
            'member_name' => ['label' => __('funds.loan_statement.cols.member_name'), 'sortable' => true],
            'loan_date' => ['label' => __('funds.loan_statement.cols.loan_date'), 'sortable' => true],
            'start_due_date' => ['label' => __('funds.loan_statement.cols.start_due_date'), 'sortable' => true],
            'loan_amount' => ['label' => __('funds.loan_statement.cols.loan_amount'), 'sortable' => true],
            'installments_count' => ['label' => __('funds.loan_statement.cols.installments_count'), 'sortable' => true],
            'monthly_installment' => ['label' => __('funds.loan_statement.cols.monthly_installment'), 'sortable' => true],
            'paid_amount' => ['label' => __('funds.loan_statement.cols.paid_amount'), 'sortable' => true],
            'remaining_amount' => ['label' => __('funds.loan_statement.cols.remaining_amount'), 'sortable' => true],
            'status' => ['label' => __('funds.loan_statement.cols.status'), 'sortable' => false],
        ];
    }

    public static function loanPaymentsColumns(): array
    {
        return [
            'voucher_number' => ['label' => __('funds.loan_statement.cols.voucher_number'), 'sortable' => true],
            'loan_number' => ['label' => __('funds.loan_statement.cols.loan_number'), 'sortable' => true],
            'member_name' => ['label' => __('funds.loan_statement.cols.member_name'), 'sortable' => true],
            'installment_date' => ['label' => __('funds.loan_statement.cols.installment_date'), 'sortable' => true],
            'installment_order' => ['label' => __('funds.loan_statement.cols.installment_order'), 'sortable' => true],
            'scheduled_amount' => ['label' => __('funds.loan_statement.cols.scheduled_amount'), 'sortable' => true],
            'collected_amount' => ['label' => __('funds.loan_statement.cols.collected_amount'), 'sortable' => true],
            'remaining_balance' => ['label' => __('funds.loan_statement.cols.remaining_balance'), 'sortable' => true],
            'notes' => ['label' => __('funds.loan_statement.cols.notes'), 'sortable' => false],
        ];
    }

    public static function overdueColumns(): array
    {
        return [
            'member_name' => ['label' => __('funds.loan_statement.cols.member_name'), 'sortable' => true],
            'obligation_type' => ['label' => __('funds.loan_statement.cols.obligation_type'), 'sortable' => true],
            'reference' => ['label' => __('funds.loan_statement.cols.reference'), 'sortable' => true],
            'installment_order' => ['label' => __('funds.loan_statement.cols.installment_order'), 'sortable' => true],
            'due_date' => ['label' => __('funds.loan_statement.cols.due_date'), 'sortable' => true],
            'due_amount' => ['label' => __('funds.loan_statement.cols.due_amount'), 'sortable' => true],
            'allocated_paid' => ['label' => __('funds.loan_statement.cols.allocated_paid'), 'sortable' => true],
            'overdue_balance' => ['label' => __('funds.loan_statement.cols.overdue_balance'), 'sortable' => true],
        ];
    }

    /**
     * Sanitize column/card selection while distinguishing "parameter omitted" (all)
     * from "explicitly empty / __none__" (none).
     *
     * @param  array<int, string>  $allowed
     * @return array<int, string>
     */
    public static function sanitizeSelection(mixed $raw, array $allowed, bool $keyPresent = false): array
    {
        if (! $keyPresent && $raw === null) {
            return $allowed;
        }

        if ($raw === null || $raw === '' || $raw === self::NONE_SENTINEL || $raw === []) {
            return [];
        }

        $items = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);
        $clean = [];
        foreach ($items as $item) {
            $key = trim((string) $item);
            if ($key === self::NONE_SENTINEL) {
                return [];
            }
            if ($key !== '' && in_array($key, $allowed, true) && ! in_array($key, $clean, true)) {
                $clean[] = $key;
            }
        }

        return $clean;
    }

    public static function encodeSelection(array $selected): string
    {
        return $selected === [] ? self::NONE_SENTINEL : implode(',', $selected);
    }

    public static function resolveSort(string $table, mixed $sort, array $visibleColumns): ?string
    {
        if (! is_string($sort) || ! str_contains($sort, ':')) {
            return null;
        }

        [$col, $dir] = explode(':', $sort, 2);
        $defs = match ($table) {
            'members' => self::membersColumns(),
            'subscriptions' => self::subscriptionsColumns(),
            'loans' => self::loansColumns(),
            'loan_payments' => self::loanPaymentsColumns(),
            'overdue' => self::overdueColumns(),
            default => [],
        };

        if (! isset($defs[$col]) || ! $defs[$col]['sortable']) {
            return null;
        }

        if (! in_array($col, $visibleColumns, true) || ! in_array($dir, ['asc', 'desc'], true)) {
            return null;
        }

        return $col.':'.$dir;
    }

    /**
     * Pre-load SQL row count check for PDF exports (avoids loading huge datasets into memory).
     *
     * @param  array<string, bool>  $sections
     */
    public static function countExportRows(LoanFund $fund, array $filters, array $sections): int
    {
        $parsed = self::parseFilters($fund, $filters);
        $count = 0;

        if ($sections['members'] ?? false) {
            $count += LoanFundMember::query()
                ->where('loan_fund_id', $fund->id)
                ->when($parsed['selected_member_id'], fn (Builder $q, int $id) => $q->whereKey($id))
                ->count();
        }
        if ($sections['subscriptions'] ?? false) {
            $count += self::subscriptionsQuery($fund->id, $parsed)->count();
        }
        if ($sections['loans'] ?? false) {
            $count += self::loansQuery($fund->id, $parsed)->count();
        }
        if ($sections['loan_payments'] ?? false) {
            $count += self::loanPaymentsQuery($fund->id, $parsed)->count();
        }

        return $count;
    }

    /**
     * Build the statement dataset for screen or PDF, skipping hidden sections and using SQL pagination when requested.
     */
    public static function buildStatement(LoanFund $fund, array $filters = []): array
    {
        $parsed = self::parseFilters($fund, $filters);
        $sections = self::resolveRequestedSections($parsed['filter_type'], $filters['sections'] ?? null);
        $includeLoanMetrics = (bool) ($filters['include_loan_metrics'] ?? true);
        $pagination = is_array($filters['pagination'] ?? null) ? $filters['pagination'] : [];
        $sorts = is_array($filters['sorts'] ?? null) ? $filters['sorts'] : [];

        // 1. SQL-aggregated full-fund liquidity & period balances
        $liquiditySummary = self::computeFundLiquidityAndPeriodSql($fund, $parsed['date_from'], $parsed['date_to']);

        // 2. Period-scoped counts & sums via SQL (strictly aligned with [date_from, date_to] and selected_member_id)
        $periodMetrics = self::computePeriodMetricsSql($fund->id, $parsed);

        // Preserve full summary for callers without an explicit card selection.
        $cards = $filters['summary_cards'] ?? array_keys(self::summaryCards());
        $needsSchedule = $sections['members'] || $sections['overdue'] || array_intersect($cards, [
            'cumulative_sub_paid_installments', 'cumulative_loan_paid_installments',
            'overdue_total_count', 'overdue_total_amount',
        ]) !== [];
        $memberMetrics = $needsSchedule
            ? self::buildMembersAndOverdue(
                $fund,
                $parsed['selected_member_id'],
                $parsed['reference_date'],
                $includeLoanMetrics,
                $sections['members'],
                $sections['overdue'] ? ($filters['overdue_row_limit'] ?? PHP_INT_MAX) : 0,
            )
            : self::emptyMemberMetrics($fund, $parsed['selected_member_id']);

        // 4. Filtered transaction tables with SQL filtering & optional SQL pagination (skipping hidden sections)
        $subsResult = $sections['subscriptions']
            ? self::fetchSubscriptionRowsSql($fund->id, $parsed, $sorts['subscriptions'] ?? 'payment_date:desc', $pagination['subscriptions'] ?? null)
            : ['rows' => collect(), 'total' => $periodMetrics['subscriptions_vouchers_count']];

        $loansResult = ($sections['loans'] && $includeLoanMetrics)
            ? self::fetchLoanRowsSql($fund->id, $parsed, $sorts['loans'] ?? 'loan_date:desc', $pagination['loans'] ?? null)
            : ['rows' => collect(), 'total' => $periodMetrics['loans_count']];

        $loanPaysResult = ($sections['loan_payments'] && $includeLoanMetrics)
            ? self::fetchLoanPaymentRowsSql($fund->id, $parsed, $sorts['loan_payments'] ?? 'installment_date:desc', $pagination['loan_payments'] ?? null)
            : ['rows' => collect(), 'total' => $periodMetrics['loan_payments_vouchers_count']];

        $memberRows = $sections['members']
            ? self::sortCollection($memberMetrics['member_rows'], $sorts['members'] ?? 'member_name:asc', 'id')
            : collect();
        $overdueRows = ($sections['overdue'] && $includeLoanMetrics)
            ? self::sortCollection($memberMetrics['overdue_rows'], $sorts['overdue'] ?? 'due_date:asc', 'sort_key')
            : collect();

        $diagnostics = self::buildDiagnostics(
            $liquiditySummary,
            $memberMetrics['member_paid_mismatch_count'],
            $memberMetrics['loan_paid_mismatch_count'],
            $memberMetrics['manual_closed_with_remaining_count'],
        );

        $summary = array_merge($liquiditySummary, [
            // Strictly period-aligned counts & amounts (unified scope!)
            'subscriptions_collected_count' => $periodMetrics['subscriptions_collected_count'],
            'subscriptions_vouchers_count' => $periodMetrics['subscriptions_vouchers_count'],
            'subscriptions_collected_amount' => $periodMetrics['subscriptions_collected_amount'],
            'loan_payments_collected_count' => $periodMetrics['loan_payments_collected_count'],
            'loan_payments_vouchers_count' => $periodMetrics['loan_payments_vouchers_count'],
            'loan_payments_collected_amount' => $periodMetrics['loan_payments_collected_amount'],
            'loans_disbursed_amount' => $periodMetrics['loans_disbursed_amount'],
            'loans_count' => $periodMetrics['loans_count'],
            // Cumulative installment & overdue metrics as of reference_date
            'cumulative_sub_paid_installments' => $memberMetrics['sub_installments_collected_count'],
            'cumulative_loan_paid_installments' => $memberMetrics['loan_installments_collected_count'],
            'members_count' => $memberMetrics['all_members_count'],
            'scoped_members_count' => $memberMetrics['scoped_members_count'],
            'overdue_subscriptions_count' => $memberMetrics['overdue_sub_count'],
            'overdue_subscriptions_amount' => self::fromCents($memberMetrics['overdue_sub_cents']),
            'overdue_loans_count' => $memberMetrics['overdue_loan_count'],
            'overdue_loans_amount' => self::fromCents($memberMetrics['overdue_loan_cents']),
            'overdue_total_count' => $memberMetrics['overdue_sub_count'] + $memberMetrics['overdue_loan_count'],
            'overdue_total_amount' => self::fromCents($memberMetrics['overdue_sub_cents'] + $memberMetrics['overdue_loan_cents']),
        ]);

        return [
            'fund' => $fund,
            'selected_member' => $parsed['selected_member'],
            'filters' => [
                'date_from' => $parsed['date_from'],
                'date_to' => $parsed['date_to'],
                'date_error' => $parsed['date_error'],
                'reference_date' => $parsed['reference_date']->toDateString(),
                'filter_type' => $parsed['filter_type'],
                'payment_status' => $parsed['payment_status'],
                'loan_status' => $parsed['loan_status'],
                'closure_status' => $parsed['closure_status'],
            ],
            'summary' => $summary,
            'members' => $memberRows,
            'subscriptions' => $subsResult['rows'],
            'loans' => $loansResult['rows'],
            'loan_payments' => $loanPaysResult['rows'],
            'overdue' => $overdueRows,
            'totals' => [
                'members' => $memberMetrics['scoped_members_count'],
                'subscriptions' => $subsResult['total'],
                'loans' => $loansResult['total'],
                'loan_payments' => $loanPaysResult['total'],
                'overdue' => $memberMetrics['overdue_sub_count'] + $memberMetrics['overdue_loan_count'],
            ],
            'diagnostics' => $diagnostics,
        ];
    }

    private static function parseFilters(LoanFund $fund, array $filters): array
    {
        $range = self::normalizeDateRange($filters['date_from'] ?? null, $filters['date_to'] ?? null);
        $dateFrom = $range['error'] ? null : $range['date_from'];
        $dateTo = $range['error'] ? null : $range['date_to'];
        $selectedMember = self::resolveMemberForFund($fund->id, $filters['member_id'] ?? null);
        $rawType = (string) ($filters['filter_type'] ?? 'all');

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'date_error' => $range['error'],
            'reference_date' => $dateTo ? Carbon::parse($dateTo)->endOfDay() : now()->endOfDay(),
            'selected_member' => $selectedMember,
            'selected_member_id' => $selectedMember?->id,
            'filter_type' => array_key_exists($rawType, self::filterTypes()) ? $rawType : 'all',
            'payment_status' => is_string($filters['payment_status'] ?? null) && $filters['payment_status'] !== '' ? $filters['payment_status'] : null,
            'loan_status' => is_string($filters['loan_status'] ?? null) && $filters['loan_status'] !== '' ? $filters['loan_status'] : null,
            'closure_status' => is_string($filters['closure_status'] ?? null) && $filters['closure_status'] !== '' ? $filters['closure_status'] : null,
            'voucher_id' => $filters['voucher_id'] ?? null,
        ];
    }

    /**
     * @return array<string, bool>
     */
    private static function resolveRequestedSections(string $filterType, mixed $explicit): array
    {
        $defaults = [
            'members' => in_array($filterType, ['all', 'members'], true),
            'subscriptions' => in_array($filterType, ['all', 'subscriptions'], true),
            'loans' => in_array($filterType, ['all', 'loans'], true),
            'loan_payments' => in_array($filterType, ['all', 'loan_payments'], true),
            'overdue' => in_array($filterType, ['all', 'overdue'], true),
        ];

        if (! is_array($explicit)) {
            return $defaults;
        }

        foreach ($defaults as $key => $val) {
            if (array_key_exists($key, $explicit)) {
                $defaults[$key] = (bool) $explicit[$key];
            }
        }

        return $defaults;
    }

    private static function computeFundLiquidityAndPeriodSql(LoanFund $fund, ?string $dateFrom, ?string $dateTo): array
    {
        $liquidity = LoanFundLimitService::getFundLiquidity($fund);
        $unpaidValue = FundPaymentStatus::UNPAID->value;

        $unpaidWithAmountCount = LoanFundMemberPayment::query()
            ->where('loan_fund_id', $fund->id)
            ->where('payment_status', $unpaidValue)
            ->where('amount', '>', 0)
            ->count();

        $fullSubsCents = self::toCents(
            LoanFundMemberPayment::query()
                ->where('loan_fund_id', $fund->id)
                ->where('payment_status', '!=', $unpaidValue)
                ->sum('amount')
        );
        $fullLoanPaysCents = self::toCents(
            LoanFundLoanPayment::query()
                ->whereHas('loan', fn (Builder $q) => $q->where('loan_fund_id', $fund->id))
                ->sum('collected_amount')
        );
        $fullLoansCents = self::toCents(LoanFundLoan::query()->where('loan_fund_id', $fund->id)->sum('loan_amount'));
        $fullNetCents = ($fullSubsCents + $fullLoanPaysCents) - $fullLoansCents;

        $openingCents = 0;
        if ($dateFrom) {
            $openSubs = self::toCents(
                LoanFundMemberPayment::query()
                    ->where('loan_fund_id', $fund->id)
                    ->where('payment_status', '!=', $unpaidValue)
                    ->whereDate('payment_date', '<', $dateFrom)
                    ->sum('amount')
            );
            $openLoanPays = self::toCents(
                LoanFundLoanPayment::query()
                    ->whereHas('loan', fn (Builder $q) => $q->where('loan_fund_id', $fund->id))
                    ->whereDate('installment_date', '<', $dateFrom)
                    ->sum('collected_amount')
            );
            $openLoans = self::toCents(
                LoanFundLoan::query()
                    ->where('loan_fund_id', $fund->id)
                    ->whereDate('loan_date', '<', $dateFrom)
                    ->sum('loan_amount')
            );
            $openingCents = ($openSubs + $openLoanPays) - $openLoans;
        }

        $periodSubsCents = self::toCents(
            LoanFundMemberPayment::query()
                ->where('loan_fund_id', $fund->id)
                ->where('payment_status', '!=', $unpaidValue)
                ->when($dateFrom, fn (Builder $q, string $d) => $q->whereDate('payment_date', '>=', $d))
                ->when($dateTo, fn (Builder $q, string $d) => $q->whereDate('payment_date', '<=', $d))
                ->sum('amount')
        );
        $periodLoanPaysCents = self::toCents(
            LoanFundLoanPayment::query()
                ->whereHas('loan', fn (Builder $q) => $q->where('loan_fund_id', $fund->id))
                ->when($dateFrom, fn (Builder $q, string $d) => $q->whereDate('installment_date', '>=', $d))
                ->when($dateTo, fn (Builder $q, string $d) => $q->whereDate('installment_date', '<=', $d))
                ->sum('collected_amount')
        );
        $periodOutflowsCents = self::toCents(
            LoanFundLoan::query()
                ->where('loan_fund_id', $fund->id)
                ->when($dateFrom, fn (Builder $q, string $d) => $q->whereDate('loan_date', '>=', $d))
                ->when($dateTo, fn (Builder $q, string $d) => $q->whereDate('loan_date', '<=', $d))
                ->sum('loan_amount')
        );
        $periodInflowsCents = $periodSubsCents + $periodLoanPaysCents;

        return [
            'fund_net_balance' => self::fromCents($fullNetCents),
            'fund_has_deficit' => $fullNetCents < 0,
            'fund_available_for_lending' => (float) ($liquidity['available_balance'] ?? 0.0),
            'is_target_reached' => (bool) ($liquidity['is_target_reached'] ?? true),
            'target_amount' => (float) ($liquidity['target_amount'] ?? 0.0),
            'unpaid_with_amount_count' => $unpaidWithAmountCount,
            'opening_balance' => self::fromCents($openingCents),
            'period_inflows' => self::fromCents($periodInflowsCents),
            'period_outflows' => self::fromCents($periodOutflowsCents),
            'closing_balance' => self::fromCents($openingCents + $periodInflowsCents - $periodOutflowsCents),
        ];
    }

    private static function computePeriodMetricsSql(int $fundId, array $parsed): array
    {
        $unpaidValue = FundPaymentStatus::UNPAID->value;

        $subsBase = self::subscriptionsQuery($fundId, $parsed);
        $subsCollected = (clone $subsBase)->where('payment_status', '!=', $unpaidValue)->where('amount', '>', 0);
        $loansBase = self::loansQuery($fundId, $parsed);
        $loanPaysBase = self::loanPaymentsQuery($fundId, $parsed);

        return [
            'subscriptions_vouchers_count' => (clone $subsBase)->count(),
            'subscriptions_collected_count' => (clone $subsCollected)->count(),
            'subscriptions_collected_amount' => self::fromCents(self::toCents((clone $subsCollected)->sum('amount'))),
            'loans_count' => (clone $loansBase)->count(),
            'loans_disbursed_amount' => self::fromCents(self::toCents((clone $loansBase)->sum('loan_amount'))),
            'loan_payments_vouchers_count' => (clone $loanPaysBase)->count(),
            'loan_payments_collected_count' => (clone $loanPaysBase)->where('collected_amount', '>', 0)->count(),
            'loan_payments_collected_amount' => self::fromCents(self::toCents((clone $loanPaysBase)->sum('collected_amount'))),
        ];
    }

    private static function emptyMemberMetrics(LoanFund $fund, ?int $selectedMemberId): array
    {
        $count = LoanFundMember::query()->where('loan_fund_id', $fund->id)->count();

        return [
            'all_members_count' => $count,
            'scoped_members_count' => $selectedMemberId ? 1 : $count,
            'member_paid_mismatch_count' => 0,
            'loan_paid_mismatch_count' => 0,
            'manual_closed_with_remaining_count' => 0,
            'sub_installments_collected_count' => 0,
            'loan_installments_collected_count' => 0,
            'overdue_sub_count' => 0,
            'overdue_sub_cents' => 0,
            'overdue_loan_count' => 0,
            'overdue_loan_cents' => 0,
            'member_rows' => collect(),
            'overdue_rows' => collect(),
        ];
    }

    private static function buildMembersAndOverdue(
        LoanFund $fund,
        ?int $selectedMemberId,
        Carbon $referenceDate,
        bool $includeLoanMetrics,
        bool $collectMemberRows,
        int $overdueRowLimit,
    ): array {
        $unpaidValue = FundPaymentStatus::UNPAID->value;
        $allMembersCount = LoanFundMember::query()->where('loan_fund_id', $fund->id)->count();

        $scopedMembers = LoanFundMember::query()
            ->where('loan_fund_id', $fund->id)
            ->when($selectedMemberId, fn (Builder $q, int $id) => $q->whereKey($id))
            ->orderBy('full_name')
            ->orderBy('id')
            ->get();

        $memberIds = $scopedMembers->pluck('id')->all();

        $subsAllByMember = $memberIds !== []
            ? LoanFundMemberPayment::query()
                ->where('loan_fund_id', $fund->id)
                ->whereIn('loan_fund_member_id', $memberIds)
                ->where('payment_status', '!=', $unpaidValue)
                ->selectRaw('loan_fund_member_id, SUM(amount) as total_paid')
                ->groupBy('loan_fund_member_id')
                ->pluck('total_paid', 'loan_fund_member_id')
            : collect();

        $subsUpToRefByMember = $memberIds !== []
            ? LoanFundMemberPayment::query()
                ->where('loan_fund_id', $fund->id)
                ->whereIn('loan_fund_member_id', $memberIds)
                ->where('payment_status', '!=', $unpaidValue)
                ->where(function (Builder $q) use ($referenceDate) {
                    $q->whereNull('payment_date')->orWhereDate('payment_date', '<=', $referenceDate->toDateString());
                })
                ->selectRaw('loan_fund_member_id, SUM(amount) as total_paid')
                ->groupBy('loan_fund_member_id')
                ->pluck('total_paid', 'loan_fund_member_id')
            : collect();

        $loansByMember = ($includeLoanMetrics && $memberIds !== [])
            ? LoanFundLoan::query()
                ->where('loan_fund_id', $fund->id)
                ->whereIn('loan_fund_member_id', $memberIds)
                ->orderBy('loan_date')
                ->orderBy('id')
                ->get()
                ->groupBy('loan_fund_member_id')
            : collect();

        $loanIds = $includeLoanMetrics ? $loansByMember->flatten()->pluck('id')->all() : [];

        $loanPaysAllByLoan = $loanIds !== []
            ? LoanFundLoanPayment::query()
                ->whereIn('loan_fund_loan_id', $loanIds)
                ->selectRaw('loan_fund_loan_id, SUM(collected_amount) as total_paid')
                ->groupBy('loan_fund_loan_id')
                ->pluck('total_paid', 'loan_fund_loan_id')
            : collect();

        $loanPaysUpToRefByLoan = $loanIds !== []
            ? LoanFundLoanPayment::query()
                ->whereIn('loan_fund_loan_id', $loanIds)
                ->where(function (Builder $q) use ($referenceDate) {
                    $q->whereNull('installment_date')->orWhereDate('installment_date', '<=', $referenceDate->toDateString());
                })
                ->selectRaw('loan_fund_loan_id, SUM(collected_amount) as total_paid')
                ->groupBy('loan_fund_loan_id')
                ->pluck('total_paid', 'loan_fund_loan_id')
            : collect();

        $memberRows = collect();
        $overdueRows = collect();
        $counters = [
            'all_members_count' => $allMembersCount,
            'scoped_members_count' => $scopedMembers->count(),
            'member_paid_mismatch_count' => 0,
            'loan_paid_mismatch_count' => 0,
            'manual_closed_with_remaining_count' => 0,
            'sub_installments_collected_count' => 0,
            'loan_installments_collected_count' => 0,
            'overdue_sub_count' => 0,
            'overdue_sub_cents' => 0,
            'overdue_loan_count' => 0,
            'overdue_loan_cents' => 0,
        ];

        $fundNumber = (string) ($fund->fund_number ?? '#'.$fund->id);

        foreach ($scopedMembers as $member) {
            $memberSubsAllCents = self::toCents($subsAllByMember->get($member->id, 0));
            if (abs(self::toCents($member->paid_amount) - $memberSubsAllCents) > 1) {
                $counters['member_paid_mismatch_count']++;
            }

            $subSchedule = LoanFundInstallmentScheduleService::allocateSubscriptionSchedule(
                $member,
                $fundNumber,
                self::toCents($subsUpToRefByMember->get($member->id, 0)),
                $referenceDate,
                max(0, $overdueRowLimit - $overdueRows->count()),
            );
            $counters['sub_installments_collected_count'] += $subSchedule['fully_paid_count'];
            $counters['overdue_sub_count'] += $subSchedule['overdue_count'];
            $counters['overdue_sub_cents'] += $subSchedule['overdue_cents'];
            foreach ($subSchedule['overdue_items'] as $item) {
                $overdueRows->push($item);
            }

            $loansTotalCents = 0;
            $loansPaidCents = 0;
            $loanPaidInstallments = 0;
            $loanPartialInstallments = 0;
            $loanRemainingInstallments = 0;
            $memberLoans = $loansByMember->get($member->id, collect());
            $memberOverdueCount = $subSchedule['overdue_count'];
            $memberOverdueCents = $subSchedule['overdue_cents'];

            if ($includeLoanMetrics) {
                foreach ($memberLoans as $loan) {
                    $loanAllPaidCents = self::toCents($loanPaysAllByLoan->get($loan->id, 0));
                    $loanAmountCents = self::toCents($loan->loan_amount);

                    if (abs(self::toCents($loan->paid_amount) - $loanAllPaidCents) > 1) {
                        $counters['loan_paid_mismatch_count']++;
                    }
                    if ($loan->is_closed && $loanAllPaidCents < $loanAmountCents) {
                        $counters['manual_closed_with_remaining_count']++;
                    }

                    $loansTotalCents += $loanAmountCents;
                    $loansPaidCents += $loanAllPaidCents;

                    $loanSchedule = LoanFundInstallmentScheduleService::allocateLoanSchedule(
                        $loan,
                        $member,
                        self::toCents($loanPaysUpToRefByLoan->get($loan->id, 0)),
                        $referenceDate,
                        max(0, $overdueRowLimit - $overdueRows->count()),
                    );
                    $loanPaidInstallments += $loanSchedule['fully_paid_count'];
                    $loanPartialInstallments += $loanSchedule['partial_count'];
                    $loanRemainingInstallments += $loanSchedule['remaining_count'];
                    $counters['loan_installments_collected_count'] += $loanSchedule['fully_paid_count'];
                    $counters['overdue_loan_count'] += $loanSchedule['overdue_count'];
                    $counters['overdue_loan_cents'] += $loanSchedule['overdue_cents'];
                    $memberOverdueCount += $loanSchedule['overdue_count'];
                    $memberOverdueCents += $loanSchedule['overdue_cents'];
                    foreach ($loanSchedule['overdue_items'] as $item) {
                        $overdueRows->push($item);
                    }
                }
            }

            if (! $collectMemberRows) {
                continue;
            }

            $totalAnnualCents = self::toCents($member->total_annual_amount);
            $row = [
                'id' => $member->id,
                'member_name' => (string) $member->full_name,
                'national_id' => (string) ($member->national_id ?? '—'),
                'phone' => (string) ($member->phone ?? '—'),
                'joined_date' => $member->joined_date?->toDateString() ?? '—',
                'monthly_installment' => self::fromCents(self::toCents($member->monthly_installment)),
                'installments_count' => (int) $member->installments_count,
                'total_annual_amount' => self::fromCents($totalAnnualCents),
                'sub_paid_installments' => $subSchedule['fully_paid_count'],
                'sub_partial_installments' => $subSchedule['partial_count'],
                'sub_remaining_installments' => $subSchedule['remaining_count'],
                'subscriptions_paid' => self::fromCents($memberSubsAllCents),
                'subscriptions_remaining' => self::fromCents(max(0, $totalAnnualCents - $memberSubsAllCents)),
            ];

            if ($includeLoanMetrics) {
                $row += [
                    'loans_count' => $memberLoans->count(),
                    'loans_total' => self::fromCents($loansTotalCents),
                    'loans_paid' => self::fromCents($loansPaidCents),
                    'loans_remaining' => self::fromCents(max(0, $loansTotalCents - $loansPaidCents)),
                    'loan_paid_installments' => $loanPaidInstallments,
                    'loan_partial_installments' => $loanPartialInstallments,
                    'loan_remaining_installments' => $loanRemainingInstallments,
                    'overdue_count' => $memberOverdueCount,
                    'overdue_amount' => self::fromCents($memberOverdueCents),
                ];
            }

            $memberRows->push($row);
        }

        return $counters + ['member_rows' => $memberRows, 'overdue_rows' => $overdueRows];
    }

    private static function subscriptionsQuery(int $fundId, array $parsed): Builder
    {
        return LoanFundMemberPayment::query()
            ->where('loan_fund_id', $fundId)
            ->when($parsed['selected_member_id'], fn (Builder $q, int $id) => $q->where('loan_fund_member_id', $id))
            ->when($parsed['date_from'], fn (Builder $q, string $d) => $q->whereDate('payment_date', '>=', $d))
            ->when($parsed['date_to'], fn (Builder $q, string $d) => $q->whereDate('payment_date', '<=', $d))
            ->when($parsed['payment_status'], fn (Builder $q, string $s) => $q->where('payment_status', $s));
    }

    private static function loansQuery(int $fundId, array $parsed): Builder
    {
        return LoanFundLoan::query()
            ->where('loan_fund_id', $fundId)
            ->when($parsed['selected_member_id'], fn (Builder $q, int $id) => $q->where('loan_fund_member_id', $id))
            ->when($parsed['date_from'], fn (Builder $q, string $d) => $q->whereDate('loan_date', '>=', $d))
            ->when($parsed['date_to'], fn (Builder $q, string $d) => $q->whereDate('loan_date', '<=', $d))
            ->when($parsed['loan_status'], fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($parsed['closure_status'] === 'closed', fn (Builder $q) => $q->where('is_closed', true))
            ->when($parsed['closure_status'] === 'open', fn (Builder $q) => $q->where('is_closed', false));
    }

    private static function loanPaymentsQuery(int $fundId, array $parsed): Builder
    {
        return LoanFundLoanPayment::query()
            ->whereHas('loan', fn (Builder $q) => $q->where('loan_fund_id', $fundId))
            ->when($parsed['selected_member_id'], fn (Builder $q, int $id) => $q->where('loan_fund_member_id', $id))
            ->when($parsed['date_from'], fn (Builder $q, string $d) => $q->whereDate('installment_date', '>=', $d))
            ->when($parsed['date_to'], fn (Builder $q, string $d) => $q->whereDate('installment_date', '<=', $d))
            ->when($parsed['closure_status'] === 'closed', fn (Builder $q) => $q->where('is_closed', true))
            ->when($parsed['closure_status'] === 'open', fn (Builder $q) => $q->where('is_closed', false));
    }

    private static function fetchSubscriptionRowsSql(int $fundId, array $parsed, ?string $sort, ?array $pageSpec): array
    {
        $query = self::subscriptionsQuery($fundId, $parsed)->with('member:id,full_name')
            ->when($parsed['voucher_id'], fn (Builder $q, int $id) => $q->whereKey($id));
        $total = (clone $query)->count();
        self::applySqlSort($query, $sort, [
            'voucher_number' => 'voucher_number',
            'payment_date' => 'payment_date',
            'period_month' => 'period_month',
            'installment_order' => 'installment_order',
            'amount' => 'amount',
        ], 'payment_date', 'desc');

        if ($pageSpec) {
            $query->forPage(max(1, (int) ($pageSpec['page'] ?? 1)), max(1, (int) ($pageSpec['per_page'] ?? 25)));
        }

        $rows = $query->get()->map(function (LoanFundMemberPayment $p): array {
            $statusVal = $p->payment_status instanceof FundPaymentStatus ? $p->payment_status->value : (string) $p->payment_status;

            return [
                'id' => $p->id,
                'voucher_number' => (string) ($p->voucher_number ?? '—'),
                'member_id' => (int) $p->loan_fund_member_id,
                'member_name' => (string) ($p->member?->full_name ?? '—'),
                'payment_date' => $p->payment_date?->toDateString() ?? '—',
                'period_month' => $p->period_month?->format('Y-m') ?? '—',
                'installment_order' => (int) $p->installment_order,
                'amount' => self::fromCents(self::toCents($p->amount)),
                'payment_method' => (string) ($p->payment_method ? __('funds.loan_fund_member_payments.methods.'.$p->payment_method) : '—'),
                'payment_status' => $statusVal,
                'payment_status_label' => __('funds.enums.payment_status.'.$statusVal),
                'notes' => (string) ($p->notes ?? ''),
            ];
        })->values();

        if ($sort && str_starts_with($sort, 'member_name:')) {
            $rows = self::sortCollection($rows, $sort, 'id');
        }

        return ['rows' => $rows, 'total' => $total];
    }

    private static function fetchLoanRowsSql(int $fundId, array $parsed, ?string $sort, ?array $pageSpec): array
    {
        $query = self::loansQuery($fundId, $parsed)
            ->when($parsed['voucher_id'], fn (Builder $q, int $id) => $q->whereKey($id))
            ->with('member:id,full_name')
            ->withSum('payments as actual_paid_sum', 'collected_amount');
        $total = (clone $query)->count();
        self::applySqlSort($query, $sort, [
            'loan_number' => 'loan_number',
            'loan_date' => 'loan_date',
            'start_due_date' => 'start_due_date',
            'loan_amount' => 'loan_amount',
            'installments_count' => 'installments_count',
            'monthly_installment' => 'monthly_installment',
            'paid_amount' => 'paid_amount',
            'remaining_amount' => 'remaining_amount',
        ], 'loan_date', 'desc');

        if ($pageSpec) {
            $query->forPage(max(1, (int) ($pageSpec['page'] ?? 1)), max(1, (int) ($pageSpec['per_page'] ?? 25)));
        }

        $rows = $query->get()->map(function (LoanFundLoan $l): array {
            $loanAmountCents = self::toCents($l->loan_amount);
            $actualPaidCents = self::toCents($l->actual_paid_sum ?? 0);

            return [
                'id' => $l->id,
                'loan_number' => (string) ($l->loan_number ?? '—'),
                'member_id' => (int) $l->loan_fund_member_id,
                'member_name' => (string) ($l->member?->full_name ?? '—'),
                'loan_date' => $l->loan_date?->toDateString() ?? '—',
                'start_due_date' => $l->start_due_date?->toDateString() ?? '—',
                'loan_amount' => self::fromCents($loanAmountCents),
                'installments_count' => (int) $l->installments_count,
                'monthly_installment' => self::fromCents(self::toCents($l->monthly_installment)),
                'paid_amount' => self::fromCents($actualPaidCents),
                'remaining_amount' => self::fromCents(max(0, $loanAmountCents - $actualPaidCents)),
                'status' => (string) ($l->status ?? 'active'),
                'status_label' => __('funds.enums.general_status.'.($l->status ?? 'active')),
                'is_closed' => (bool) $l->is_closed,
                'notes' => (string) ($l->notes ?? ''),
            ];
        })->values();

        if ($sort && str_starts_with($sort, 'member_name:')) {
            $rows = self::sortCollection($rows, $sort, 'id');
        }

        return ['rows' => $rows, 'total' => $total];
    }

    private static function fetchLoanPaymentRowsSql(int $fundId, array $parsed, ?string $sort, ?array $pageSpec): array
    {
        $query = self::loanPaymentsQuery($fundId, $parsed)->with(['member:id,full_name', 'loan:id,loan_number'])
            ->when($parsed['voucher_id'], fn (Builder $q, int $id) => $q->whereKey($id));
        $total = (clone $query)->count();
        self::applySqlSort($query, $sort, [
            'voucher_number' => 'voucher_number',
            'installment_date' => 'installment_date',
            'installment_order' => 'installment_order',
            'scheduled_amount' => 'scheduled_amount',
            'collected_amount' => 'collected_amount',
            'remaining_balance' => 'remaining_balance',
        ], 'installment_date', 'desc');

        if ($pageSpec) {
            $query->forPage(max(1, (int) ($pageSpec['page'] ?? 1)), max(1, (int) ($pageSpec['per_page'] ?? 25)));
        }

        $rows = $query->get()->map(fn (LoanFundLoanPayment $p): array => [
            'id' => $p->id,
            'voucher_number' => (string) ($p->voucher_number ?? '—'),
            'loan_id' => (int) $p->loan_fund_loan_id,
            'loan_number' => (string) ($p->loan?->loan_number ?? '—'),
            'member_id' => (int) $p->loan_fund_member_id,
            'member_name' => (string) ($p->member?->full_name ?? '—'),
            'installment_date' => $p->installment_date?->toDateString() ?? '—',
            'installment_order' => (int) $p->installment_order,
            'scheduled_amount' => self::fromCents(self::toCents($p->scheduled_amount)),
            'collected_amount' => self::fromCents(self::toCents($p->collected_amount)),
            'remaining_balance' => self::fromCents(self::toCents($p->remaining_balance)),
            'is_closed' => (bool) $p->is_closed,
            'notes' => (string) ($p->notes ?? ''),
        ])->values();

        if ($sort && (str_starts_with($sort, 'member_name:') || str_starts_with($sort, 'loan_number:'))) {
            $rows = self::sortCollection($rows, $sort, 'id');
        }

        return ['rows' => $rows, 'total' => $total];
    }

    private static function buildDiagnostics(
        array $liquiditySummary,
        int $memberPaidMismatchCount,
        int $loanPaidMismatchCount,
        int $manualClosedWithRemainingCount,
    ): array {
        $diagnostics = [];
        if ($liquiditySummary['fund_has_deficit']) {
            $diagnostics[] = __('funds.loan_statement.diagnostics.fund_deficit', [
                'amount' => number_format($liquiditySummary['fund_net_balance'], 2),
            ]);
        }
        if ($liquiditySummary['unpaid_with_amount_count'] > 0) {
            $diagnostics[] = __('funds.loan_statement.diagnostics.unpaid_with_amount', [
                'count' => $liquiditySummary['unpaid_with_amount_count'],
            ]);
            if (abs($liquiditySummary['fund_available_for_lending'] - max(0.0, $liquiditySummary['fund_net_balance'])) > 0.01) {
                $diagnostics[] = __('funds.loan_statement.diagnostics.liquidity_unpaid_diff', [
                    'lending' => number_format($liquiditySummary['fund_available_for_lending'], 2),
                    'net' => number_format($liquiditySummary['fund_net_balance'], 2),
                ]);
            }
        }
        if ($memberPaidMismatchCount > 0) {
            $diagnostics[] = __('funds.loan_statement.diagnostics.member_paid_mismatch', ['count' => $memberPaidMismatchCount]);
        }
        if ($loanPaidMismatchCount > 0) {
            $diagnostics[] = __('funds.loan_statement.diagnostics.loan_paid_mismatch', ['count' => $loanPaidMismatchCount]);
        }
        if ($manualClosedWithRemainingCount > 0) {
            $diagnostics[] = __('funds.loan_statement.diagnostics.manual_closed_with_remaining', ['count' => $manualClosedWithRemainingCount]);
        }

        return $diagnostics;
    }

    private static function applySqlSort(Builder $query, ?string $sort, array $columnMap, string $defaultCol, string $defaultDir): void
    {
        if (is_string($sort) && str_contains($sort, ':')) {
            [$col, $dir] = explode(':', $sort, 2);
            if (isset($columnMap[$col]) && in_array($dir, ['asc', 'desc'], true)) {
                $query->orderBy($columnMap[$col], $dir)->orderBy('id', 'asc');

                return;
            }
        }

        $query->orderBy($defaultCol, $defaultDir)->orderBy('id', 'asc');
    }

    private static function sortCollection(Collection $rows, ?string $sort, string $tieBreaker): Collection
    {
        if (! is_string($sort) || ! str_contains($sort, ':')) {
            return $rows->values();
        }

        [$col, $dir] = explode(':', $sort, 2);
        $descending = $dir === 'desc';

        return $rows->sort(function (array $a, array $b) use ($col, $descending, $tieBreaker): int {
            $va = $a[$col] ?? '';
            $vb = $b[$col] ?? '';
            $cmp = (is_numeric($va) && is_numeric($vb)) ? (((float) $va) <=> ((float) $vb)) : strcmp((string) $va, (string) $vb);
            if ($cmp === 0) {
                return strcmp((string) ($a[$tieBreaker] ?? ''), (string) ($b[$tieBreaker] ?? ''));
            }

            return $descending ? -$cmp : $cmp;
        })->values();
    }

    private static function parseDate(?string $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', trim($value))->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function toCents(mixed $amount): int
    {
        return LoanFundInstallmentScheduleService::toCents($amount);
    }

    public static function fromCents(int $cents): float
    {
        return LoanFundInstallmentScheduleService::fromCents($cents);
    }
}
