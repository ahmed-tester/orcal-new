<?php

namespace App\Services\Financial\Funds;

use App\Enums\FundPaymentStatus;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\Financial\Funds\BulkPayment\RoscaBulkPaymentService;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cohesive service for monthly ROSCA payment batch preview/generation
 * and quick full/partial payment confirmation under unified fund-first locking.
 */
class RoscaPaymentBatchService
{
    public const SCOPE_SINGLE_MONTH = 'single_month';

    public const SCOPE_FULL_FUND = 'full_fund';

    private const MEMBER_PLAN_COLUMNS = [
        'id',
        'rosca_fund_id',
        'full_name',
        'turn_order',
        'status',
        'monthly_installment',
        'installments_count',
        'total_final_amount',
    ];

    private const PAYMENT_PLAN_COLUMNS = [
        'id',
        'rosca_fund_id',
        'rosca_fund_member_id',
        'period_month',
        'installment_order',
        'paid_amount',
        'payment_status',
    ];

    /**
     * @return array<int, string>
     */
    public static function activeFundsOptions(): array
    {
        return RoscaFund::query()
            ->where('status', 'active')
            ->orderBy('fund_name')
            ->pluck('fund_name', 'id')
            ->all();
    }

    /**
     * @param  array<int, mixed>  $selectedFundIds
     */
    public static function resolveSingleActiveFundId(array $selectedFundIds): ?int
    {
        if (count($selectedFundIds) !== 1 || ! is_numeric($selectedFundIds[0])) {
            return null;
        }

        $fundId = (int) $selectedFundIds[0];

        return RoscaFund::query()
            ->whereKey($fundId)
            ->where('status', 'active')
            ->exists()
            ? $fundId
            : null;
    }

    public static function resolveFundStartDate(mixed $fundId): ?string
    {
        if (! is_numeric($fundId)) {
            return null;
        }

        $startDate = RoscaFund::query()
            ->whereKey((int) $fundId)
            ->value('start_date');

        if (blank($startDate)) {
            return null;
        }

        try {
            return Carbon::parse((string) $startDate)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{month_key: string, target_date: string, day: int, month_start: string, month_end: string}|null
     */
    public static function normalizePeriodMonth(mixed $periodMonth): ?array
    {
        if (blank($periodMonth)) {
            return null;
        }

        try {
            $parsed = ($periodMonth instanceof DateTimeInterface
                ? Carbon::instance($periodMonth)
                : Carbon::parse((string) $periodMonth))->startOfDay();
        } catch (Throwable) {
            return null;
        }

        return [
            'month_key' => $parsed->format('Y-m'),
            'target_date' => $parsed->toDateString(),
            'day' => (int) $parsed->day,
            'month_start' => $parsed->copy()->startOfMonth()->toDateString(),
            'month_end' => $parsed->copy()->endOfMonth()->toDateString(),
        ];
    }

    /**
     * Single source of truth for whether a voucher can be closed after adding $amountToPay.
     */
    public static function canCloseBondForAmount(RoscaFundPayment $payment, mixed $amountToPay): bool
    {
        $scheduledCents = RoscaFundCalculator::toCents($payment->scheduled_amount);
        if ($scheduledCents <= 0 || ! is_numeric($amountToPay)) {
            return false;
        }

        $addedCents = RoscaFundCalculator::toCents($amountToPay);
        if ($addedCents <= 0) {
            return false;
        }

        $currentPaidCents = RoscaFundCalculator::toCents($payment->paid_amount);

        return ($currentPaidCents + $addedCents) >= $scheduledCents;
    }

    public static function previewGenerationById(
        mixed $fundId,
        mixed $periodMonth,
        string $scope = self::SCOPE_SINGLE_MONTH,
    ): ?array {
        if (! is_numeric($fundId)) {
            return null;
        }

        $fund = RoscaFund::query()
            ->select(['id', 'fund_name', 'status', 'installment_type', 'monthly_installment', 'start_date', 'end_date', 'members_count'])
            ->find((int) $fundId);

        return $fund ? self::previewGeneration($fund, $periodMonth, $scope) : null;
    }

    public static function previewGeneration(
        RoscaFund $fund,
        mixed $periodMonth,
        string $scope = self::SCOPE_SINGLE_MONTH,
    ): array {
        $members = RoscaFundMember::query()
            ->select(self::MEMBER_PLAN_COLUMNS)
            ->where('rosca_fund_id', $fund->id)
            ->orderBy('turn_order')
            ->orderBy('id')
            ->get();

        $payments = RoscaFundPayment::query()
            ->select(self::PAYMENT_PLAN_COLUMNS)
            ->where('rosca_fund_id', $fund->id)
            ->orderBy('id')
            ->get();

        $mismatches = RoscaFundCalculator::countCrossFundPaymentMismatches($fund->id);

        return self::buildGenerationPlan($fund, $periodMonth, $members, $payments, $mismatches, $scope);
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $members
     * @param  Collection<int, RoscaFundPayment>  $fundPayments
     */
    public static function buildGenerationPlan(
        RoscaFund $fund,
        mixed $periodMonth,
        Collection $members,
        Collection $fundPayments,
        int $crossFundMismatchCount = 0,
        string $scope = self::SCOPE_SINGLE_MONTH,
    ): array {
        $normalizedScope = self::normalizeScope($scope);
        $orderedMembers = $members->sortBy([['turn_order', 'asc'], ['id', 'asc']])->values();
        [$targetMonths, $conflicts, $warnings] = self::resolveTargetMonthsAndAlerts(
            $fund,
            $periodMonth,
            $orderedMembers,
            $crossFundMismatchCount,
            $normalizedScope,
        );

        $duplicateMonthsCount = self::countDuplicateMemberMonths($fundPayments);
        if ($duplicateMonthsCount > 0) {
            $conflicts[] = __('funds.rosca_fund_payments.validation.historical_duplicate_months', [
                'count' => $duplicateMonthsCount,
            ]);
        }

        $paymentsByMember = $fundPayments->groupBy('rosca_fund_member_id');
        $rows = [];
        $items = [];
        $toCreateCount = 0;
        $skippedCount = 0;
        $totalScheduledCents = 0;
        $skippedBreakdown = [
            'existing_month' => 0,
            'completed_obligation' => 0,
            'max_installments_reached' => 0,
            'inactive' => 0,
            'zero_installment' => 0,
        ];

        foreach ($orderedMembers as $member) {
            /** @var Collection<int, RoscaFundPayment> $memberPayments */
            $memberPayments = $paymentsByMember->get($member->id, collect());

            [$row, $memberItems, $memberSkipCounts] = self::evaluateMemberForMonths(
                $member, $memberPayments, $targetMonths, $normalizedScope === self::SCOPE_FULL_FUND,
            );
            $rows[] = $row;
            foreach ($memberItems as $item) {
                $items[] = $item;
                $totalScheduledCents += $item['scheduled_cents'];
            }
            $toCreateCount += count($memberItems);
            $skippedCount += $row['skipped_count'];
            foreach ($memberSkipCounts as $code => $count) {
                $skippedBreakdown[$code] += $count;
            }
        }

        $monthKeys = array_values(array_map(static fn (array $m): string => $m['month_key'], $targetMonths));
        $targetDates = array_values(array_map(static fn (array $m): string => $m['target_date'], $targetMonths));
        $firstMonth = $targetMonths[0] ?? null;
        $lastMonth = $targetMonths !== [] ? $targetMonths[count($targetMonths) - 1] : null;
        $periodLabel = match (true) {
            $firstMonth === null => null,
            count($targetMonths) === 1 => $firstMonth['target_date'],
            default => $firstMonth['target_date'].' → '.$lastMonth['target_date'],
        };

        $fingerprint = $targetDates !== []
            ? self::generationFingerprint($fund, $targetDates, $orderedMembers, $fundPayments, $crossFundMismatchCount, $normalizedScope)
            : '';

        return [
            'scope' => $normalizedScope,
            'fund_id' => (int) $fund->id,
            'fund_name' => (string) $fund->fund_name,
            'period_month' => $firstMonth['target_date'] ?? null,
            'month_key' => $firstMonth['month_key'] ?? null,
            'months_count' => count($targetMonths),
            'month_keys' => $monthKeys,
            'period_label' => $periodLabel,
            'members_count' => $orderedMembers->count(),
            'to_create_count' => $toCreateCount,
            'skipped_count' => $skippedCount,
            'skipped_breakdown' => $skippedBreakdown,
            'total_scheduled_amount' => RoscaFundCalculator::fromCents($totalScheduledCents),
            'rows' => $rows,
            'items' => $items,
            'conflicts' => $conflicts,
            'has_conflicts' => $conflicts !== [],
            'warnings' => $warnings,
            'has_warnings' => $warnings !== [],
            'can_generate' => $conflicts === [] && $toCreateCount > 0,
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * @param  string|array<int, string>  $monthKeys
     * @param  Collection<int, RoscaFundMember>  $members
     * @param  Collection<int, RoscaFundPayment>  $fundPayments
     */
    public static function generationFingerprint(
        RoscaFund $fund,
        string|array $monthKeys,
        Collection $members,
        Collection $fundPayments,
        int $crossFundMismatchCount = 0,
        string $scope = self::SCOPE_SINGLE_MONTH,
    ): string {
        $normalizedMonths = is_array($monthKeys) ? array_values($monthKeys) : [$monthKeys];

        $payload = [
            'scope' => self::normalizeScope($scope),
            'fund' => [
                'id' => (int) $fund->id,
                'status' => (string) $fund->status,
                'type' => $fund->installment_type?->value,
                'monthly' => RoscaFundCalculator::toCents($fund->monthly_installment),
                'start_date' => $fund->start_date?->toDateString(),
                'end_date' => $fund->end_date?->toDateString(),
                'members_count' => (int) $fund->members_count,
            ],
            'months' => $normalizedMonths,
            'mismatches' => $crossFundMismatchCount,
            'members' => $members->sortBy('id')->map(fn (RoscaFundMember $m) => [
                'id' => (int) $m->id,
                'status' => (string) $m->status,
                'monthly' => RoscaFundCalculator::toCents($m->monthly_installment),
                'count' => (int) $m->installments_count,
                'total' => RoscaFundCalculator::toCents($m->total_final_amount),
            ])->values()->all(),
            'payments' => $fundPayments->sortBy('id')->map(fn (RoscaFundPayment $p) => [
                'id' => (int) $p->id,
                'member_id' => (int) $p->rosca_fund_member_id,
                'month' => $p->period_month?->format('Y-m'),
                'order' => (int) $p->installment_order,
                'paid' => RoscaFundCalculator::toCents($p->paid_amount),
                'status' => $p->payment_status instanceof FundPaymentStatus ? $p->payment_status->value : (string) $p->payment_status,
            ])->values()->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{
     *     batch_id: string,
     *     scope: string,
     *     period_month: string,
     *     month_key: string,
     *     months_count: int,
     *     period_label: string,
     *     created_count: int,
     *     skipped_count: int,
     *     total_scheduled_amount: float,
     *     created_ids: array<int, int>
     * }
     */
    public static function generateForFund(
        RoscaFund|int $fund,
        mixed $periodMonth,
        ?string $notes,
        string $expectedFingerprint,
        ?User $actor = null,
        string $scope = self::SCOPE_SINGLE_MONTH,
    ): array {
        $resolvedActor = self::authorizeGenerate($actor);
        self::assertFingerprintPresent($expectedFingerprint, 'rosca_fund_id');
        $normalizedScope = self::requireValidScope($scope);
        $resolvedPeriodMonth = $normalizedScope === self::SCOPE_SINGLE_MONTH
            ? self::requireValidPeriodMonth($periodMonth)['target_date']
            : (filled($periodMonth) ? self::requireValidPeriodMonth($periodMonth)['target_date'] : null);
        $fundId = $fund instanceof RoscaFund ? (int) $fund->id : $fund;

        return DB::transaction(function () use ($fundId, $resolvedPeriodMonth, $notes, $expectedFingerprint, $resolvedActor, $normalizedScope): array {
            $lockedFund = RoscaFund::query()
                ->select(['id', 'fund_name', 'status', 'installment_type', 'monthly_installment', 'start_date', 'end_date', 'members_count', 'metadata'])
                ->whereKey($fundId)
                ->lockForUpdate()
                ->first();

            if (! $lockedFund) {
                throw ValidationException::withMessages([
                    'rosca_fund_id' => __('funds.rosca_fund_members.validation.fund_required'),
                ]);
            }

            $lockedMembers = RoscaFundMember::query()
                ->select(self::MEMBER_PLAN_COLUMNS)
                ->where('rosca_fund_id', $lockedFund->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedPayments = RoscaFundPayment::query()
                ->select(self::PAYMENT_PLAN_COLUMNS)
                ->where('rosca_fund_id', $lockedFund->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $mismatches = RoscaFundCalculator::countCrossFundPaymentMismatches($lockedFund->id, forUpdate: true);
            $plan = self::buildGenerationPlan(
                $lockedFund,
                $resolvedPeriodMonth,
                $lockedMembers,
                $lockedPayments,
                $mismatches,
                $normalizedScope,
            );

            self::assertPlanExecutable($plan, $expectedFingerprint);

            return self::persistGeneratedBatch($lockedFund, $lockedMembers, $plan, $notes, $resolvedActor);
        });
    }

    public static function previewConfirmation(RoscaFundPayment $payment, ?float $amountToPay = null): array
    {
        $payment->loadMissing([
            'roscaFund:id,fund_name',
            'member:id,rosca_fund_id,full_name,turn_order,total_final_amount',
        ]);
        $member = $payment->member;
        $fund = $payment->roscaFund;

        $scheduledCents = RoscaFundCalculator::toCents($payment->scheduled_amount);
        $currentPaidCents = RoscaFundCalculator::toCents($payment->paid_amount);
        $remainingOnVoucherCents = max(0, $scheduledCents - $currentPaidCents);
        $addedCents = $amountToPay !== null ? max(0, RoscaFundCalculator::toCents($amountToPay)) : $remainingOnVoucherCents;
        $projectedPaidCents = $currentPaidCents + $addedCents;

        $projectedStatus = self::resolveProjectedStatus($projectedPaidCents, $scheduledCents);
        $memberObligationCents = $member ? RoscaFundCalculator::toCents($member->total_final_amount) : 0;
        $memberActualPaidCents = $member ? self::sumMemberActualPaidCents((int) $member->id) : 0;
        $memberProjectedPaidCents = $memberActualPaidCents + $addedCents;

        return [
            'payment_id' => (int) $payment->id,
            'fund_name' => (string) ($fund?->fund_name ?? '—'),
            'member_name' => (string) ($member?->full_name ?? '—'),
            'turn_order' => (int) ($member?->turn_order ?? 0),
            'period_month' => $payment->period_month?->toDateString() ?? '—',
            'installment_order' => (int) $payment->installment_order,
            'scheduled_amount' => RoscaFundCalculator::fromCents($scheduledCents),
            'current_paid_amount' => RoscaFundCalculator::fromCents($currentPaidCents),
            'remaining_on_voucher' => RoscaFundCalculator::fromCents($remainingOnVoucherCents),
            'added_amount' => RoscaFundCalculator::fromCents($addedCents),
            'projected_paid_amount' => RoscaFundCalculator::fromCents($projectedPaidCents),
            'projected_status' => $projectedStatus->value,
            'projected_status_label' => $projectedStatus->getLabel(),
            'can_close_bond' => $scheduledCents > 0 && $projectedPaidCents >= $scheduledCents,
            'exceeds_voucher_scheduled' => $scheduledCents > 0 && $projectedPaidCents > $scheduledCents,
            'member_total_obligation' => RoscaFundCalculator::fromCents($memberObligationCents),
            'member_actual_paid' => RoscaFundCalculator::fromCents($memberActualPaidCents),
            'member_remaining' => RoscaFundCalculator::fromCents(max(0, $memberObligationCents - $memberActualPaidCents)),
            'member_projected_paid' => RoscaFundCalculator::fromCents($memberProjectedPaidCents),
            'member_projected_remaining' => RoscaFundCalculator::fromCents(max(0, $memberObligationCents - $memberProjectedPaidCents)),
            'member_projected_excess' => RoscaFundCalculator::fromCents(max(0, $memberProjectedPaidCents - $memberObligationCents)),
            'exceeds_member_obligation' => $memberObligationCents > 0 && $memberProjectedPaidCents > $memberObligationCents,
            'fingerprint' => self::confirmationFingerprint($payment),
        ];
    }

    public static function confirmationFingerprint(RoscaFundPayment $payment): string
    {
        $payload = [
            'id' => (int) $payment->id,
            'fund_id' => (int) $payment->rosca_fund_id,
            'member_id' => (int) $payment->rosca_fund_member_id,
            'period_month' => $payment->period_month?->toDateString(),
            'installment_order' => (int) $payment->installment_order,
            'scheduled_cents' => RoscaFundCalculator::toCents($payment->scheduled_amount),
            'paid_cents' => RoscaFundCalculator::toCents($payment->paid_amount),
            'status' => $payment->payment_status instanceof FundPaymentStatus ? $payment->payment_status->value : (string) $payment->payment_status,
            'is_bond_closed' => (bool) $payment->is_bond_closed,
            'payment_date' => $payment->payment_date?->toDateString(),
            'received_by' => $payment->received_by,
            'notes' => $payment->notes,
            'updated_at' => $payment->getRawOriginal('updated_at'),
            'metadata' => $payment->metadata,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{
     *     payment: RoscaFundPayment,
     *     member_name: string,
     *     confirmed_amount: float,
     *     status: string,
     *     status_label: string
     * }
     */
    public static function confirmPayment(
        RoscaFundPayment $payment,
        float $amountToPay,
        mixed $paymentDate,
        bool $closeBond,
        ?string $notes,
        string $expectedFingerprint,
        ?User $actor = null,
        bool $updateNotes = false,
    ): array {
        $resolvedActor = self::authorizeConfirm($payment, $actor);
        [$addedCents, $confirmedDate] = self::validateConfirmationInputs($amountToPay, $paymentDate, $expectedFingerprint);

        return DB::transaction(function () use ($payment, $addedCents, $confirmedDate, $closeBond, $notes, $updateNotes, $expectedFingerprint, $resolvedActor): array {
            [$lockedMember, $lockedPayment] = self::lockPaymentContext($payment);
            self::assertConfirmationAllowed($lockedPayment, $addedCents, $closeBond, $expectedFingerprint);

            $updated = self::persistConfirmedPayment(
                payment: $lockedPayment,
                member: $lockedMember,
                addedCents: $addedCents,
                confirmedDate: $confirmedDate,
                closeBond: $closeBond,
                notes: $notes,
                updateNotes: $updateNotes,
                actor: $resolvedActor,
            );

            RoscaFundService::reaggregateMemberPaid($lockedMember, forUpdate: true);

            $statusEnum = $updated->payment_status instanceof FundPaymentStatus
                ? $updated->payment_status
                : FundPaymentStatus::from((string) $updated->payment_status);

            return [
                'payment' => $updated,
                'member_name' => (string) $lockedMember->full_name,
                'confirmed_amount' => RoscaFundCalculator::fromCents($addedCents),
                'status' => $statusEnum->value,
                'status_label' => $statusEnum->getLabel(),
            ];
        });
    }

    /**
     * Narrow internal entry point for confirming an already-locked voucher during bulk settlement.
     * Restricted strictly to RoscaBulkPaymentService inside an active database transaction.
     *
     * @internal
     */
    public static function confirmLockedVoucherForBulkPayment(
        RoscaFund $lockedFund,
        RoscaFundMember $lockedMember,
        RoscaFundPayment $lockedPayment,
        int $addedCents,
        string $confirmedDate,
        bool $closeBond,
        string $batchId,
        User $actor,
    ): RoscaFundPayment {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['class'] ?? null;
        if ($caller !== RoscaBulkPaymentService::class || DB::transactionLevel() === 0) {
            throw new \LogicException('Locked bulk voucher confirmation requires RoscaBulkPaymentService inside an active transaction.');
        }

        if (! $actor->exists || ! Gate::forUser($actor)->allows('update', $lockedPayment)) {
            throw new AuthorizationException(__('funds.rosca_fund_payments.validation.unauthorized_confirm'));
        }

        if ((int) $lockedMember->rosca_fund_id !== (int) $lockedFund->id
            || (int) $lockedPayment->rosca_fund_id !== (int) $lockedFund->id
            || (int) $lockedPayment->rosca_fund_member_id !== (int) $lockedMember->id) {
            throw ValidationException::withMessages([
                'rosca_fund_member_id' => __('funds.rosca_fund_payments.validation.member_fund_mismatch'),
            ]);
        }

        if ($lockedPayment->is_bond_closed) {
            throw ValidationException::withMessages([
                'amount_to_pay' => __('funds.rosca_fund_payments.validation.bond_already_closed'),
            ]);
        }

        if ($lockedPayment->payment_status === FundPaymentStatus::PAID) {
            throw ValidationException::withMessages([
                'amount_to_pay' => __('funds.rosca_fund_payments.validation.already_paid'),
            ]);
        }

        $scheduledCents = RoscaFundCalculator::toCents($lockedPayment->scheduled_amount);
        $paidCents = RoscaFundCalculator::toCents($lockedPayment->paid_amount);
        $remainingCents = $scheduledCents - $paidCents;

        if ($scheduledCents <= 0 || $remainingCents <= 0 || $addedCents <= 0 || $addedCents !== $remainingCents) {
            throw ValidationException::withMessages([
                'amount_to_pay' => __('funds.rosca_fund_payments.validation.confirm_amount_positive'),
            ]);
        }

        if (trim($batchId) === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $confirmedDate) !== 1) {
            throw ValidationException::withMessages([
                'payment_date' => __('funds.rosca_fund_payments.validation.payment_date_invalid'),
            ]);
        }

        if ($closeBond && ! self::canCloseBondForAmount($lockedPayment, RoscaFundCalculator::fromCents($addedCents))) {
            throw ValidationException::withMessages([
                'is_bond_closed' => __('funds.rosca_fund_payments.validation.cannot_close_partial_bond'),
            ]);
        }

        return self::persistConfirmedPayment(
            payment: $lockedPayment,
            member: $lockedMember,
            addedCents: $addedCents,
            confirmedDate: $confirmedDate,
            closeBond: $closeBond,
            notes: null,
            updateNotes: false,
            actor: $actor,
            batchId: $batchId,
        );
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $orderedMembers
     * @return array{
     *     0: array<int, array{month_key: string, target_date: string, day: int, month_start: string, month_end: string}>,
     *     1: array<int, string>,
     *     2: array<int, string>
     * }
     */
    private static function resolveTargetMonthsAndAlerts(
        RoscaFund $fund,
        mixed $periodMonth,
        Collection $orderedMembers,
        int $crossFundMismatchCount,
        string $scope,
    ): array {
        $conflicts = [];
        $warnings = [];
        $targetMonths = [];

        if ($scope === self::SCOPE_FULL_FUND) {
            if ($fund->start_date === null) {
                $conflicts[] = __('funds.rosca_fund_payments.validation.fund_start_date_required');
            } else {
                $fundStartDate = $fund->start_date->copy()->startOfDay();
                $targetDay = (int) $fundStartDate->day;

                if (filled($periodMonth)) {
                    $selected = self::normalizePeriodMonth($periodMonth);
                    if ($selected === null) {
                        $conflicts[] = __('funds.rosca_fund_payments.validation.period_month_invalid');
                    } else {
                        if ($selected['target_date'] < $fundStartDate->toDateString()) {
                            $conflicts[] = __('funds.rosca_fund_payments.validation.period_before_fund_start', [
                                'start' => $fundStartDate->toDateString(),
                            ]);
                        }
                        $targetDay = $selected['day'];
                    }
                }

                $start = $fundStartDate->copy()->startOfMonth();
                $end = null;

                if ($fund->end_date !== null) {
                    $end = $fund->end_date->copy()->startOfMonth();
                    if ($end->lessThan($start)) {
                        $conflicts[] = __('funds.rosca_fund_payments.validation.fund_end_date_invalid');
                        $end = null;
                    }
                } else {
                    $monthsCount = (int) $fund->members_count > 0
                        ? (int) $fund->members_count
                        : max(1, (int) ($orderedMembers->max('installments_count') ?? 1));
                    $end = $start->copy()->addMonthsNoOverflow(max(0, $monthsCount - 1));
                }

                if ($end !== null) {
                    $cursor = $start->copy();
                    while ($cursor->lessThanOrEqualTo($end)) {
                        $day = min($targetDay, $cursor->daysInMonth);
                        $targetDate = $cursor->copy()->day($day);
                        if ($targetDate->lessThan($fundStartDate)) {
                            $targetDate = $fundStartDate->copy();
                        }

                        $targetMonths[] = [
                            'month_key' => $cursor->format('Y-m'),
                            'target_date' => $targetDate->toDateString(),
                            'day' => (int) $targetDate->day,
                            'month_start' => $cursor->toDateString(),
                            'month_end' => $cursor->copy()->endOfMonth()->toDateString(),
                        ];
                        $cursor->addMonthNoOverflow();
                    }
                }
            }
        } else {
            $month = self::normalizePeriodMonth($periodMonth);
            if ($month === null) {
                $conflicts[] = __('funds.rosca_fund_payments.validation.period_month_invalid');
            } else {
                $targetMonths[] = $month;
                if ($fund->start_date && $month['target_date'] < $fund->start_date->toDateString()) {
                    $conflicts[] = __('funds.rosca_fund_payments.validation.period_before_fund_start', [
                        'start' => $fund->start_date->toDateString(),
                    ]);
                }
            }
        }

        if ($fund->status !== 'active') {
            $conflicts[] = __('funds.rosca_fund_payments.validation.generate_fund_not_active');
        }
        if ($crossFundMismatchCount > 0) {
            $conflicts[] = __('funds.rosca_funds.validation.cross_fund_payment_mismatch', [
                'count' => $crossFundMismatchCount,
            ]);
        }
        if ($fund->isLegacyUntyped()) {
            $warnings[] = __('funds.rosca_fund_payments.generate_modal.untyped_fund_warning');
        }

        return [$targetMonths, $conflicts, $warnings];
    }

    /**
     * @param  Collection<int, RoscaFundPayment>  $memberPayments
     * @param  array<int, array{month_key: string, month_start: string, month_end: string}>  $targetMonths
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>, 2: array<string, int>}
     */
    private static function evaluateMemberForMonths(
        RoscaFundMember $member,
        Collection $memberPayments,
        array $targetMonths,
        bool $fullFund,
    ): array {
        $actualPaidCents = $memberPayments->sum(fn (RoscaFundPayment $p) => RoscaFundCalculator::toCents($p->paid_amount));
        $monthlyCents = RoscaFundCalculator::toCents($member->monthly_installment);
        $installmentsCount = max(1, (int) $member->installments_count);
        $storedObligationCents = RoscaFundCalculator::toCents($member->total_final_amount);
        $effectiveObligationCents = $storedObligationCents > 0
            ? $storedObligationCents
            : RoscaFundCalculator::obligationCents($installmentsCount, $monthlyCents);

        $skipCounts = [
            'existing_month' => 0,
            'completed_obligation' => 0,
            'max_installments_reached' => 0,
            'inactive' => 0,
            'zero_installment' => 0,
        ];

        $memberBlocker = match (true) {
            $member->status !== 'active' => 'inactive',
            $monthlyCents <= 0 => 'zero_installment',
            $effectiveObligationCents > 0 && $actualPaidCents >= $effectiveObligationCents => 'completed_obligation',
            default => null,
        };

        $items = [];
        $monthCount = count($targetMonths);

        if ($memberBlocker !== null) {
            if ($monthCount > 0) {
                $skipCounts[$memberBlocker] = $monthCount;
            }
        } else {
            $existingMonthKeys = $memberPayments
                ->map(fn (RoscaFundPayment $p) => $p->period_month?->format('Y-m'))
                ->filter()
                ->flip();

            $usedOrders = $memberPayments
                ->pluck('installment_order')
                ->map(static fn ($order): int => (int) $order)
                ->flip();
            $remainingSlots = $installmentsCount - $memberPayments->count();
            $nextOrder = 1;

            foreach ($targetMonths as $month) {
                if ($existingMonthKeys->has($month['month_key'])) {
                    $skipCounts['existing_month']++;

                    continue;
                }

                while ($usedOrders->has($nextOrder)) {
                    $nextOrder++;
                }

                if ($nextOrder > $installmentsCount || ($fullFund && $remainingSlots <= 0)) {
                    $skipCounts['max_installments_reached']++;

                    continue;
                }

                $items[] = [
                    'member_id' => (int) $member->id,
                    'period_month' => $month['target_date'],
                    'month_key' => $month['month_key'],
                    'installment_order' => $nextOrder,
                    'scheduled_cents' => $monthlyCents,
                    'scheduled_amount' => RoscaFundCalculator::fromCents($monthlyCents),
                ];

                $nextOrder++;
                $remainingSlots--;
            }
        }

        $toCreateCount = count($items);
        $skippedTotal = array_sum($skipCounts);
        $scheduledCents = $fullFund ? $toCreateCount * $monthlyCents : $monthlyCents;
        $firstItem = $items[0] ?? null;
        $lastItem = $toCreateCount > 0 ? $items[$toCreateCount - 1] : null;
        $periodRange = match (true) {
            $firstItem === null => null,
            $toCreateCount === 1 => $firstItem['period_month'],
            default => $firstItem['period_month'].' → '.$lastItem['period_month'],
        };

        $primarySkipCode = null;
        if ($toCreateCount === 0) {
            $primarySkipCode = $memberBlocker
                ?? ($skipCounts['existing_month'] > 0 && $skipCounts['max_installments_reached'] === 0
                    ? ($fullFund ? 'all_months_exist' : 'existing_month')
                    : ($skipCounts['max_installments_reached'] > 0 ? 'max_installments_reached' : null));
        }

        $row = [
            'member_id' => (int) $member->id,
            'turn_order' => (int) $member->turn_order,
            'full_name' => (string) $member->full_name,
            'status' => (string) $member->status,
            'installments_count' => $installmentsCount,
            'installment_order' => $firstItem['installment_order'] ?? null,
            'to_create_count' => $toCreateCount,
            'skipped_count' => $skippedTotal,
            'period_range' => $periodRange,
            'scheduled_cents' => $scheduledCents,
            'scheduled_amount' => RoscaFundCalculator::fromCents($scheduledCents),
            'actual_paid' => RoscaFundCalculator::fromCents($actualPaidCents),
            'total_obligation' => RoscaFundCalculator::fromCents($effectiveObligationCents),
            'remaining_obligation' => RoscaFundCalculator::fromCents(max(0, $effectiveObligationCents - $actualPaidCents)),
            'will_create' => $toCreateCount > 0,
            'skip_code' => $primarySkipCode,
            'skip_reason' => $primarySkipCode !== null
                ? __('funds.rosca_fund_payments.generate_modal.skip_reasons.'.$primarySkipCode)
                : null,
        ];

        return [$row, $items, $skipCounts];
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $lockedMembers
     */
    private static function persistGeneratedBatch(
        RoscaFund $lockedFund,
        Collection $lockedMembers,
        array $plan,
        ?string $notes,
        User $actor,
    ): array {
        $batchId = (string) Str::uuid();
        $timestamp = now()->toIso8601String();
        $cleanNotes = filled($notes) ? trim((string) $notes) : null;
        $membersById = $lockedMembers->keyBy('id');
        $createdIds = [];

        RoscaFundService::runInternalWrite(function () use ($lockedFund, $membersById, $plan, $batchId, $timestamp, $cleanNotes, $actor, &$createdIds): void {
            foreach ($plan['items'] as $item) {
                $payment = new RoscaFundPayment([
                    'rosca_fund_id' => $lockedFund->id,
                    'rosca_fund_member_id' => $item['member_id'],
                    'period_month' => $item['period_month'],
                    'installment_order' => $item['installment_order'],
                    'scheduled_amount' => $item['scheduled_amount'],
                    'paid_amount' => 0.00,
                    'payment_status' => FundPaymentStatus::UNPAID,
                    'is_bond_closed' => false,
                    'payment_date' => null,
                    'received_by' => null,
                    'notes' => $cleanNotes,
                    'metadata' => RoscaFundService::appendAuditLog(null, [
                        'action' => 'bulk_generated',
                        'scope' => $plan['scope'],
                        'batch_id' => $batchId,
                        'actor_id' => $actor->id,
                        'at' => $timestamp,
                        'period_month' => $item['period_month'],
                        'installment_order' => $item['installment_order'],
                        'scheduled_amount' => (float) $item['scheduled_amount'],
                    ]),
                ]);

                // Attach already-locked member relation to prevent N+1 SELECT inside creating() hook.
                if ($member = $membersById->get($item['member_id'])) {
                    $payment->setRelation('member', $member);
                }

                $payment->save();
                $createdIds[] = (int) $payment->id;
            }

            $lockedFund->metadata = RoscaFundService::appendAuditLog($lockedFund->metadata, [
                'action' => 'payments_batch_generated',
                'scope' => $plan['scope'],
                'batch_id' => $batchId,
                'actor_id' => $actor->id,
                'at' => $timestamp,
                'period_month' => $plan['period_month'],
                'period_label' => $plan['period_label'],
                'months_count' => (int) $plan['months_count'],
                'created_count' => count($createdIds),
                'skipped_count' => $plan['skipped_count'],
                'total_scheduled_amount' => (float) $plan['total_scheduled_amount'],
            ]);
            $lockedFund->saveQuietly();
        });

        return [
            'batch_id' => $batchId,
            'scope' => (string) $plan['scope'],
            'period_month' => (string) $plan['period_month'],
            'month_key' => (string) $plan['month_key'],
            'months_count' => (int) $plan['months_count'],
            'period_label' => (string) ($plan['period_label'] ?? $plan['month_key']),
            'created_count' => count($createdIds),
            'skipped_count' => (int) $plan['skipped_count'],
            'total_scheduled_amount' => (float) $plan['total_scheduled_amount'],
            'created_ids' => $createdIds,
        ];
    }

    /**
     * @return array{0: RoscaFundMember, 1: RoscaFundPayment}
     */
    private static function lockPaymentContext(RoscaFundPayment $payment): array
    {
        $lockedFund = RoscaFund::query()
            ->select(['id', 'status'])
            ->whereKey($payment->rosca_fund_id)
            ->lockForUpdate()
            ->first();

        if (! $lockedFund) {
            throw ValidationException::withMessages([
                'amount_to_pay' => __('funds.rosca_fund_payments.validation.payment_not_found'),
            ]);
        }

        $lockedMember = RoscaFundMember::query()
            ->where('rosca_fund_id', $lockedFund->id)
            ->whereKey($payment->rosca_fund_member_id)
            ->lockForUpdate()
            ->first();

        if (! $lockedMember) {
            throw ValidationException::withMessages([
                'rosca_fund_member_id' => __('funds.rosca_fund_payments.validation.member_fund_mismatch'),
            ]);
        }

        $lockedPayment = RoscaFundPayment::query()
            ->where('rosca_fund_id', $lockedFund->id)
            ->where('rosca_fund_member_id', $lockedMember->id)
            ->whereKey($payment->id)
            ->lockForUpdate()
            ->first();

        if (! $lockedPayment) {
            throw ValidationException::withMessages([
                'amount_to_pay' => __('funds.rosca_fund_payments.validation.payment_not_found'),
            ]);
        }

        return [$lockedMember, $lockedPayment];
    }

    private static function assertConfirmationAllowed(
        RoscaFundPayment $lockedPayment,
        int $addedCents,
        bool $closeBond,
        string $expectedFingerprint,
    ): void {
        self::assertFreshFingerprint(
            $expectedFingerprint,
            self::confirmationFingerprint($lockedPayment),
            'amount_to_pay',
        );

        if ($lockedPayment->is_bond_closed) {
            throw ValidationException::withMessages([
                'amount_to_pay' => __('funds.rosca_fund_payments.validation.bond_already_closed'),
            ]);
        }

        if ($lockedPayment->payment_status === FundPaymentStatus::PAID) {
            throw ValidationException::withMessages([
                'amount_to_pay' => __('funds.rosca_fund_payments.validation.already_paid'),
            ]);
        }

        $scheduledCents = RoscaFundCalculator::toCents($lockedPayment->scheduled_amount);
        $currentPaidCents = RoscaFundCalculator::toCents($lockedPayment->paid_amount);
        $remainingCents = max(0, $scheduledCents - $currentPaidCents);

        if ($addedCents > $remainingCents) {
            throw ValidationException::withMessages([
                'amount_to_pay' => __('funds.rosca_fund_payments.validation.exceeds_voucher_scheduled', [
                    'remaining' => number_format(RoscaFundCalculator::fromCents($remainingCents), 2),
                ]),
            ]);
        }

        if ($closeBond && ! self::canCloseBondForAmount($lockedPayment, RoscaFundCalculator::fromCents($addedCents))) {
            throw ValidationException::withMessages([
                'is_bond_closed' => __('funds.rosca_fund_payments.validation.cannot_close_partial_bond'),
            ]);
        }
    }

    private static function persistConfirmedPayment(
        RoscaFundPayment $payment,
        RoscaFundMember $member,
        int $addedCents,
        string $confirmedDate,
        bool $closeBond,
        ?string $notes,
        bool $updateNotes,
        User $actor,
        ?string $batchId = null,
    ): RoscaFundPayment {
        $before = [
            'paid_amount' => (float) $payment->paid_amount,
            'payment_status' => $payment->payment_status instanceof FundPaymentStatus
                ? $payment->payment_status->value
                : (string) $payment->payment_status,
            'payment_date' => $payment->payment_date?->toDateString(),
            'is_bond_closed' => (bool) $payment->is_bond_closed,
            'received_by' => $payment->received_by,
        ];

        $newPaidCents = RoscaFundCalculator::toCents($payment->paid_amount) + $addedCents;

        RoscaFundService::runInternalWrite(function () use ($payment, $member, $addedCents, $newPaidCents, $confirmedDate, $closeBond, $notes, $updateNotes, $before, $actor, $batchId): void {
            $payment->setRelation('member', $member);
            $payment->metadata = RoscaPaymentHistory::append($payment, $addedCents, $confirmedDate, (int) $actor->id);
            $payment->paid_amount = RoscaFundCalculator::fromCents($newPaidCents);
            $payment->payment_date = $confirmedDate;
            $payment->received_by = $actor->id;
            $payment->is_bond_closed = $closeBond;

            if ($updateNotes) {
                $payment->notes = filled($notes) ? trim((string) $notes) : null;
            }

            RoscaFundPayment::determineStatus($payment);

            $auditEntry = [
                'action' => 'payment_confirmed',
                'actor_id' => $actor->id,
                'at' => now()->toIso8601String(),
                'added_amount' => RoscaFundCalculator::fromCents($addedCents),
                'before' => $before,
                'after' => [
                    'paid_amount' => (float) $payment->paid_amount,
                    'payment_status' => $payment->payment_status instanceof FundPaymentStatus
                        ? $payment->payment_status->value
                        : (string) $payment->payment_status,
                    'payment_date' => $confirmedDate,
                    'is_bond_closed' => (bool) $payment->is_bond_closed,
                    'received_by' => $actor->id,
                ],
            ];

            if ($batchId !== null && trim($batchId) !== '') {
                $auditEntry['batch_id'] = $batchId;
            }

            $payment->metadata = RoscaFundService::appendAuditLog($payment->metadata, $auditEntry);

            $payment->save();
        });

        return $payment->fresh();
    }

    private static function authorizeGenerate(?User $actor): User
    {
        $resolved = $actor ?? auth()->user();
        if (! $resolved || ! Gate::forUser($resolved)->allows('create', RoscaFundPayment::class)) {
            throw new AuthorizationException(__('funds.rosca_fund_payments.validation.unauthorized_generate'));
        }

        return $resolved;
    }

    private static function authorizeConfirm(RoscaFundPayment $payment, ?User $actor): User
    {
        $resolved = $actor ?? auth()->user();
        if (! $resolved || ! Gate::forUser($resolved)->allows('update', $payment)) {
            throw new AuthorizationException(__('funds.rosca_fund_payments.validation.unauthorized_confirm'));
        }

        return $resolved;
    }

    private static function normalizeScope(string $scope): string
    {
        return $scope === self::SCOPE_FULL_FUND
            ? self::SCOPE_FULL_FUND
            : self::SCOPE_SINGLE_MONTH;
    }

    private static function requireValidScope(string $scope): string
    {
        if (! in_array($scope, [self::SCOPE_SINGLE_MONTH, self::SCOPE_FULL_FUND], true)) {
            throw ValidationException::withMessages([
                'generation_scope' => __('funds.rosca_fund_payments.validation.generation_scope_invalid'),
            ]);
        }

        return $scope;
    }

    /**
     * @return array{month_key: string, month_start: string, month_end: string}
     */
    private static function requireValidPeriodMonth(mixed $periodMonth): array
    {
        $month = self::normalizePeriodMonth($periodMonth);
        if ($month === null) {
            throw ValidationException::withMessages([
                'period_month' => __('funds.rosca_fund_payments.validation.period_month_invalid'),
            ]);
        }

        return $month;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private static function validateConfirmationInputs(
        float $amountToPay,
        mixed $paymentDate,
        string $expectedFingerprint,
    ): array {
        self::assertFingerprintPresent($expectedFingerprint, 'amount_to_pay');

        $addedCents = RoscaFundCalculator::toCents($amountToPay);
        if ($addedCents <= 0) {
            throw ValidationException::withMessages([
                'amount_to_pay' => __('funds.rosca_fund_payments.validation.confirm_amount_positive'),
            ]);
        }

        if (blank($paymentDate)) {
            throw ValidationException::withMessages([
                'payment_date' => __('funds.rosca_fund_payments.validation.payment_date_required'),
            ]);
        }

        try {
            $confirmedDate = ($paymentDate instanceof DateTimeInterface
                ? Carbon::instance($paymentDate)
                : Carbon::parse((string) $paymentDate))->toDateString();
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'payment_date' => __('funds.rosca_fund_payments.validation.payment_date_invalid'),
            ]);
        }

        return [$addedCents, $confirmedDate];
    }

    private static function assertPlanExecutable(array $plan, string $expectedFingerprint): void
    {
        if ($plan['has_conflicts']) {
            throw ValidationException::withMessages([
                'rosca_fund_id' => $plan['conflicts'][0],
            ]);
        }

        self::assertFreshFingerprint($expectedFingerprint, $plan['fingerprint'], 'rosca_fund_id');

        if ($plan['to_create_count'] === 0) {
            throw ValidationException::withMessages([
                'rosca_fund_id' => __('funds.rosca_fund_payments.validation.nothing_to_generate'),
            ]);
        }
    }

    private static function assertFingerprintPresent(string $expected, string $field): void
    {
        if (trim($expected) === '') {
            throw ValidationException::withMessages([$field => __('funds.rosca_funds.validation.preview_fingerprint_required')]);
        }
    }

    private static function assertFreshFingerprint(string $expected, string $actual, string $field): void
    {
        self::assertFingerprintPresent($expected, $field);

        if (! hash_equals($expected, $actual)) {
            throw ValidationException::withMessages([$field => __('funds.rosca_funds.validation.preview_stale')]);
        }
    }

    private static function resolveProjectedStatus(int $projectedPaidCents, int $scheduledCents): FundPaymentStatus
    {
        return match (true) {
            $projectedPaidCents >= $scheduledCents && $scheduledCents > 0 => FundPaymentStatus::PAID,
            $projectedPaidCents > 0 => FundPaymentStatus::PARTIAL,
            default => FundPaymentStatus::UNPAID,
        };
    }

    /**
     * Count (member_id, Y-m) buckets that already contain more than one voucher.
     *
     * @param  Collection<int, RoscaFundPayment>  $fundPayments
     */
    private static function countDuplicateMemberMonths(Collection $fundPayments): int
    {
        $counts = [];

        foreach ($fundPayments as $payment) {
            $monthKey = $payment->period_month?->format('Y-m');
            if ($monthKey === null) {
                continue;
            }

            $bucket = ((int) $payment->rosca_fund_member_id).':'.$monthKey;
            $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;
        }

        return count(array_filter($counts, static fn (int $count): bool => $count > 1));
    }

    private static function sumMemberActualPaidCents(int $memberId): int
    {
        return RoscaFundCalculator::toCents(
            RoscaFundPayment::query()
                ->where('rosca_fund_member_id', $memberId)
                ->selectRaw('COALESCE(SUM(paid_amount), 0) as paid_sum')
                ->value('paid_sum') ?? 0
        );
    }
}
