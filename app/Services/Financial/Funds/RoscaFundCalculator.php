<?php

namespace App\Services\Financial\Funds;

use App\Enums\RoscaInstallmentType;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pure read-only financial calculations, SQL snapshots, previews, and state fingerprints
 * for ROSCA funds. Performs no database writes.
 */
class RoscaFundCalculator
{
    public static function toCents(mixed $value): int
    {
        return LoanFundStatementService::toCents($value);
    }

    public static function fromCents(int $cents): float
    {
        return LoanFundStatementService::fromCents($cents);
    }

    public static function obligationCents(int $installmentsCount, int $monthlyInstallmentCents): int
    {
        return max(1, $installmentsCount) * max(0, $monthlyInstallmentCents);
    }

    /**
     * SQL-aggregated financial snapshot for the entire fund (independent of UI filters).
     * When $forUpdate is true (inside a locked DB::transaction), performs current reads
     * with FOR UPDATE to prevent stale REPEATABLE READ snapshots on MariaDB/MySQL.
     *
     * @return array{
     *     actual_members_count: int,
     *     monthly_members_sum_cents: int,
     *     total_obligations_cents: int,
     *     total_collected_cents: int,
     *     total_disbursed_cents: int,
     *     available_balance_cents: int,
     *     unsettled_legacy_payouts_count: int,
     *     cross_fund_payment_mismatch_count: int,
     *     is_balance_reliable: bool,
     *     received_count: int,
     *     pending_count: int
     * }
     */
    public static function fundSnapshot(int $fundId, bool $forUpdate = false): array
    {
        $memberQuery = RoscaFundMember::query()
            ->where('rosca_fund_id', $fundId)
            ->selectRaw('COUNT(*) as members_count')
            ->selectRaw('COALESCE(SUM(monthly_installment), 0) as monthly_sum')
            ->selectRaw('COALESCE(SUM(total_final_amount), 0) as obligations_sum')
            ->selectRaw('COALESCE(SUM(CASE WHEN has_received_payout = 1 AND payout_amount IS NOT NULL THEN payout_amount ELSE 0 END), 0) as disbursed_sum')
            ->selectRaw('COALESCE(SUM(CASE WHEN has_received_payout = 1 AND payout_amount IS NULL THEN 1 ELSE 0 END), 0) as unsettled_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN has_received_payout = 1 THEN 1 ELSE 0 END), 0) as received_count');

        if ($forUpdate) {
            $memberQuery->lockForUpdate();
        }
        $memberAgg = $memberQuery->first();

        $paymentQuery = RoscaFundPayment::query()
            ->where('rosca_fund_id', $fundId)
            ->selectRaw('COALESCE(SUM(paid_amount), 0) as paid_sum');

        if ($forUpdate) {
            $paymentQuery->lockForUpdate();
        }
        $totalCollectedCents = self::toCents($paymentQuery->value('paid_sum') ?? 0);

        $crossFundMismatchCount = self::countCrossFundPaymentMismatches($fundId, $forUpdate);

        $membersCount = (int) ($memberAgg->members_count ?? 0);
        $disbursedCents = self::toCents($memberAgg->disbursed_sum ?? 0);
        $unsettledCount = (int) ($memberAgg->unsettled_count ?? 0);
        $receivedCount = (int) ($memberAgg->received_count ?? 0);

        return [
            'actual_members_count' => $membersCount,
            'monthly_members_sum_cents' => self::toCents($memberAgg->monthly_sum ?? 0),
            'total_obligations_cents' => self::toCents($memberAgg->obligations_sum ?? 0),
            'total_collected_cents' => $totalCollectedCents,
            'total_disbursed_cents' => $disbursedCents,
            'available_balance_cents' => $totalCollectedCents - $disbursedCents,
            'unsettled_legacy_payouts_count' => $unsettledCount,
            'cross_fund_payment_mismatch_count' => $crossFundMismatchCount,
            'is_balance_reliable' => $unsettledCount === 0 && $crossFundMismatchCount === 0,
            'received_count' => $receivedCount,
            'pending_count' => max(0, $membersCount - $receivedCount),
        ];
    }

    /**
     * Count legacy payment records where payment.rosca_fund_id != member.rosca_fund_id
     * involving this fund or any of its members.
     */
    public static function countCrossFundPaymentMismatches(int $fundId, bool $forUpdate = false): int
    {
        $query = DB::table('rosca_fund_payments as p')
            ->join('rosca_fund_members as m', 'm.id', '=', 'p.rosca_fund_member_id')
            ->where(function ($q) use ($fundId): void {
                $q->where('p.rosca_fund_id', $fundId)
                    ->orWhere('m.rosca_fund_id', $fundId);
            })
            ->whereColumn('p.rosca_fund_id', '!=', 'm.rosca_fund_id')
            ->selectRaw('COUNT(*) as mismatch_count');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return (int) ($query->value('mismatch_count') ?? 0);
    }

    /**
     * @return array<int, int>
     */
    public static function memberPaidCentsMap(int $fundId, bool $forUpdate = false): array
    {
        $query = RoscaFundPayment::query()
            ->where('rosca_fund_id', $fundId)
            ->selectRaw('rosca_fund_member_id, COALESCE(SUM(paid_amount), 0) as paid_sum')
            ->groupBy('rosca_fund_member_id');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()
            ->mapWithKeys(fn ($row) => [(int) $row->rosca_fund_member_id => self::toCents($row->paid_sum)])
            ->all();
    }

    /**
     * Read-only preview for changing a fund's installment type or uniform fixed installment.
     */
    public static function conversionPreview(
        RoscaFund $fund,
        RoscaInstallmentType $targetType,
        ?float $targetMonthlyInstallment = null,
    ): array {
        $members = RoscaFundMember::query()
            ->where('rosca_fund_id', $fund->id)
            ->orderBy('id')
            ->get();

        $paidMap = self::memberPaidCentsMap($fund->id);
        $snapshot = self::fundSnapshot($fund->id);

        $targetMonthlyCents = $targetType === RoscaInstallmentType::FIXED
            ? self::toCents($targetMonthlyInstallment ?? $fund->monthly_installment)
            : 0;

        $rows = [];
        $conflicts = [];
        $warnings = [];
        $totals = ['old_monthly' => 0, 'new_monthly' => 0, 'old_obligations' => 0, 'new_obligations' => 0, 'affected' => 0];

        if ($snapshot['cross_fund_payment_mismatch_count'] > 0) {
            $conflicts[] = __('funds.rosca_funds.validation.cross_fund_payment_mismatch', [
                'count' => $snapshot['cross_fund_payment_mismatch_count'],
            ]);
        }

        foreach ($members as $member) {
            $row = self::buildConversionMemberRow($member, $targetType, $targetMonthlyCents, $paidMap[$member->id] ?? 0);
            $rows[] = $row;

            $totals['old_monthly'] += self::toCents($row['old_monthly']);
            $totals['new_monthly'] += self::toCents($row['new_monthly']);
            $totals['old_obligations'] += self::toCents($row['old_total']);
            $totals['new_obligations'] += self::toCents($row['new_total']);

            if ($row['changed']) {
                $totals['affected']++;
            }
            if ($row['has_conflict'] && $row['conflict_reason'] !== null) {
                $conflicts[] = $row['conflict_reason'];
            }
            if ($row['has_warning'] && $row['warning_reason'] !== null) {
                $warnings[] = $row['warning_reason'];
            }
        }

        if ($targetType === RoscaInstallmentType::FIXED && $targetMonthlyCents <= 0) {
            $conflicts[] = __('funds.rosca_funds.validation.fixed_installment_positive');
        }

        return [
            'current_type' => $fund->installment_type?->value,
            'target_type' => $targetType->value,
            'target_monthly_installment' => self::fromCents($targetMonthlyCents),
            'affected_count' => $totals['affected'],
            'members_count' => $members->count(),
            'rows' => $rows,
            'conflicts' => $conflicts,
            'has_conflicts' => $conflicts !== [],
            'warnings' => $warnings,
            'has_warnings' => $warnings !== [],
            'summary' => [
                'old_monthly_sum' => self::fromCents($totals['old_monthly']),
                'new_monthly_sum' => self::fromCents($totals['new_monthly']),
                'old_obligations' => self::fromCents($totals['old_obligations']),
                'new_obligations' => self::fromCents($totals['new_obligations']),
                'total_collected' => self::fromCents($snapshot['total_collected_cents']),
                'total_disbursed' => self::fromCents($snapshot['total_disbursed_cents']),
                'available_balance' => self::fromCents($snapshot['available_balance_cents']),
                'unsettled_legacy_payouts_count' => $snapshot['unsettled_legacy_payouts_count'],
                'cross_fund_payment_mismatch_count' => $snapshot['cross_fund_payment_mismatch_count'],
            ],
            'fingerprint' => self::fundStateFingerprint($fund, $members, $paidMap),
        ];
    }

    /**
     * Read-only preview for legacy received payouts (has_received_payout = true, payout_amount IS NULL).
     */
    public static function legacyPayoutPreview(RoscaFund $fund): array
    {
        $allMembers = RoscaFundMember::query()
            ->where('rosca_fund_id', $fund->id)
            ->orderBy('turn_order')
            ->orderBy('id')
            ->get();

        $paidMap = self::memberPaidCentsMap($fund->id);
        $snapshot = self::fundSnapshot($fund->id);

        $rows = [];
        $totalProposedCents = 0;

        foreach ($allMembers as $member) {
            if (! $member->has_received_payout || $member->payout_amount !== null) {
                continue;
            }

            $proposedCents = self::toCents($member->total_final_amount);
            $totalProposedCents += $proposedCents;

            $rows[] = [
                'id' => $member->id,
                'turn_order' => (int) $member->turn_order,
                'full_name' => $member->full_name,
                'monthly_installment' => self::fromCents(self::toCents($member->monthly_installment)),
                'installments_count' => (int) $member->installments_count,
                'proposed_payout_amount' => self::fromCents($proposedCents),
                'payout_date' => $member->payout_date?->toDateString(),
                'missing_payout_date' => $member->payout_date === null,
            ];
        }

        $projectedDisbursedCents = $snapshot['total_disbursed_cents'] + $totalProposedCents;

        return [
            'rows' => $rows,
            'unsettled_count' => count($rows),
            'cross_fund_payment_mismatch_count' => $snapshot['cross_fund_payment_mismatch_count'],
            'total_proposed' => self::fromCents($totalProposedCents),
            'total_collected' => self::fromCents($snapshot['total_collected_cents']),
            'current_disbursed' => self::fromCents($snapshot['total_disbursed_cents']),
            'projected_disbursed' => self::fromCents($projectedDisbursedCents),
            'projected_available_balance' => self::fromCents($snapshot['total_collected_cents'] - $projectedDisbursedCents),
            'fingerprint' => self::fundStateFingerprint($fund, $allMembers->sortBy('id')->values(), $paidMap),
        ];
    }

    /**
     * Read-only preview for confirming a member's payout via the explicit Action modal.
     */
    public static function payoutPreview(RoscaFundMember $member): array
    {
        $fund = RoscaFund::findOrFail($member->rosca_fund_id);
        $snapshot = self::fundSnapshot((int) $fund->id);
        $expectedPayoutCents = self::toCents($member->total_final_amount);
        $balanceBeforeCents = $snapshot['available_balance_cents'];

        $blockingReason = self::resolvePayoutBlockingReason($fund, $member, $snapshot, $expectedPayoutCents);

        return [
            'member_id' => $member->id,
            'member_name' => $member->full_name,
            'expected_payout' => self::fromCents($expectedPayoutCents),
            'balance_before' => self::fromCents($balanceBeforeCents),
            'balance_after' => self::fromCents($balanceBeforeCents - $expectedPayoutCents),
            'total_collected' => self::fromCents($snapshot['total_collected_cents']),
            'total_disbursed' => self::fromCents($snapshot['total_disbursed_cents']),
            'unsettled_legacy_payouts_count' => $snapshot['unsettled_legacy_payouts_count'],
            'cross_fund_payment_mismatch_count' => $snapshot['cross_fund_payment_mismatch_count'],
            'can_payout' => $blockingReason === null,
            'blocking_reason' => $blockingReason,
            'fingerprint' => self::payoutPreviewFingerprint($fund, $member, $snapshot),
        ];
    }

    public static function resolvePayoutBlockingReason(
        RoscaFund $fund,
        RoscaFundMember $member,
        array $snapshot,
        int $expectedPayoutCents,
    ): ?string {
        return match (true) {
            (bool) $member->has_received_payout => __('funds.rosca_fund_members.validation.already_received_payout'),
            $fund->isLegacyUntyped() => __('funds.rosca_fund_members.validation.fund_type_unconfirmed'),
            $fund->status !== 'active' => __('funds.rosca_fund_members.validation.fund_not_active'),
            $member->status !== 'active' => __('funds.rosca_fund_members.validation.member_not_active'),
            $snapshot['cross_fund_payment_mismatch_count'] > 0 => __('funds.rosca_funds.validation.cross_fund_payment_mismatch', [
                'count' => $snapshot['cross_fund_payment_mismatch_count'],
            ]),
            $snapshot['unsettled_legacy_payouts_count'] > 0 => __('funds.rosca_fund_members.validation.unsettled_legacy_payouts_block', [
                'count' => $snapshot['unsettled_legacy_payouts_count'],
            ]),
            $expectedPayoutCents <= 0 => __('funds.rosca_fund_members.validation.payout_amount_must_be_positive'),
            $snapshot['available_balance_cents'] < $expectedPayoutCents => __('funds.rosca_fund_members.validation.insufficient_fund_balance', [
                'required' => number_format(self::fromCents($expectedPayoutCents), 2),
                'available' => number_format(self::fromCents($snapshot['available_balance_cents']), 2),
            ]),
            default => null,
        };
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $members
     * @param  array<int, int>  $paidMap
     */
    public static function fundStateFingerprint(RoscaFund $fund, Collection $members, array $paidMap): string
    {
        $payload = [
            'fund' => [
                'id' => (int) $fund->id,
                'type' => $fund->installment_type?->value,
                'status' => (string) $fund->status,
                'monthly' => self::toCents($fund->monthly_installment),
                'members_count' => (int) $fund->members_count,
            ],
            'members' => $members->map(fn (RoscaFundMember $m) => [
                'id' => (int) $m->id,
                'status' => (string) $m->status,
                'monthly' => self::toCents($m->monthly_installment),
                'count' => (int) $m->installments_count,
                'total' => self::toCents($m->total_final_amount),
                'paid' => $paidMap[$m->id] ?? 0,
                'received' => (bool) $m->has_received_payout,
                'payout_amount' => $m->payout_amount !== null ? self::toCents($m->payout_amount) : null,
            ])->values()->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public static function payoutPreviewFingerprint(RoscaFund $fund, RoscaFundMember $member, array $snapshot): string
    {
        $payload = [
            'fund_id' => (int) $fund->id,
            'fund_type' => $fund->installment_type?->value,
            'fund_status' => (string) $fund->status,
            'member_id' => (int) $member->id,
            'member_status' => (string) $member->status,
            'received' => (bool) $member->has_received_payout,
            'expected_cents' => self::toCents($member->total_final_amount),
            'collected_cents' => $snapshot['total_collected_cents'],
            'disbursed_cents' => $snapshot['total_disbursed_cents'],
            'unsettled' => $snapshot['unsettled_legacy_payouts_count'],
            'mismatches' => $snapshot['cross_fund_payment_mismatch_count'],
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private static function buildConversionMemberRow(
        RoscaFundMember $member,
        RoscaInstallmentType $targetType,
        int $targetMonthlyCents,
        int $actualPaidCents,
    ): array {
        $oldMonthlyCents = self::toCents($member->monthly_installment);
        $newMonthlyCents = $targetType === RoscaInstallmentType::FIXED ? $targetMonthlyCents : $oldMonthlyCents;
        $installmentsCount = max(1, (int) $member->installments_count);
        $oldTotalCents = self::toCents($member->total_final_amount);
        $newTotalCents = self::obligationCents($installmentsCount, $newMonthlyCents);
        $belowPaid = $newTotalCents < $actualPaidCents;
        $hasConflict = $targetType === RoscaInstallmentType::FIXED && $belowPaid;
        $hasWarning = $targetType === RoscaInstallmentType::VARIABLE && $belowPaid;

        return [
            'id' => $member->id,
            'full_name' => $member->full_name,
            'installments_count' => $installmentsCount,
            'old_monthly' => self::fromCents($oldMonthlyCents),
            'new_monthly' => self::fromCents($newMonthlyCents),
            'old_total' => self::fromCents($oldTotalCents),
            'new_total' => self::fromCents($newTotalCents),
            'actual_paid' => self::fromCents($actualPaidCents),
            'has_received_payout' => (bool) $member->has_received_payout,
            'payout_amount' => $member->payout_amount !== null ? self::fromCents(self::toCents($member->payout_amount)) : null,
            'changed' => $oldMonthlyCents !== $newMonthlyCents || $oldTotalCents !== $newTotalCents,
            'has_conflict' => $hasConflict,
            'conflict_reason' => $hasConflict
                ? __('funds.rosca_funds.validation.member_obligation_below_paid', [
                    'member' => $member->full_name,
                    'obligation' => number_format(self::fromCents($newTotalCents), 2),
                    'paid' => number_format(self::fromCents($actualPaidCents), 2),
                ])
                : null,
            'has_warning' => $hasWarning,
            'warning_reason' => $hasWarning
                ? __('funds.rosca_funds.preview.historical_paid_exceeds_obligation', [
                    'member' => $member->full_name,
                    'obligation' => number_format(self::fromCents($newTotalCents), 2),
                    'paid' => number_format(self::fromCents($actualPaidCents), 2),
                ])
                : null,
        ];
    }
}
