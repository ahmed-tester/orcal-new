<?php

namespace App\Services\Financial\Funds;

use App\Enums\FundPaymentStatus;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Single source of truth for ROSCA (RoscaFund) statement calculations,
 * SQL-backed filtering/pagination, payout turn sequence, columns, cards, presets, sorting, and PDF data.
 */
class RoscaFundStatementService
{
    public const MAX_EXPORT_ROWS = 2000;

    public const PERMISSION_VIEW_STATEMENT = 'view_rosca_fund_statement';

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
                'cards' => array_keys(self::summaryCards()),
                'members' => array_keys(self::membersColumns()),
                'payments' => array_keys(self::paymentsColumns()),
            ],
            'turns' => [
                'label' => __('funds.rosca_statement.presets.turns'),
                'filter_type' => 'members',
                'cards' => ['total_pool_amount', 'installments_count', 'monthly_installment', 'members_count', 'start_date', 'end_date', 'payouts_received'],
                'members' => array_keys(self::membersColumns()),
                'payments' => [],
            ],
            'payments' => [
                'label' => __('funds.rosca_statement.presets.payments'),
                'filter_type' => 'payments',
                'cards' => ['total_pool_amount', 'monthly_installment', 'total_collected', 'total_remaining', 'period_collected'],
                'members' => [],
                'payments' => array_keys(self::paymentsColumns()),
            ],
        ];
    }

    public static function summaryCards(): array
    {
        return [
            'total_pool_amount' => ['label' => __('funds.rosca_statement.cards.total_pool_amount'), 'format' => 'money'],
            'installments_count' => ['label' => __('funds.rosca_statement.cards.installments_count'), 'format' => 'int'],
            'monthly_installment' => ['label' => __('funds.rosca_statement.cards.monthly_installment'), 'format' => 'text'],
            'members_count' => ['label' => __('funds.rosca_statement.cards.members_count'), 'format' => 'text'],
            'start_date' => ['label' => __('funds.rosca_statement.cards.start_date'), 'format' => 'text'],
            'end_date' => ['label' => __('funds.rosca_statement.cards.end_date'), 'format' => 'text'],
            'total_collected' => ['label' => __('funds.rosca_statement.cards.total_collected'), 'format' => 'money'],
            'total_remaining' => ['label' => __('funds.rosca_statement.cards.total_remaining'), 'format' => 'money'],
            'period_collected' => ['label' => __('funds.rosca_statement.cards.period_collected'), 'format' => 'money'],
            'payouts_received' => ['label' => __('funds.rosca_statement.cards.payouts_received'), 'format' => 'text'],
        ];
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
            $count += self::paymentsQuery($fund->id, $parsed)->count();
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
        $periodCollectedCents = LoanFundStatementService::toCents(self::paymentsQuery($fund->id, $parsed)->sum('paid_amount'));

        $paymentsResult = $sections['payments']
            ? self::fetchPaymentRowsSql($fund->id, $parsed, $sorts['payments'] ?? 'period_month:desc', $pagination['payments'] ?? null)
            : ['rows' => collect(), 'total' => self::paymentsQuery($fund->id, $parsed)->count()];

        $sortedMembers = $sections['members']
            ? self::sortCollection($memberStats['rows'], $sorts['members'] ?? 'turn_order:asc', 'id')
            : collect();

        $diagnostics = self::buildDiagnostics($fund, $allMembers, $memberStats['member_paid_mismatch_count']);
        $summary = self::buildSummary($fund, $allMembers, $memberStats, $parsed['selected_member'], $periodCollectedCents);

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
        $payments = self::fetchPaymentRowsSql($fund->id, $parsed, 'period_month:desc', null);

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
        $query = RoscaFundPayment::query()
            ->where('rosca_fund_id', $fundId)
            ->when($parsed['selected_member_id'], fn (Builder $q, int $id) => $q->where('rosca_fund_member_id', $id))
            ->when($parsed['payment_status'], fn (Builder $q, string $s) => $q->where('payment_status', $s));

        if ($parsed['date_from'] !== null || $parsed['date_to'] !== null) {
            $query->whereNotNull('payment_date');
            if ($parsed['date_from'] !== null) {
                $query->whereDate('payment_date', '>=', $parsed['date_from']);
            }
            if ($parsed['date_to'] !== null) {
                $query->whereDate('payment_date', '<=', $parsed['date_to']);
            }
        }

        return $query;
    }

    private static function buildMemberRows(Collection $allMembers, ?int $selectedMemberId, ?string $payoutStatusFilter): array
    {
        $memberPaidMismatchCount = 0;
        $totalMonthlyAllMembersCents = 0;

        foreach ($allMembers as $m) {
            $totalMonthlyAllMembersCents += LoanFundStatementService::toCents($m->monthly_installment);
            $actualPaidCents = LoanFundStatementService::toCents($m->actual_paid_sum ?? 0);
            if (abs(LoanFundStatementService::toCents($m->paid_amount) - $actualPaidCents) > 1) {
                $memberPaidMismatchCount++;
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

        foreach ($scopedMembers as $member) {
            $actualPaidCents = LoanFundStatementService::toCents($member->actual_paid_sum ?? 0);
            $totalObligationCents = LoanFundStatementService::toCents($member->total_final_amount);
            $remainingCents = max(0, $totalObligationCents - $actualPaidCents);
            $totalActualPaidCents += $actualPaidCents;
            $totalRemainingCents += $remainingCents;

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
                'payout_date' => $member->payout_date?->toDateString() ?? '—',
                'status' => $statusKey,
                'status_label' => __('funds.enums.general_status.'.$statusKey),
            ]);
        }

        return [
            'rows' => $rows,
            'scoped_members' => $scopedMembers,
            'member_paid_mismatch_count' => $memberPaidMismatchCount,
            'total_monthly_all_cents' => $totalMonthlyAllMembersCents,
            'total_actual_paid_cents' => $totalActualPaidCents,
            'total_remaining_cents' => $totalRemainingCents,
        ];
    }

    private static function fetchPaymentRowsSql(int $fundId, array $parsed, ?string $sort, ?array $pageSpec): array
    {
        $query = self::paymentsQuery($fundId, $parsed)->with('member:id,full_name')
            ->when($parsed['voucher_id'], fn (Builder $q, int $id) => $q->whereKey($id));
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

        $rows = $query->get()->map(function (RoscaFundPayment $p): array {
            $statusVal = $p->payment_status instanceof FundPaymentStatus ? $p->payment_status->value : (string) $p->payment_status;

            return [
                'id' => $p->id,
                'record_ref' => '#'.$p->id,
                'member_id' => (int) $p->rosca_fund_member_id,
                'member_name' => (string) ($p->member?->full_name ?? '—'),
                'period_month' => $p->period_month?->format('Y-m') ?? '—',
                'installment_order' => (int) $p->installment_order,
                'scheduled_amount' => LoanFundStatementService::fromCents(LoanFundStatementService::toCents($p->scheduled_amount)),
                'paid_amount' => LoanFundStatementService::fromCents(LoanFundStatementService::toCents($p->paid_amount)),
                'payment_date' => $p->payment_date?->toDateString() ?? '—',
                'payment_status' => $statusVal,
                'payment_status_label' => __('funds.enums.payment_status.'.$statusVal),
                'is_bond_closed' => (bool) $p->is_bond_closed,
                'is_bond_closed_label' => $p->is_bond_closed ? __('funds.filters.closed') : __('funds.filters.open'),
                'notes' => (string) ($p->notes ?? ''),
            ];
        })->values();

        if ($sort && str_starts_with($sort, 'member_name:')) {
            $rows = self::sortCollection($rows, $sort, 'id');
        }

        return ['rows' => $rows, 'total' => $total];
    }

    private static function buildDiagnostics(RoscaFund $fund, Collection $allMembers, int $memberPaidMismatchCount): array
    {
        $duplicateTurns = $allMembers->pluck('turn_order')->filter(fn ($t) => $t !== null && (int) $t > 0)->countBy()->filter(fn ($cnt) => $cnt > 1)->isNotEmpty();
        $missingPaymentDatesCount = RoscaFundPayment::query()
            ->where('rosca_fund_id', $fund->id)
            ->where('paid_amount', '>', 0)
            ->whereNull('payment_date')
            ->count();

        $diagnostics = [];
        if ($duplicateTurns) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.duplicate_turn_order');
        }
        if ($missingPaymentDatesCount > 0) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.missing_payment_dates', ['count' => $missingPaymentDatesCount]);
        }
        if ($memberPaidMismatchCount > 0) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.member_paid_mismatch', ['count' => $memberPaidMismatchCount]);
        }
        if ((int) $fund->members_count > 0 && $allMembers->count() !== (int) $fund->members_count) {
            $diagnostics[] = __('funds.rosca_statement.diagnostics.planned_vs_actual_members', [
                'actual' => $allMembers->count(),
                'planned' => (int) $fund->members_count,
            ]);
        }

        return $diagnostics;
    }

    private static function buildSummary(
        RoscaFund $fund,
        Collection $allMembers,
        array $memberStats,
        ?RoscaFundMember $selectedMember,
        int $periodCollectedCents,
    ): array {
        $receivedCount = $memberStats['scoped_members']->where('has_received_payout', true)->count();
        $pendingCount = $memberStats['scoped_members']->count() - $receivedCount;
        $monthlyDisplay = $selectedMember
            ? number_format((float) $selectedMember->monthly_installment, 2).' '.__('funds.print.sar')
            : number_format(LoanFundStatementService::fromCents($memberStats['total_monthly_all_cents']), 2).' / '.number_format((float) $fund->monthly_installment, 2).' '.__('funds.print.sar');

        return [
            'total_pool_amount' => LoanFundStatementService::fromCents(LoanFundStatementService::toCents($fund->total_pool_amount)),
            'installments_count' => $selectedMember ? (int) $selectedMember->installments_count : (int) $fund->members_count,
            'monthly_installment' => $monthlyDisplay,
            'monthly_installment_all' => LoanFundStatementService::fromCents($memberStats['total_monthly_all_cents']),
            'monthly_installment_default' => LoanFundStatementService::fromCents(LoanFundStatementService::toCents($fund->monthly_installment)),
            'members_count' => $allMembers->count().' / '.(int) $fund->members_count,
            'actual_members_count' => $allMembers->count(),
            'planned_members_count' => (int) $fund->members_count,
            'start_date' => $fund->start_date?->toDateString() ?? '—',
            'end_date' => $fund->end_date?->toDateString() ?? '—',
            'total_collected' => LoanFundStatementService::fromCents($memberStats['total_actual_paid_cents']),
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
