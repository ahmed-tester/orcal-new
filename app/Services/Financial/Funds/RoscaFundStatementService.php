<?php

namespace App\Services\Financial\Funds;

use App\Enums\FundPaymentStatus;
use App\Enums\RoscaInstallmentType;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for ROSCA (RoscaFund) statement calculations,
 * SQL-backed filtering/pagination, payout turn sequence, columns, cards, presets, sorting, and PDF data.
 */
class RoscaFundStatementService
{
    public const MAX_EXPORT_ROWS = 2000;

    public const PERMISSION_VIEW_STATEMENT = 'view_rosca_fund_statement';

    /** @var array<int, string> */
    public const LEGACY_DEFAULT_SUMMARY_CARDS = [
        'total_pool_amount',
        'installments_count',
        'monthly_installment',
        'members_count',
        'start_date',
        'end_date',
        'total_collected',
        'total_remaining',
        'period_collected',
        'payouts_received',
    ];

    /** @var array<int, string> */
    public const LEGACY_DEFAULT_MEMBERS_COLUMNS = [
        'turn_order',
        'member_name',
        'phone',
        'payout_month',
        'installments_count',
        'monthly_installment',
        'total_final_amount',
        'paid_amount',
        'remaining_amount',
        'has_received_payout',
        'payout_date',
        'status',
    ];

    /**
     * @return array<int, string>
     */
    public static function defaultSummaryCards(): array
    {
        return array_keys(self::summaryCards());
    }

    public static function canAccessStatement(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isSuperAdmin()
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, self::PERMISSION_VIEW_STATEMENT);
    }

    public static function fundOptions(): array
    {
        return RoscaFund::query()
            ->orderBy('fund_name')
            ->get(['id', 'fund_number', 'fund_name'])
            ->mapWithKeys(fn (RoscaFund $f) => [$f->id => trim($f->fund_name.' ('.$f->fund_number.')')])
            ->all();
    }

    public static function memberOptions(int $fundId): array
    {
        return RoscaFundMember::query()
            ->where('rosca_fund_id', $fundId)
            ->orderBy('turn_order')
            ->orderBy('full_name')
            ->get(['id', 'turn_order', 'full_name'])
            ->mapWithKeys(fn (RoscaFundMember $m) => [
                $m->id => trim(($m->turn_order ? '#'.$m->turn_order.' - ' : '').$m->full_name),
            ])
            ->all();
    }

    public static function resolveMemberForFund(int $fundId, mixed $memberId): ?RoscaFundMember
    {
        if (! is_numeric($memberId) || (int) $memberId <= 0) {
            return null;
        }

        return RoscaFundMember::query()
            ->where('rosca_fund_id', $fundId)
            ->where('id', (int) $memberId)
            ->first();
    }

    public static function normalizeDateRange(?string $dateFrom, ?string $dateTo): array
    {
        return LoanFundStatementService::normalizeDateRange($dateFrom, $dateTo);
    }

    public static function filterTypes(): array
    {
        return [
            'all' => __('funds.rosca_statement.types.all'),
            'members' => __('funds.rosca_statement.types.members'),
            'payments' => __('funds.rosca_statement.types.payments'),
        ];
    }

    public static function presets(): array
    {
        return [
            'all' => [
                'label' => __('funds.rosca_statement.presets.all'),
                'filter_type' => 'all',
                'cards' => self::defaultSummaryCards(),
                'members' => array_keys(self::membersColumns()),
                'payments' => array_keys(self::paymentsColumns()),
            ],
            'turns' => [
                'label' => __('funds.rosca_statement.presets.turns'),
                'filter_type' => 'members',
                'cards' => ['installment_type', 'total_pool_amount', 'total_obligations', 'installments_count', 'monthly_installment', 'members_count', 'payouts_received', 'total_disbursed', 'available_balance'],
                'members' => array_keys(self::membersColumns()),
                'payments' => [],
            ],
            'payments' => [
                'label' => __('funds.rosca_statement.presets.payments'),
                'filter_type' => 'payments',
                'cards' => ['installment_type', 'total_pool_amount', 'total_obligations', 'monthly_installment', 'total_collected', 'total_disbursed', 'available_balance', 'total_remaining', 'period_collected'],
                'members' => [],
                'payments' => array_keys(self::paymentsColumns()),
            ],
        ];
    }

    public static function summaryCards(): array
    {
        return [
            'installment_type' => ['label' => __('funds.rosca_statement.cards.installment_type'), 'format' => 'text'],
            'total_pool_amount' => ['label' => __('funds.rosca_statement.cards.total_pool_amount'), 'format' => 'money'],
            'total_obligations' => ['label' => __('funds.rosca_statement.cards.total_obligations'), 'format' => 'money'],
            'installments_count' => ['label' => __('funds.rosca_statement.cards.installments_count'), 'format' => 'int'],
            'monthly_installment' => ['label' => __('funds.rosca_statement.cards.monthly_installment'), 'format' => 'text'],
            'members_count' => ['label' => __('funds.rosca_statement.cards.members_count'), 'format' => 'text'],
            'start_date' => ['label' => __('funds.rosca_statement.cards.start_date'), 'format' => 'text'],
            'end_date' => ['label' => __('funds.rosca_statement.cards.end_date'), 'format' => 'text'],
            'total_collected' => ['label' => __('funds.rosca_statement.cards.total_collected'), 'format' => 'money'],
            'total_disbursed' => ['label' => __('funds.rosca_statement.cards.total_disbursed'), 'format' => 'money'],
            'available_balance' => ['label' => __('funds.rosca_statement.cards.available_balance'), 'format' => 'money'],
            'total_remaining' => ['label' => __('funds.rosca_statement.cards.total_remaining'), 'format' => 'money'],
            'period_collected' => ['label' => __('funds.rosca_statement.cards.period_collected'), 'format' => 'money'],
            'payouts_received' => ['label' => __('funds.rosca_statement.cards.payouts_received'), 'format' => 'text'],
        ];
    }

    public static function memberSummaryCards(): array
    {
        $formats = [
            'member_installments_count' => 'int',
            'member_paid_installments' => 'int',
            'member_remaining_installments' => 'int',
            'member_monthly_installment' => 'money',
            'member_total_obligation' => 'money',
            'member_total_paid' => 'money',
            'member_remaining' => 'money',
            'member_overpayment' => 'money',
            'member_payout_status' => 'text',
            'member_payout_amount' => 'nullable_money',
            'period_collected' => 'money',
        ];

        $cards = [];
        foreach ($formats as $key => $format) {
            $cards[$key] = ['label' => __('funds.rosca_statement.cards.'.$key), 'format' => $format];
        }

        return $cards;
    }

    public static function visibleMemberCards(array $selection, ?string $dateFrom, ?string $dateTo): array
    {
        $selection = array_values(array_intersect($selection, array_keys(self::memberSummaryCards())));

        return $dateFrom || $dateTo ? $selection : array_values(array_diff($selection, ['period_collected']));
    }

    public static function membersColumns(): array
    {
        return [
            'turn_order' => ['label' => __('funds.rosca_statement.cols.turn_order'), 'sortable' => true],
            'member_name' => ['label' => __('funds.rosca_statement.cols.member_name'), 'sortable' => true],
            'phone' => ['label' => __('funds.rosca_statement.cols.phone'), 'sortable' => false],
            'payout_month' => ['label' => __('funds.rosca_statement.cols.payout_month'), 'sortable' => true],
            'installments_count' => ['label' => __('funds.rosca_statement.cols.installments_count'), 'sortable' => true],
            'monthly_installment' => ['label' => __('funds.rosca_statement.cols.monthly_installment'), 'sortable' => true],
            'total_final_amount' => ['label' => __('funds.rosca_statement.cols.total_final_amount'), 'sortable' => true],
            'paid_amount' => ['label' => __('funds.rosca_statement.cols.paid_amount'), 'sortable' => true],
            'remaining_amount' => ['label' => __('funds.rosca_statement.cols.remaining_amount'), 'sortable' => true],
            'has_received_payout' => ['label' => __('funds.rosca_statement.cols.has_received_payout'), 'sortable' => true],
            'payout_amount' => ['label' => __('funds.rosca_statement.cols.payout_amount'), 'sortable' => true],
            'payout_date' => ['label' => __('funds.rosca_statement.cols.payout_date'), 'sortable' => true],
            'status' => ['label' => __('funds.rosca_statement.cols.status'), 'sortable' => false],
        ];
    }

    public static function paymentsColumns(): array
    {
        return [
            'record_ref' => ['label' => __('funds.rosca_statement.cols.record_ref'), 'sortable' => true],
            'member_name' => ['label' => __('funds.rosca_statement.cols.member_name'), 'sortable' => true],
            'period_month' => ['label' => __('funds.rosca_statement.cols.period_month'), 'sortable' => true],
            'installment_order' => ['label' => __('funds.rosca_statement.cols.installment_order'), 'sortable' => true],
            'scheduled_amount' => ['label' => __('funds.rosca_statement.cols.scheduled_amount'), 'sortable' => true],
            'paid_amount' => ['label' => __('funds.rosca_statement.cols.paid_amount'), 'sortable' => true],
            'payment_date' => ['label' => __('funds.rosca_statement.cols.payment_date'), 'sortable' => true],
            'payment_status' => ['label' => __('funds.rosca_statement.cols.payment_status'), 'sortable' => false],
            'is_bond_closed' => ['label' => __('funds.rosca_statement.cols.is_bond_closed'), 'sortable' => false],
            'notes' => ['label' => __('funds.rosca_statement.cols.notes'), 'sortable' => false],
        ];
    }

    public static function sanitizeSelection(mixed $raw, array $allowed, bool $keyPresent = false): array
    {
        return LoanFundStatementService::sanitizeSelection($raw, $allowed, $keyPresent);
    }

    public static function encodeSelection(array $selected): string
    {
        return LoanFundStatementService::encodeSelection($selected);
    }

    public static function resolveSort(string $table, mixed $sort, array $visibleColumns): ?string
    {
        if (! is_string($sort) || ! str_contains($sort, ':')) {
            return null;
        }

        [$col, $dir] = explode(':', $sort, 2);
        $defs = match ($table) {
            'members' => self::membersColumns(),
            'payments' => self::paymentsColumns(),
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
     * Pre-load SQL row count check for PDF exports.
     */
    public static function countExportRows(RoscaFund $fund, array $filters, array $sections): int
    {
        $parsed = self::parseFilters($fund, $filters);
        $count = 0;

        if ($sections['members'] ?? false) {
            $count += RoscaFundMember::query()
                ->where('rosca_fund_id', $fund->id)
                ->when($parsed['selected_member_id'], fn (Builder $q, int $id) => $q->whereKey($id))
                ->when($parsed['payout_status'] === 'received', fn (Builder $q) => $q->where('has_received_payout', true))
                ->when($parsed['payout_status'] === 'not_received', fn (Builder $q) => $q->where('has_received_payout', false))
                ->count();
        }
        if ($sections['payments'] ?? false) {
            $count += self::hasDateFilter($parsed)
                ? self::scanPeriodPayments($fund->id, $parsed)['total']
                : self::paymentsQuery($fund->id, $parsed)->count();
        }

        return $count;
    }

    public static function buildStatement(RoscaFund $fund, array $filters = []): array
    {
        $parsed = self::parseFilters($fund, $filters);
        $sections = self::resolveRequestedSections($parsed['filter_type'], $filters['sections'] ?? null);
        $pagination = is_array($filters['pagination'] ?? null) ? $filters['pagination'] : [];
        $sorts = is_array($filters['sorts'] ?? null) ? $filters['sorts'] : [];

        $allMembers = RoscaFundMember::query()
            ->where('rosca_fund_id', $fund->id)
            ->withSum('payments as actual_paid_sum', 'paid_amount')
            ->orderBy('turn_order')
            ->orderBy('id')
            ->get();

        $memberStats = self::buildMemberRows($allMembers, $parsed['selected_member_id'], $parsed['payout_status']);
        $fundSnapshot = RoscaFundCalculator::fundSnapshot($fund->id);

        if (self::hasDateFilter($parsed)) {
            $paymentsResult = self::scanPeriodPayments($fund->id, $parsed, $sections['payments'], $sorts['payments'] ?? 'period_month:desc', $pagination['payments'] ?? null);
            $periodCollectedCents = $paymentsResult['collected_cents'];
        } else {
            $periodCollectedCents = LoanFundStatementService::toCents(self::paymentsQuery($fund->id, $parsed)->sum('paid_amount'));
            $paymentsResult = $sections['payments']
                ? self::fetchPaymentRowsSql($fund->id, $parsed, $sorts['payments'] ?? 'period_month:desc', $pagination['payments'] ?? null)
                : ['rows' => collect(), 'total' => self::paymentsQuery($fund->id, $parsed)->count()];
        }

        $sortedMembers = $sections['members']
            ? self::sortCollection($memberStats['rows'], $sorts['members'] ?? 'turn_order:asc', 'id')
            : collect();

        $selectedMember = $allMembers->firstWhere('id', $parsed['selected_member_id']);
        $diagnostics = $selectedMember
            ? self::buildMemberDiagnostics($fund, $selectedMember)
            : self::buildDiagnostics($fund, $allMembers, $memberStats, $fundSnapshot);
        $summary = self::buildSummary($fund, $allMembers, $memberStats, $fundSnapshot, $parsed['selected_member'], $periodCollectedCents);
        if ($selectedMember) {
            $summary += self::buildMemberSummary($selectedMember);
        }

        return [
            'fund' => $fund,
            'selected_member' => $parsed['selected_member'],
            'filters' => [
                'date_from' => $parsed['date_from'],
                'date_to' => $parsed['date_to'],
                'date_error' => $parsed['date_error'],
                'filter_type' => $parsed['filter_type'],
                'payment_status' => $parsed['payment_status'],
                'payout_status' => $parsed['payout_status'],
            ],
            'summary' => $summary,
            'members' => $sortedMembers,
            'payments' => $paymentsResult['rows'],
            'totals' => [
                'members' => $memberStats['rows']->count(),
                'payments' => $paymentsResult['total'],
            ],
            'diagnostics' => $diagnostics,
        ];
    }

    public static function buildVoucherData(RoscaFund $fund, array $filters): array
    {
        $parsed = self::parseFilters($fund, $filters);
        $payments = self::hasDateFilter($parsed)
            ? self::scanPeriodPayments($fund->id, $parsed, true)
            : self::fetchPaymentRowsSql($fund->id, $parsed, 'period_month:desc', null);

        return [
            'fund' => $fund,
            'selected_member' => $parsed['selected_member'],
            'payments' => $payments['rows'],
        ];
    }

    private static function parseFilters(RoscaFund $fund, array $filters): array
    {
        $range = self::normalizeDateRange($filters['date_from'] ?? null, $filters['date_to'] ?? null);
        $selectedMember = self::resolveMemberForFund($fund->id, $filters['member_id'] ?? null);
        $rawType = (string) ($filters['filter_type'] ?? 'all');

        return [
            'date_from' => $range['error'] ? null : $range['date_from'],
            'date_to' => $range['error'] ? null : $range['date_to'],
            'date_error' => $range['error'],
            'selected_member' => $selectedMember,
            'selected_member_id' => $selectedMember?->id,
            'filter_type' => array_key_exists($rawType, self::filterTypes()) ? $rawType : 'all',
            'payment_status' => is_string($filters['payment_status'] ?? null) && $filters['payment_status'] !== '' ? $filters['payment_status'] : null,
            'payout_status' => is_string($filters['payout_status'] ?? null) && $filters['payout_status'] !== '' ? $filters['payout_status'] : null,
            'voucher_id' => $filters['voucher_id'] ?? null,
        ];
    }

    private static function resolveRequestedSections(string $filterType, mixed $explicit): array
    {
        $defaults = [
            'members' => in_array($filterType, ['all', 'members'], true),
            'payments' => in_array($filterType, ['all', 'payments'], true),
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

    private static function paymentsQuery(int $fundId, array $parsed): Builder
    {
        return RoscaFundPayment::query()
            ->where('rosca_fund_id', $fundId)
            ->when($parsed['selected_member_id'], fn (Builder $q, int $id) => $q->where('rosca_fund_member_id', $id))
            ->when($parsed['payment_status'], fn (Builder $q, string $s) => $q->where('payment_status', $s))
            ->when($parsed['voucher_id'], fn (Builder $q, int $id) => $q->whereKey($id));
    }

    private static function hasDateFilter(array $parsed): bool
    {
        return $parsed['date_from'] !== null || $parsed['date_to'] !== null;
    }

    /** Stream ledger-bearing vouchers on SQLite and MariaDB without JSON_TABLE or unbounded export rows. */
    private static function scanPeriodPayments(int $fundId, array $parsed, bool $includeRows = false, ?string $sort = 'period_month:desc', ?array $pageSpec = null): array
    {
        $query = self::paymentsQuery($fundId, $parsed);
        $query->where(function (Builder $q) use ($parsed): void {
            $q->whereNotNull('metadata->'.RoscaPaymentHistory::KEY)
                ->orWhereNotNull('metadata->audit_log')
                ->orWhere(function (Builder $legacy) use ($parsed): void {
                    $legacy->whereNotNull('payment_date')
                        ->when($parsed['date_from'], fn (Builder $b, string $date) => $b->whereDate('payment_date', '>=', $date))
                        ->when($parsed['date_to'], fn (Builder $b, string $date) => $b->whereDate('payment_date', '<=', $date));
                });
        });
        if ($includeRows) {
            $query->with('member:id,full_name');
        } else {
            $query->select(['id', 'paid_amount', 'payment_date', 'received_by', 'metadata']);
        }

        $offset = $pageSpec ? (max(1, (int) ($pageSpec['page'] ?? 1)) - 1) * max(1, (int) ($pageSpec['per_page'] ?? 25)) : 0;
        $limit = $pageSpec ? max(1, (int) ($pageSpec['per_page'] ?? 25)) : self::MAX_EXPORT_ROWS;
        $keep = $offset + $limit;
        $rows = collect();
        $total = $collected = 0;
        $sort = $sort ?: 'period_month:desc';
        $sort = str_replace(['record_ref:', 'payment_date:'], ['id:', 'payment_date_sort:'], $sort);

        foreach ($query->lazyById(250) as $payment) {
            $receipts = RoscaPaymentHistory::inPeriod($payment, $parsed['date_from'], $parsed['date_to']);
            $date = $payment->payment_date?->toDateString();
            $legacyZeroInRange = RoscaFundCalculator::toCents($payment->paid_amount) === 0 && $date !== null
                && (! $parsed['date_from'] || $date >= $parsed['date_from']) && (! $parsed['date_to'] || $date <= $parsed['date_to']);
            if ($receipts === [] && ! $legacyZeroInRange) {
                continue;
            }

            $total++;
            $collected += array_sum(array_column($receipts, 'amount_cents'));
            if ($includeRows) {
                $rows->push(self::paymentRow($payment, $receipts));
                if ($rows->count() >= $keep + 250) {
                    $rows = self::sortCollection($rows, $sort, 'id')->take($keep);
                }
            }
        }

        if ($includeRows && ! $pageSpec && $total > $limit) {
            throw ValidationException::withMessages([
                'payments' => __('funds.print.export_limit_exceeded', ['count' => $total, 'max' => $limit]),
            ]);
        }

        return ['rows' => self::sortCollection($rows, $sort, 'id')->slice($offset, $limit)->values(), 'total' => $total, 'collected_cents' => $collected];
    }

    private static function buildMemberRows(Collection $allMembers, ?int $selectedMemberId, ?string $payoutStatusFilter): array
    {
        $memberPaidMismatchCount = 0;
        $paidExceedsObligationCount = 0;
        $totalMonthlyAllMembersCents = 0;
        $totalObligationsAllCents = 0;

        foreach ($allMembers as $m) {
            $totalMonthlyAllMembersCents += LoanFundStatementService::toCents($m->monthly_installment);
            $obligationCents = LoanFundStatementService::toCents($m->total_final_amount);
            $totalObligationsAllCents += $obligationCents;
            $actualPaidCents = LoanFundStatementService::toCents($m->actual_paid_sum ?? 0);
            if (abs(LoanFundStatementService::toCents($m->paid_amount) - $actualPaidCents) > 1) {
                $memberPaidMismatchCount++;
            }
            if ($actualPaidCents > $obligationCents) {
                $paidExceedsObligationCount++;
            }
        }

        $scopedMembers = $allMembers->filter(function (RoscaFundMember $m) use ($selectedMemberId, $payoutStatusFilter): bool {
            if ($selectedMemberId && (int) $m->id !== $selectedMemberId) {
                return false;
            }
            if ($payoutStatusFilter === 'received' && ! $m->has_received_payout) {
                return false;
            }
            if ($payoutStatusFilter === 'not_received' && $m->has_received_payout) {
                return false;
            }

            return true;
        })->values();

        $rows = collect();
        $totalActualPaidCents = 0;
        $totalRemainingCents = 0;
        $totalScopedObligationsCents = 0;

        foreach ($scopedMembers as $member) {
            $actualPaidCents = LoanFundStatementService::toCents($member->actual_paid_sum ?? 0);
            $totalObligationCents = LoanFundStatementService::toCents($member->total_final_amount);
            $remainingCents = max(0, $totalObligationCents - $actualPaidCents);
            $totalActualPaidCents += $actualPaidCents;
            $totalRemainingCents += $remainingCents;
            $totalScopedObligationsCents += $totalObligationCents;

            $hasConfirmedPayout = (bool) $member->has_received_payout && $member->payout_amount !== null;
            $isUnsettledLegacy = (bool) $member->has_received_payout && $member->payout_amount === null;
            $payoutAmountVal = $hasConfirmedPayout ? LoanFundStatementService::fromCents(LoanFundStatementService::toCents($member->payout_amount)) : null;
            $payoutAmountDisplay = match (true) {
                $hasConfirmedPayout => number_format((float) $payoutAmountVal, 2),
                $isUnsettledLegacy => __('funds.rosca_statement.labels.unsettled_legacy'),
                default => '—',
            };

            $statusKey = (string) ($member->status ?? 'active');
            $rows->push([
                'id' => $member->id,
                'turn_order' => (int) ($member->turn_order ?? 0),
                'member_name' => (string) $member->full_name,
                'national_id' => (string) ($member->national_id ?? '—'),
                'phone' => (string) ($member->phone ?? '—'),
                'payout_month' => $member->payout_month?->format('Y-m') ?? '—',
                'installments_count' => (int) $member->installments_count,
                'monthly_installment' => LoanFundStatementService::fromCents(LoanFundStatementService::toCents($member->monthly_installment)),
                'total_final_amount' => LoanFundStatementService::fromCents($totalObligationCents),
                'paid_amount' => LoanFundStatementService::fromCents($actualPaidCents),
                'remaining_amount' => LoanFundStatementService::fromCents($remainingCents),
                'has_received_payout' => (bool) $member->has_received_payout,
                'has_received_payout_label' => $member->has_received_payout ? __('funds.filters.received') : __('funds.filters.not_received'),
                'payout_amount' => $payoutAmountVal,
                'payout_amount_display' => $payoutAmountDisplay,
                'payout_is_unsettled' => $isUnsettledLegacy,
                'payout_date' => $member->has_received_payout ? ($member->payout_date?->toDateString() ?? '—') : '—',
                'status' => $statusKey,
                'status_label' => __('funds.enums.general_status.'.$statusKey),
            ]);
        }

        return [
            'rows' => $rows,
            'scoped_members' => $scopedMembers,
            'member_paid_mismatch_count' => $memberPaidMismatchCount,
            'paid_exceeds_obligation_count' => $paidExceedsObligationCount,
            'total_monthly_all_cents' => $totalMonthlyAllMembersCents,
            'total_obligations_all_cents' => $totalObligationsAllCents,
            'total_scoped_obligations_cents' => $totalScopedObligationsCents,
            'total_actual_paid_cents' => $totalActualPaidCents,
            'total_remaining_cents' => $totalRemainingCents,
        ];
    }

    private static function fetchPaymentRowsSql(int $fundId, array $parsed, ?string $sort, ?array $pageSpec): array
    {
        $query = self::paymentsQuery($fundId, $parsed)->with('member:id,full_name');
        $total = (clone $query)->count();

        $colMap = [
            'record_ref' => 'id',
            'period_month' => 'period_month',
            'installment_order' => 'installment_order',
            'scheduled_amount' => 'scheduled_amount',
            'paid_amount' => 'paid_amount',
            'payment_date' => 'payment_date',
        ];
        if (is_string($sort) && str_contains($sort, ':')) {
            [$col, $dir] = explode(':', $sort, 2);
            if (isset($colMap[$col]) && in_array($dir, ['asc', 'desc'], true)) {
                $query->orderBy($colMap[$col], $dir)->orderBy('id', 'asc');
            } else {
                $query->orderByDesc('period_month')->orderBy('id', 'asc');
            }
        } else {
            $query->orderByDesc('period_month')->orderBy('id', 'asc');
        }

        if ($pageSpec) {
            $query->forPage(max(1, (int) ($pageSpec['page'] ?? 1)), max(1, (int) ($pageSpec['per_page'] ?? 25)));
        }

        $rows = $query->get()->map(fn (RoscaFundPayment $p): array => self::paymentRow($p))->values();

        if ($sort && str_starts_with($sort, 'member_name:')) {
            $rows = self::sortCollection($rows, $sort, 'id');
        }

        return ['rows' => $rows, 'total' => $total];
    }

    private static function paymentRow(RoscaFundPayment $p, ?array $periodReceipts = null): array
    {
        $statusVal = $p->payment_status instanceof FundPaymentStatus ? $p->payment_status->value : (string) $p->payment_status;
        $receipts = $periodReceipts ?? RoscaPaymentHistory::receipts($p);
        $dates = array_values(array_unique(array_filter(array_column($receipts, 'date'))));
        sort($dates);
        $displayDate = $dates ? implode(', ', $dates) : ($p->payment_date?->toDateString() ?? '—');

        return [
            'id' => $p->id,
            'record_ref' => '#'.$p->id,
            'member_id' => (int) $p->rosca_fund_member_id,
            'member_name' => (string) ($p->member?->full_name ?? '—'),
            'period_month' => $p->period_month?->format('Y-m-d') ?? '—',
            'installment_order' => (int) $p->installment_order,
            'scheduled_amount' => LoanFundStatementService::fromCents(LoanFundStatementService::toCents($p->scheduled_amount)),
            'paid_amount' => LoanFundStatementService::fromCents($periodReceipts === null ? LoanFundStatementService::toCents($p->paid_amount) : array_sum(array_column($periodReceipts, 'amount_cents'))),
            'payment_date' => $displayDate,
            'payment_date_sort' => $dates ? end($dates) : ($p->payment_date?->toDateString() ?? '—'),
            'collection_receipts' => $receipts,
            'payment_status' => $statusVal,
            'payment_status_label' => __('funds.enums.payment_status.'.$statusVal),
            'is_bond_closed' => (bool) $p->is_bond_closed,
            'is_bond_closed_label' => $p->is_bond_closed ? __('funds.filters.closed') : __('funds.filters.open'),
            'notes' => (string) ($p->notes ?? ''),
        ];
    }

    private static function buildDiagnostics(RoscaFund $fund, Collection $allMembers, array $memberStats, array $fundSnapshot): array
    {
        $duplicateTurns = $allMembers->pluck('turn_order')->filter(fn ($t) => $t !== null && (int) $t > 0)->countBy()->filter(fn ($cnt) => $cnt > 1)->isNotEmpty();
        $missingPaymentDatesCount = RoscaFundPayment::query()
            ->where('rosca_fund_id', $fund->id)
            ->where('paid_amount', '>', 0)
            ->whereNull('payment_date')
            ->count();

        $diagnostics = [];
        if ($fund->isLegacyUntyped()) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.untyped_legacy_fund');
        }
        if ($fundSnapshot['unsettled_legacy_payouts_count'] > 0) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.unsettled_legacy_payouts', [
                'count' => $fundSnapshot['unsettled_legacy_payouts_count'],
            ]);
        }
        if ($fundSnapshot['cross_fund_payment_mismatch_count'] > 0) {
            $diagnostics[] = __('funds.rosca_funds.validation.cross_fund_payment_mismatch', [
                'count' => $fundSnapshot['cross_fund_payment_mismatch_count'],
            ]);
        }
        if ($fundSnapshot['is_balance_reliable'] && $fundSnapshot['available_balance_cents'] < 0) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.fund_balance_deficit', [
                'amount' => number_format(LoanFundStatementService::fromCents($fundSnapshot['available_balance_cents']), 2),
            ]);
        }
        if ($duplicateTurns) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.duplicate_turn_order');
        }
        if ($missingPaymentDatesCount > 0) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.missing_payment_dates', ['count' => $missingPaymentDatesCount]);
        }
        if ($memberStats['member_paid_mismatch_count'] > 0) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.member_paid_mismatch', ['count' => $memberStats['member_paid_mismatch_count']]);
        }
        if ($memberStats['paid_exceeds_obligation_count'] > 0) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.paid_exceeds_obligation', ['count' => $memberStats['paid_exceeds_obligation_count']]);
        }
        if ((int) $fund->members_count > 0 && $allMembers->count() !== (int) $fund->members_count) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.planned_vs_actual_members', [
                'actual' => $allMembers->count(),
                'planned' => (int) $fund->members_count,
            ]);
        }

        return $diagnostics;
    }

    private static function buildMemberDiagnostics(RoscaFund $fund, RoscaFundMember $member): array
    {
        $diagnostics = [];
        $paid = LoanFundStatementService::toCents($member->actual_paid_sum ?? 0);
        $missingDates = $member->payments()->where('paid_amount', '>', 0)->whereNull('payment_date')->count();
        $mismatches = $member->payments()->where('rosca_fund_id', '!=', $fund->id)->count();

        if ($member->has_received_payout && $member->payout_amount === null) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.unsettled_legacy_payouts', ['count' => 1]);
        }
        if ($mismatches > 0) {
            $diagnostics[] = __('funds.rosca_funds.validation.cross_fund_payment_mismatch', ['count' => $mismatches]);
        }
        if ($missingDates > 0) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.missing_payment_dates', ['count' => $missingDates]);
        }
        if (abs(LoanFundStatementService::toCents($member->paid_amount) - $paid) > 1) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.member_paid_mismatch', ['count' => 1]);
        }
        if ($paid > LoanFundStatementService::toCents($member->total_final_amount)) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.paid_exceeds_obligation', ['count' => 1]);
        }

        return $diagnostics;
    }

    private static function buildMemberSummary(RoscaFundMember $member): array
    {
        $count = max(0, (int) $member->installments_count);
        $monthly = LoanFundStatementService::toCents($member->monthly_installment);
        $obligation = LoanFundStatementService::toCents($member->total_final_amount);
        $paid = LoanFundStatementService::toCents($member->actual_paid_sum ?? 0);
        $completed = $monthly > 0 ? min($count, intdiv(max(0, $paid), $monthly)) : 0;
        $payoutDate = $member->has_received_payout ? $member->payout_date : $member->payout_month;
        $status = $member->has_received_payout ? __('funds.filters.received') : __('funds.filters.not_received');

        return [
            'member_installments_count' => $count,
            'member_paid_installments' => $completed,
            'member_remaining_installments' => $count - $completed,
            'member_monthly_installment' => LoanFundStatementService::fromCents($monthly),
            'member_total_obligation' => LoanFundStatementService::fromCents($obligation),
            'member_total_paid' => LoanFundStatementService::fromCents($paid),
            'member_remaining' => LoanFundStatementService::fromCents(max(0, $obligation - $paid)),
            'member_overpayment' => LoanFundStatementService::fromCents(max(0, $paid - $obligation)),
            'member_payout_status' => $status.($payoutDate ? ' - '.$payoutDate->toDateString() : ''),
            'member_payout_amount' => $member->has_received_payout && $member->payout_amount !== null
                ? LoanFundStatementService::fromCents(LoanFundStatementService::toCents($member->payout_amount))
                : null,
            'member_payment_progress' => $obligation > 0 ? min(100, max(0, $paid / $obligation * 100)) : 0,
        ];
    }

    private static function buildSummary(
        RoscaFund $fund,
        Collection $allMembers,
        array $memberStats,
        array $fundSnapshot,
        ?RoscaFundMember $selectedMember,
        int $periodCollectedCents,
    ): array {
        $receivedCount = $memberStats['scoped_members']->where('has_received_payout', true)->count();
        $pendingCount = $memberStats['scoped_members']->count() - $receivedCount;

        $installmentTypeLabel = match ($fund->installment_type) {
            RoscaInstallmentType::FIXED => __('funds.enums.installment_type.fixed'),
            RoscaInstallmentType::VARIABLE => __('funds.enums.installment_type.variable'),
            default => __('funds.enums.installment_type.untyped'),
        };

        $monthlyDisplay = match (true) {
            $selectedMember !== null => number_format((float) $selectedMember->monthly_installment, 2).' '.__('funds.print.sar'),
            $fund->isVariable() => number_format(LoanFundStatementService::fromCents($memberStats['total_monthly_all_cents']), 2).' '.__('funds.print.sar').' ('.__('funds.enums.installment_type.variable').')',
            default => number_format(LoanFundStatementService::fromCents($memberStats['total_monthly_all_cents']), 2).' / '.number_format((float) $fund->monthly_installment, 2).' '.__('funds.print.sar'),
        };

        $poolAmount = $fund->isVariable()
            ? LoanFundStatementService::fromCents($memberStats['total_monthly_all_cents'])
            : LoanFundStatementService::fromCents(LoanFundStatementService::toCents($fund->total_pool_amount));

        return [
            'installment_type' => $installmentTypeLabel,
            'installment_type_key' => $fund->installment_type?->value,
            'total_pool_amount' => $poolAmount,
            'total_obligations' => LoanFundStatementService::fromCents($memberStats['total_obligations_all_cents']),
            'installments_count' => $selectedMember ? (int) $selectedMember->installments_count : (int) $fund->members_count,
            'monthly_installment' => $monthlyDisplay,
            'monthly_installment_all' => LoanFundStatementService::fromCents($memberStats['total_monthly_all_cents']),
            'monthly_installment_default' => $fund->isVariable() ? null : LoanFundStatementService::fromCents(LoanFundStatementService::toCents($fund->monthly_installment)),
            'members_count' => $allMembers->count().' / '.(int) $fund->members_count,
            'actual_members_count' => $allMembers->count(),
            'planned_members_count' => (int) $fund->members_count,
            'start_date' => $fund->start_date?->toDateString() ?? '—',
            'end_date' => $fund->end_date?->toDateString() ?? '—',
            'total_collected' => LoanFundStatementService::fromCents($memberStats['total_actual_paid_cents']),
            'fund_total_collected' => LoanFundStatementService::fromCents($fundSnapshot['total_collected_cents']),
            'total_disbursed' => LoanFundStatementService::fromCents($fundSnapshot['total_disbursed_cents']),
            'available_balance' => LoanFundStatementService::fromCents($fundSnapshot['available_balance_cents']),
            'is_balance_reliable' => $fundSnapshot['is_balance_reliable'],
            'unsettled_legacy_payouts_count' => $fundSnapshot['unsettled_legacy_payouts_count'],
            'cross_fund_payment_mismatch_count' => $fundSnapshot['cross_fund_payment_mismatch_count'],
            'total_remaining' => LoanFundStatementService::fromCents($memberStats['total_remaining_cents']),
            'period_collected' => LoanFundStatementService::fromCents($periodCollectedCents),
            'payouts_received' => $receivedCount.' / '.$pendingCount,
            'payouts_received_count' => $receivedCount,
            'payouts_pending_count' => $pendingCount,
        ];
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

            if (is_bool($va) && is_bool($vb)) {
                $cmp = ((int) $va) <=> ((int) $vb);
            } elseif (is_numeric($va) && is_numeric($vb)) {
                $cmp = ((float) $va) <=> ((float) $vb);
            } else {
                $cmp = strcmp((string) $va, (string) $vb);
            }

            if ($cmp === 0) {
                return strcmp((string) ($a[$tieBreaker] ?? ''), (string) ($b[$tieBreaker] ?? ''));
            }

            return $descending ? -$cmp : $cmp;
        })->values();
    }
}
