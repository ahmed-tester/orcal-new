<?php

namespace App\Services\Financial\Funds\Deletion;

use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Services\Financial\Funds\RoscaFundCalculator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only analyzer for Super Admin permanent deletion previews across all ROSCA scopes.
 */
class RoscaDeletionPreviewBuilder
{
    public const SCOPE_FUNDS = 'funds';

    public const SCOPE_FUND_PAYMENTS = 'fund_payments';

    public const SCOPE_MEMBERS = 'members';

    public const SCOPE_PAYMENTS = 'payments';

    public const PREVIEW_ITEMS_LIMIT = 20;

    /**
     * @param  array<int|string>  $fundIds
     * @return array<string, mixed>
     */
    public static function forFunds(array $fundIds, bool $forUpdate = false, ?int $actorId = null): array
    {
        $requestedIds = self::normalizeIds($fundIds);
        $funds = self::loadFunds($requestedIds, $forUpdate);
        $missingIds = array_values(array_diff($requestedIds, $funds->keys()->all()));

        $affectedFundIds = $funds->keys()->all();
        $members = self::loadFundMembers($affectedFundIds, $forUpdate);
        $payments = self::loadFundPayments($affectedFundIds, $forUpdate);

        return self::assemblePreview(
            scope: self::SCOPE_FUNDS,
            requestedIds: $requestedIds,
            missingIds: $missingIds,
            resetPayouts: false,
            funds: $funds,
            allMembers: $members,
            allPayments: $payments,
            deleteFundIds: $affectedFundIds,
            deleteMemberIds: $members->keys()->all(),
            deletePaymentIds: $payments->keys()->all(),
            forUpdate: $forUpdate,
            actorId: $actorId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function forFundPayments(int $fundId, bool $resetPayouts = false, bool $forUpdate = false, ?int $actorId = null): array
    {
        $requestedIds = self::normalizeIds([$fundId]);
        $funds = self::loadFunds($requestedIds, $forUpdate);
        $missingIds = array_values(array_diff($requestedIds, $funds->keys()->all()));

        $affectedFundIds = $funds->keys()->all();
        $members = self::loadFundMembers($affectedFundIds, $forUpdate);
        $payments = self::loadFundPayments($affectedFundIds, $forUpdate);

        return self::assemblePreview(
            scope: self::SCOPE_FUND_PAYMENTS,
            requestedIds: $requestedIds,
            missingIds: $missingIds,
            resetPayouts: $resetPayouts,
            funds: $funds,
            allMembers: $members,
            allPayments: $payments,
            deleteFundIds: [],
            deleteMemberIds: [],
            deletePaymentIds: $payments->keys()->all(),
            forUpdate: $forUpdate,
            actorId: $actorId,
        );
    }

    /**
     * @param  array<int|string>  $memberIds
     * @return array<string, mixed>
     */
    public static function forMembers(array $memberIds, bool $forUpdate = false, ?int $actorId = null): array
    {
        $requestedIds = self::normalizeIds($memberIds);
        $targetMembersQuery = RoscaFundMember::query()->whereIn('id', $requestedIds)->orderBy('id');
        if ($forUpdate) {
            $targetMembersQuery->lockForUpdate();
        }
        $targetMembers = $targetMembersQuery->get()->keyBy('id');
        $missingIds = array_values(array_diff($requestedIds, $targetMembers->keys()->all()));

        $affectedFundIds = $targetMembers->pluck('rosca_fund_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        $funds = self::loadFunds($affectedFundIds, $forUpdate);
        $allMembers = self::loadFundMembers($affectedFundIds, $forUpdate);
        $allPayments = self::loadFundPayments($affectedFundIds, $forUpdate);

        $deleteMemberIds = $targetMembers->keys()->all();
        $deletePaymentIds = $allPayments
            ->filter(fn (RoscaFundPayment $p) => in_array((int) $p->rosca_fund_member_id, $deleteMemberIds, true))
            ->keys()
            ->values()
            ->all();

        return self::assemblePreview(
            scope: self::SCOPE_MEMBERS,
            requestedIds: $requestedIds,
            missingIds: $missingIds,
            resetPayouts: false,
            funds: $funds,
            allMembers: $allMembers,
            allPayments: $allPayments,
            deleteFundIds: [],
            deleteMemberIds: $deleteMemberIds,
            deletePaymentIds: $deletePaymentIds,
            forUpdate: $forUpdate,
            actorId: $actorId,
        );
    }

    /**
     * @param  array<int|string>  $paymentIds
     * @return array<string, mixed>
     */
    public static function forPayments(array $paymentIds, bool $forUpdate = false, ?int $actorId = null): array
    {
        $requestedIds = self::normalizeIds($paymentIds);
        $targetPaymentsQuery = RoscaFundPayment::query()->whereIn('id', $requestedIds)->orderBy('id');
        if ($forUpdate) {
            $targetPaymentsQuery->lockForUpdate();
        }
        $targetPayments = $targetPaymentsQuery->get()->keyBy('id');
        $missingIds = array_values(array_diff($requestedIds, $targetPayments->keys()->all()));

        $memberIds = $targetPayments->pluck('rosca_fund_member_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $memberFundIds = [];
        if ($memberIds !== []) {
            $memberFundQuery = RoscaFundMember::query()->whereIn('id', $memberIds)->orderBy('id');
            if ($forUpdate) {
                $memberFundQuery->lockForUpdate();
            }
            $memberFundIds = $memberFundQuery->pluck('rosca_fund_id')->map(fn ($id) => (int) $id)->all();
        }

        $affectedFundIds = collect($targetPayments->pluck('rosca_fund_id')->map(fn ($id) => (int) $id)->all())
            ->merge($memberFundIds)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $funds = self::loadFunds($affectedFundIds, $forUpdate);
        $allMembers = self::loadFundMembers($affectedFundIds, $forUpdate);
        $allPayments = self::loadFundPayments($affectedFundIds, $forUpdate);

        return self::assemblePreview(
            scope: self::SCOPE_PAYMENTS,
            requestedIds: $requestedIds,
            missingIds: $missingIds,
            resetPayouts: false,
            funds: $funds,
            allMembers: $allMembers,
            allPayments: $allPayments,
            deleteFundIds: [],
            deleteMemberIds: [],
            deletePaymentIds: $targetPayments->keys()->all(),
            forUpdate: $forUpdate,
            actorId: $actorId,
        );
    }

    /**
     * @param  array<int|string>  $ids
     * @return array<int, int>
     */
    public static function normalizeIds(array $ids): array
    {
        $normalized = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $ids),
            static fn (int $id) => $id > 0,
        )));

        sort($normalized);

        return $normalized;
    }

    /**
     * @param  array<int, int>  $requestedIds
     * @param  array<int, int>  $missingIds
     * @param  Collection<int, RoscaFund>  $funds
     * @param  Collection<int, RoscaFundMember>  $allMembers
     * @param  Collection<int, RoscaFundPayment>  $allPayments
     * @param  array<int, int>  $deleteFundIds
     * @param  array<int, int>  $deleteMemberIds
     * @param  array<int, int>  $deletePaymentIds
     * @return array<string, mixed>
     */
    private static function assemblePreview(
        string $scope,
        array $requestedIds,
        array $missingIds,
        bool $resetPayouts,
        Collection $funds,
        Collection $allMembers,
        Collection $allPayments,
        array $deleteFundIds,
        array $deleteMemberIds,
        array $deletePaymentIds,
        bool $forUpdate,
        ?int $actorId = null,
    ): array {
        $affectedFundIds = $funds->keys()->all();
        $mismatches = self::detectCrossFundMismatches($affectedFundIds, $forUpdate);

        $deleteMemberSet = array_fill_keys($deleteMemberIds, true);
        $deletePaymentSet = array_fill_keys($deletePaymentIds, true);
        $deleteFundSet = array_fill_keys($deleteFundIds, true);

        $deletedPayments = $allPayments->filter(fn (RoscaFundPayment $p) => isset($deletePaymentSet[$p->id]));
        $deletedMembers = $allMembers->filter(fn (RoscaFundMember $m) => isset($deleteMemberSet[$m->id]));

        $payoutAffectedMembers = self::resolvePayoutAffectedMembers($scope, $resetPayouts, $allMembers, $deletedMembers);
        $resetPayoutMemberIds = ($scope === self::SCOPE_FUND_PAYMENTS && $resetPayouts)
            ? $payoutAffectedMembers->keys()->values()->all()
            : [];

        $impactsByFund = self::buildFundImpacts(
            $scope,
            $resetPayouts,
            $funds,
            $allMembers,
            $allPayments,
            $deleteFundSet,
            $deleteMemberSet,
            $deletePaymentSet,
            $mismatches['by_fund'],
        );

        $counts = [
            'funds_count' => count($deleteFundIds),
            'members_count' => count($deleteMemberIds),
            'payments_count' => $deletedPayments->count(),
            'paid_payments_count' => $deletedPayments->filter(fn (RoscaFundPayment $p) => RoscaFundCalculator::toCents($p->paid_amount) > 0)->count(),
            'payout_members_count' => $payoutAffectedMembers->count(),
            'fund_payout_members_count' => $allMembers->filter(fn (RoscaFundMember $m) => self::memberHasPayout($m))->count(),
            'unsettled_legacy_payouts_count' => collect($impactsByFund)->sum(fn (array $i) => (int) $i['before']['unsettled_legacy_payouts_count']),
        ];

        $totalCollectedDeletedCents = $deletedPayments->sum(fn (RoscaFundPayment $p) => RoscaFundCalculator::toCents($p->paid_amount));
        $totalPayoutsAffectedCents = $payoutAffectedMembers->sum(
            fn (RoscaFundMember $m) => $m->payout_amount !== null ? RoscaFundCalculator::toCents($m->payout_amount) : 0
        );

        $hasTargets = self::determineHasTargets($scope, $requestedIds, $missingIds, $counts);
        $blockers = self::buildBlockers($scope, $requestedIds, $missingIds, $counts, $mismatches);
        $warnings = self::buildWarnings($impactsByFund, $counts, $resetPayouts);
        $canExecute = $hasTargets && $blockers === [];

        $fingerprint = self::computeFingerprint(
            $scope,
            $resetPayouts,
            $actorId,
            $requestedIds,
            $funds,
            $allMembers,
            $allPayments,
            $mismatches['rows'],
            $impactsByFund,
        );

        $items = self::buildPreviewItems($scope, $funds, $deletedMembers, $deletedPayments, $allMembers);
        $affectedMemberIds = $scope === self::SCOPE_FUND_PAYMENTS
            ? $allMembers->keys()->map(fn ($id) => (int) $id)->sort()->values()->all()
            : $deletedPayments->pluck('rosca_fund_member_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        return [
            'scope' => $scope,
            'reset_payouts' => $resetPayouts,
            'fingerprint' => $fingerprint,
            'has_targets' => $hasTargets,
            'can_execute' => $canExecute,
            'missing_target_ids' => $missingIds,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'mismatches' => [
                'count' => count($mismatches['rows']),
                'payment_ids' => $mismatches['payment_ids'],
                'fund_ids' => $mismatches['fund_ids'],
                'rows' => array_slice($mismatches['rows'], 0, self::PREVIEW_ITEMS_LIMIT),
            ],
            'counts' => $counts,
            'financial' => [
                'total_collected_deleted_cents' => $totalCollectedDeletedCents,
                'total_collected_deleted' => RoscaFundCalculator::fromCents($totalCollectedDeletedCents),
                'total_payouts_affected_cents' => $totalPayoutsAffectedCents,
                'total_payouts_affected' => RoscaFundCalculator::fromCents($totalPayoutsAffectedCents),
                'creates_deficit' => collect($impactsByFund)->contains(fn (array $i) => (bool) $i['creates_deficit']),
                'has_unreliable_balance' => collect($impactsByFund)->contains(
                    fn (array $i) => ! $i['before']['is_balance_reliable'] || ! $i['after']['is_balance_reliable']
                ),
                'impacts_by_fund' => array_values($impactsByFund),
            ],
            'items' => $items['preview'],
            'items_total' => $items['total'],
            'items_remaining' => $items['remaining'],
            'resolved_ids' => [
                'fund_ids' => $affectedFundIds,
                'delete_fund_ids' => $deleteFundIds,
                'delete_member_ids' => $deleteMemberIds,
                'delete_payment_ids' => $deletePaymentIds,
                'reset_payout_member_ids' => $resetPayoutMemberIds,
                'affected_member_ids' => $affectedMemberIds,
            ],
        ];
    }

    /**
     * @param  array<int, int>  $fundIds
     * @return Collection<int, RoscaFund>
     */
    private static function loadFunds(array $fundIds, bool $forUpdate): Collection
    {
        if ($fundIds === []) {
            return collect();
        }

        $query = RoscaFund::query()->whereIn('id', $fundIds)->orderBy('id');
        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('id');
    }

    /**
     * @param  array<int, int>  $fundIds
     * @return Collection<int, RoscaFundMember>
     */
    private static function loadFundMembers(array $fundIds, bool $forUpdate): Collection
    {
        if ($fundIds === []) {
            return collect();
        }

        $query = RoscaFundMember::query()->whereIn('rosca_fund_id', $fundIds)->orderBy('id');
        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('id');
    }

    /**
     * @param  array<int, int>  $fundIds
     * @return Collection<int, RoscaFundPayment>
     */
    private static function loadFundPayments(array $fundIds, bool $forUpdate): Collection
    {
        if ($fundIds === []) {
            return collect();
        }

        $query = RoscaFundPayment::query()->whereIn('rosca_fund_id', $fundIds)->orderBy('id');
        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('id');
    }

    /**
     * Detect cross-fund payment/member mismatches in both directions for every affected fund.
     *
     * @param  array<int, int>  $fundIds
     * @return array{rows: array<int, array<string, int>>, payment_ids: array<int, int>, fund_ids: array<int, int>, by_fund: array<int, int>}
     */
    private static function detectCrossFundMismatches(array $fundIds, bool $forUpdate): array
    {
        if ($fundIds === []) {
            return ['rows' => [], 'payment_ids' => [], 'fund_ids' => [], 'by_fund' => []];
        }

        $query = DB::table('rosca_fund_payments as p')
            ->join('rosca_fund_members as m', 'm.id', '=', 'p.rosca_fund_member_id')
            ->where(function ($q) use ($fundIds): void {
                $q->whereIn('p.rosca_fund_id', $fundIds)
                    ->orWhereIn('m.rosca_fund_id', $fundIds);
            })
            ->whereColumn('p.rosca_fund_id', '!=', 'm.rosca_fund_id')
            ->orderBy('p.id')
            ->select([
                'p.id as payment_id',
                'p.rosca_fund_id as payment_fund_id',
                'm.id as member_id',
                'm.rosca_fund_id as member_fund_id',
            ]);

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        $rows = [];
        $paymentIds = [];
        $involvedFundIds = [];
        $byFund = [];

        foreach ($query->get() as $row) {
            $pId = (int) $row->payment_id;
            $pFund = (int) $row->payment_fund_id;
            $mId = (int) $row->member_id;
            $mFund = (int) $row->member_fund_id;

            $rows[] = [
                'payment_id' => $pId,
                'payment_fund_id' => $pFund,
                'member_id' => $mId,
                'member_fund_id' => $mFund,
            ];
            $paymentIds[] = $pId;
            $involvedFundIds[] = $pFund;
            $involvedFundIds[] = $mFund;
            $byFund[$pFund] = ($byFund[$pFund] ?? 0) + 1;
            $byFund[$mFund] = ($byFund[$mFund] ?? 0) + 1;
        }

        $involvedFundIds = array_values(array_unique($involvedFundIds));
        sort($involvedFundIds);

        return [
            'rows' => $rows,
            'payment_ids' => $paymentIds,
            'fund_ids' => $involvedFundIds,
            'by_fund' => $byFund,
        ];
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $allMembers
     * @param  Collection<int, RoscaFundMember>  $deletedMembers
     * @return Collection<int, RoscaFundMember>
     */
    private static function resolvePayoutAffectedMembers(
        string $scope,
        bool $resetPayouts,
        Collection $allMembers,
        Collection $deletedMembers,
    ): Collection {
        if ($scope === self::SCOPE_FUND_PAYMENTS && $resetPayouts) {
            return $allMembers->filter(fn (RoscaFundMember $m) => self::memberHasPayout($m));
        }

        return $deletedMembers->filter(fn (RoscaFundMember $m) => self::memberHasPayout($m));
    }

    private static function memberHasPayout(RoscaFundMember $member): bool
    {
        return (bool) $member->has_received_payout || $member->payout_amount !== null;
    }

    /**
     * @param  Collection<int, RoscaFund>  $funds
     * @param  Collection<int, RoscaFundMember>  $allMembers
     * @param  Collection<int, RoscaFundPayment>  $allPayments
     * @param  array<int, true>  $deleteFundSet
     * @param  array<int, true>  $deleteMemberSet
     * @param  array<int, true>  $deletePaymentSet
     * @param  array<int, int>  $mismatchesByFund
     * @return array<int, array<string, mixed>>
     */
    private static function buildFundImpacts(
        string $scope,
        bool $resetPayouts,
        Collection $funds,
        Collection $allMembers,
        Collection $allPayments,
        array $deleteFundSet,
        array $deleteMemberSet,
        array $deletePaymentSet,
        array $mismatchesByFund,
    ): array {
        $impacts = [];

        foreach ($funds as $fund) {
            $fundId = (int) $fund->id;
            $fundMembers = $allMembers->filter(fn (RoscaFundMember $m) => (int) $m->rosca_fund_id === $fundId);
            $fundPayments = $allPayments->filter(fn (RoscaFundPayment $p) => (int) $p->rosca_fund_id === $fundId);
            $mismatchCount = $mismatchesByFund[$fundId] ?? 0;

            $before = self::summarizeFundState($fundMembers, $fundPayments, $mismatchCount);

            if (isset($deleteFundSet[$fundId])) {
                $after = [
                    'status' => 'deleted',
                    'collected_cents' => 0,
                    'collected' => 0.0,
                    'disbursed_cents' => 0,
                    'disbursed' => 0.0,
                    'unsettled_legacy_payouts_count' => 0,
                    'is_balance_reliable' => $mismatchCount === 0,
                    'balance_cents' => null,
                    'balance' => null,
                ];
            } else {
                $remainingPayments = $fundPayments->filter(fn (RoscaFundPayment $p) => ! isset($deletePaymentSet[$p->id]));
                $remainingMembers = $fundMembers->filter(fn (RoscaFundMember $m) => ! isset($deleteMemberSet[$m->id]));

                $after = self::summarizeFundState(
                    $remainingMembers,
                    $remainingPayments,
                    $mismatchCount,
                    ignorePayouts: $scope === self::SCOPE_FUND_PAYMENTS && $resetPayouts,
                );
                $after['status'] = 'remaining';
            }

            $createsDeficit = $after['status'] === 'remaining'
                && $after['balance_cents'] !== null
                && $after['balance_cents'] < 0;

            $impacts[$fundId] = [
                'fund_id' => $fundId,
                'fund_number' => $fund->fund_number,
                'fund_name' => $fund->fund_name,
                'mismatch_count' => $mismatchCount,
                'creates_deficit' => $createsDeficit,
                'before' => $before,
                'after' => $after,
            ];
        }

        return $impacts;
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $members
     * @param  Collection<int, RoscaFundPayment>  $payments
     * @return array<string, mixed>
     */
    private static function summarizeFundState(
        Collection $members,
        Collection $payments,
        int $mismatchCount,
        bool $ignorePayouts = false,
    ): array {
        $collectedCents = $payments->sum(fn (RoscaFundPayment $p) => RoscaFundCalculator::toCents($p->paid_amount));
        $disbursedCents = 0;
        $unsettledCount = 0;

        if (! $ignorePayouts) {
            foreach ($members as $member) {
                if ((bool) $member->has_received_payout) {
                    if ($member->payout_amount !== null) {
                        $disbursedCents += RoscaFundCalculator::toCents($member->payout_amount);
                    } else {
                        $unsettledCount++;
                    }
                }
            }
        }

        $isReliable = $unsettledCount === 0 && $mismatchCount === 0;
        $balanceCents = $isReliable ? ($collectedCents - $disbursedCents) : null;

        return [
            'collected_cents' => $collectedCents,
            'collected' => RoscaFundCalculator::fromCents($collectedCents),
            'disbursed_cents' => $disbursedCents,
            'disbursed' => RoscaFundCalculator::fromCents($disbursedCents),
            'unsettled_legacy_payouts_count' => $unsettledCount,
            'is_balance_reliable' => $isReliable,
            'balance_cents' => $balanceCents,
            'balance' => $balanceCents !== null ? RoscaFundCalculator::fromCents($balanceCents) : null,
        ];
    }

    /**
     * @param  array<int, int>  $requestedIds
     * @param  array<int, int>  $missingIds
     * @param  array<string, int>  $counts
     */
    private static function determineHasTargets(string $scope, array $requestedIds, array $missingIds, array $counts): bool
    {
        if ($requestedIds === [] || $missingIds !== []) {
            return false;
        }

        return match ($scope) {
            self::SCOPE_FUNDS => $counts['funds_count'] > 0,
            self::SCOPE_FUND_PAYMENTS => $counts['payments_count'] > 0,
            self::SCOPE_MEMBERS => $counts['members_count'] > 0,
            self::SCOPE_PAYMENTS => $counts['payments_count'] > 0,
            default => false,
        };
    }

    /**
     * @param  array<int, int>  $requestedIds
     * @param  array<int, int>  $missingIds
     * @param  array<string, int>  $counts
     * @param  array{rows: array<int, array<string, int>>, payment_ids: array<int, int>, fund_ids: array<int, int>, by_fund: array<int, int>}  $mismatches
     * @return array<int, string>
     */
    private static function buildBlockers(
        string $scope,
        array $requestedIds,
        array $missingIds,
        array $counts,
        array $mismatches,
    ): array {
        $blockers = [];

        if ($requestedIds === []) {
            $blockers[] = __('funds.force_deletion.validation.no_targets');
        } elseif ($missingIds !== []) {
            $blockers[] = __('funds.force_deletion.validation.targets_missing', [
                'ids' => implode(', ', $missingIds),
            ]);
        }

        if ($scope === self::SCOPE_FUND_PAYMENTS && $missingIds === [] && $counts['payments_count'] === 0) {
            $blockers[] = __('funds.force_deletion.validation.fund_has_no_payments');
        }

        if ($mismatches['rows'] !== []) {
            $blockers[] = __('funds.force_deletion.validation.cross_fund_mismatch_blocked', [
                'count' => count($mismatches['rows']),
                'payments' => implode(', ', array_slice($mismatches['payment_ids'], 0, 10)),
                'funds' => implode(', ', $mismatches['fund_ids']),
            ]);
        }

        return $blockers;
    }

    /**
     * @param  array<int, array<string, mixed>>  $impactsByFund
     * @param  array<string, int>  $counts
     * @return array<int, string>
     */
    private static function buildWarnings(array $impactsByFund, array $counts, bool $resetPayouts): array
    {
        $warnings = [];

        if ($counts['unsettled_legacy_payouts_count'] > 0) {
            $warnings[] = __('funds.force_deletion.warnings.unsettled_legacy_payouts', [
                'count' => $counts['unsettled_legacy_payouts_count'],
            ]);
        }

        foreach ($impactsByFund as $impact) {
            if ($impact['creates_deficit']) {
                $warnings[] = __('funds.force_deletion.warnings.creates_deficit', [
                    'fund' => $impact['fund_name'],
                    'balance' => number_format((float) $impact['after']['balance'], 2),
                ]);
            }
        }

        if ($resetPayouts && $counts['payout_members_count'] > 0) {
            $warnings[] = __('funds.force_deletion.warnings.reset_payouts_active', [
                'count' => $counts['payout_members_count'],
            ]);
        }

        return $warnings;
    }

    /**
     * @param  array<int, int>  $requestedIds
     * @param  Collection<int, RoscaFund>  $funds
     * @param  Collection<int, RoscaFundMember>  $allMembers
     * @param  Collection<int, RoscaFundPayment>  $allPayments
     * @param  array<int, array<string, int>>  $mismatchRows
     * @param  array<int, array<string, mixed>>  $impactsByFund
     */
    private static function computeFingerprint(
        string $scope,
        bool $resetPayouts,
        ?int $actorId,
        array $requestedIds,
        Collection $funds,
        Collection $allMembers,
        Collection $allPayments,
        array $mismatchRows,
        array $impactsByFund,
    ): string {
        $payload = [
            'scope' => $scope,
            'reset_payouts' => $resetPayouts,
            'actor_id' => $actorId,
            'requested_ids' => $requestedIds,
            'funds' => $funds->sortKeys()->map(fn (RoscaFund $f) => [
                'id' => (int) $f->id,
                'fund_number' => $f->fund_number,
                'installment_type' => $f->installment_type?->value,
                'monthly_installment_cents' => RoscaFundCalculator::toCents($f->monthly_installment),
                'total_pool_amount_cents' => RoscaFundCalculator::toCents($f->total_pool_amount),
                'status' => $f->status,
                'updated_at' => $f->updated_at?->toIso8601String(),
            ])->values()->all(),
            'members' => $allMembers->sortKeys()->map(fn (RoscaFundMember $m) => [
                'id' => (int) $m->id,
                'rosca_fund_id' => (int) $m->rosca_fund_id,
                'turn_order' => (int) $m->turn_order,
                'installments_count' => (int) $m->installments_count,
                'monthly_installment_cents' => RoscaFundCalculator::toCents($m->monthly_installment),
                'total_final_amount_cents' => RoscaFundCalculator::toCents($m->total_final_amount),
                'paid_amount_cents' => RoscaFundCalculator::toCents($m->paid_amount),
                'has_received_payout' => (bool) $m->has_received_payout,
                'payout_date' => $m->payout_date?->toDateString(),
                'payout_amount_cents' => $m->payout_amount === null ? null : RoscaFundCalculator::toCents($m->payout_amount),
                'status' => $m->status,
                'updated_at' => $m->updated_at?->toIso8601String(),
            ])->values()->all(),
            'payments' => $allPayments->sortKeys()->map(fn (RoscaFundPayment $p) => [
                'id' => (int) $p->id,
                'rosca_fund_id' => (int) $p->rosca_fund_id,
                'rosca_fund_member_id' => (int) $p->rosca_fund_member_id,
                'installment_order' => (int) $p->installment_order,
                'period_month' => $p->period_month?->toDateString(),
                'scheduled_amount_cents' => RoscaFundCalculator::toCents($p->scheduled_amount),
                'paid_amount_cents' => RoscaFundCalculator::toCents($p->paid_amount),
                'payment_status' => is_object($p->payment_status) ? $p->payment_status->value : (string) $p->payment_status,
                'is_bond_closed' => (bool) $p->is_bond_closed,
                'payment_date' => $p->payment_date?->toDateString(),
                'updated_at' => $p->updated_at?->toIso8601String(),
            ])->values()->all(),
            'mismatches' => $mismatchRows,
            'reliability' => collect($impactsByFund)->sortKeys()->map(fn (array $i) => [
                'fund_id' => $i['fund_id'],
                'before_reliable' => $i['before']['is_balance_reliable'],
                'after_reliable' => $i['after']['is_balance_reliable'],
                'before_unsettled' => $i['before']['unsettled_legacy_payouts_count'],
                'after_unsettled' => $i['after']['unsettled_legacy_payouts_count'],
            ])->values()->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  Collection<int, RoscaFund>  $funds
     * @param  Collection<int, RoscaFundMember>  $deletedMembers
     * @param  Collection<int, RoscaFundPayment>  $deletedPayments
     * @param  Collection<int, RoscaFundMember>  $allMembers
     * @return array{preview: array<int, array<string, mixed>>, total: int, remaining: int}
     */
    private static function buildPreviewItems(
        string $scope,
        Collection $funds,
        Collection $deletedMembers,
        Collection $deletedPayments,
        Collection $allMembers,
    ): array {
        $rows = match ($scope) {
            self::SCOPE_FUNDS => $funds->map(fn (RoscaFund $f) => [
                'id' => (int) $f->id,
                'label' => $f->fund_name,
                'meta' => $f->fund_number ?? '#'.$f->id,
                'amount' => (float) $f->total_pool_amount,
            ])->values(),
            self::SCOPE_MEMBERS => $deletedMembers->map(fn (RoscaFundMember $m) => [
                'id' => (int) $m->id,
                'label' => $m->full_name,
                'meta' => ($funds->get($m->rosca_fund_id)?->fund_name ?? '').' (#'.$m->turn_order.')',
                'amount' => (float) $m->paid_amount,
            ])->values(),
            default => $deletedPayments->map(fn (RoscaFundPayment $p) => [
                'id' => (int) $p->id,
                'label' => $allMembers->get($p->rosca_fund_member_id)?->full_name ?? ('#'.$p->rosca_fund_member_id),
                'meta' => ($p->period_month?->format('Y-m') ?? '—').' · #'.$p->installment_order,
                'amount' => (float) $p->paid_amount,
            ])->values(),
        };

        $total = $rows->count();
        $preview = $rows->take(self::PREVIEW_ITEMS_LIMIT)->all();

        return [
            'preview' => $preview,
            'total' => $total,
            'remaining' => max(0, $total - count($preview)),
        ];
    }
}
