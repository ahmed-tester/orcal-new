<?php

namespace App\Services\Financial\Funds;

use App\Enums\FundPaymentStatus;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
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

    /**
     * @return array{month_key: string, month_start: string, month_end: string}|null
     */
    public static function normalizePeriodMonth(mixed $periodMonth): ?array
    {
        if (blank($periodMonth)) {
            return null;
        }

        try {
            $parsed = ($periodMonth instanceof DateTimeInterface
                ? Carbon::instance($periodMonth)
                : Carbon::parse((string) $periodMonth))->startOfMonth();
        } catch (Throwable) {
            return null;
        }

        return [
            'month_key' => $parsed->format('Y-m'),
            'month_start' => $parsed->toDateString(),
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

    public static function previewGenerationById(mixed $fundId, mixed $periodMonth): ?array
    {
        if (! is_numeric($fundId)) {
            return null;
        }

        $fund = RoscaFund::query()
            ->select(['id', 'fund_name', 'status', 'installment_type', 'monthly_installment', 'start_date'])
            ->find((int) $fundId);

        return $fund ? self::previewGeneration($fund, $periodMonth) : null;
    }

    public static function previewGeneration(RoscaFund $fund, mixed $periodMonth): array
    {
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

        return self::buildGenerationPlan($fund, $periodMonth, $members, $payments, $mismatches);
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
    ): array {
        $month = self::normalizePeriodMonth($periodMonth);
        $orderedMembers = $members->sortBy([['turn_order', 'asc'], ['id', 'asc']])->values();
        [$conflicts, $warnings] = self::resolveGenerationAlerts($fund, $month, $crossFundMismatchCount);

        $paymentsByMember = $fundPayments->groupBy('rosca_fund_member_id');
        $rows = [];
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
            $row = self::evaluateMemberForMonth($member, $memberPayments, $month);
            $rows[] = $row;

            if ($row['will_create']) {
                $toCreateCount++;
                $totalScheduledCents += $row['scheduled_cents'];
            } elseif ($row['skip_code'] !== null) {
                $skippedCount++;
                $skippedBreakdown[$row['skip_code']]++;
            }
        }

        $fingerprint = $month !== null
            ? self::generationFingerprint($fund, $month['month_key'], $orderedMembers, $fundPayments, $crossFundMismatchCount)
            : '';

        return [
            'fund_id' => (int) $fund->id,
            'fund_name' => (string) $fund->fund_name,
            'period_month' => $month['month_start'] ?? null,
            'month_key' => $month['month_key'] ?? null,
            'members_count' => $orderedMembers->count(),
            'to_create_count' => $toCreateCount,
            'skipped_count' => $skippedCount,
            'skipped_breakdown' => $skippedBreakdown,
            'total_scheduled_amount' => RoscaFundCalculator::fromCents($totalScheduledCents),
            'rows' => $rows,
            'conflicts' => $conflicts,
            'has_conflicts' => $conflicts !== [],
            'warnings' => $warnings,
            'has_warnings' => $warnings !== [],
            'can_generate' => $conflicts === [] && $toCreateCount > 0,
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $members
     * @param  Collection<int, RoscaFundPayment>  $fundPayments
     */
    public static function generationFingerprint(
        RoscaFund $fund,
        string $monthKey,
        Collection $members,
        Collection $fundPayments,
        int $crossFundMismatchCount = 0,
    ): string {
        $payload = [
            'fund' => [
                'id' => (int) $fund->id,
                'status' => (string) $fund->status,
                'type' => $fund->installment_type?->value,
                'monthly' => RoscaFundCalculator::toCents($fund->monthly_installment),
                'start_date' => $fund->start_date?->toDateString(),
            ],
            'month' => $monthKey,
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
     *     period_month: string,
     *     month_key: string,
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
    ): array {
        $resolvedActor = self::authorizeGenerate($actor);
        self::assertFingerprintPresent($expectedFingerprint, 'rosca_fund_id');
        $month = self::requireValidPeriodMonth($periodMonth);
        $fundId = $fund instanceof RoscaFund ? (int) $fund->id : $fund;

        return DB::transaction(function () use ($fundId, $month, $notes, $expectedFingerprint, $resolvedActor): array {
            $lockedFund = RoscaFund::query()
                ->select(['id', 'fund_name', 'status', 'installment_type', 'monthly_installment', 'start_date', 'metadata'])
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
            $plan = self::buildGenerationPlan($lockedFund, $month['month_start'], $lockedMembers, $lockedPayments, $mismatches);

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
            'period_month' => $payment->period_month?->format('Y-m') ?? '—',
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
     * @param  array{month_key: string, month_start: string, month_end: string}|null  $month
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private static function resolveGenerationAlerts(RoscaFund $fund, ?array $month, int $crossFundMismatchCount): array
    {
        $conflicts = [];
        $warnings = [];

        if ($month === null) {
            $conflicts[] = __('funds.rosca_fund_payments.validation.period_month_invalid');
        }
        if ($fund->status !== 'active') {
            $conflicts[] = __('funds.rosca_fund_payments.validation.generate_fund_not_active');
        }
        if ($month !== null && $fund->start_date && $month['month_key'] < $fund->start_date->format('Y-m')) {
            $conflicts[] = __('funds.rosca_fund_payments.validation.period_before_fund_start', [
                'start' => $fund->start_date->format('Y-m'),
            ]);
        }
        if ($crossFundMismatchCount > 0) {
            $conflicts[] = __('funds.rosca_funds.validation.cross_fund_payment_mismatch', [
                'count' => $crossFundMismatchCount,
            ]);
        }
        if ($fund->isLegacyUntyped()) {
            $warnings[] = __('funds.rosca_fund_payments.generate_modal.untyped_fund_warning');
        }

        return [$conflicts, $warnings];
    }

    /**
     * @param  Collection<int, RoscaFundPayment>  $memberPayments
     * @param  array{month_key: string, month_start: string, month_end: string}|null  $month
     */
    private static function evaluateMemberForMonth(
        RoscaFundMember $member,
        Collection $memberPayments,
        ?array $month,
    ): array {
        $actualPaidCents = $memberPayments->sum(fn (RoscaFundPayment $p) => RoscaFundCalculator::toCents($p->paid_amount));
        $monthlyCents = RoscaFundCalculator::toCents($member->monthly_installment);
        $installmentsCount = max(1, (int) $member->installments_count);
        $storedObligationCents = RoscaFundCalculator::toCents($member->total_final_amount);
        $effectiveObligationCents = $storedObligationCents > 0
            ? $storedObligationCents
            : RoscaFundCalculator::obligationCents($installmentsCount, $monthlyCents);

        $nextOrder = max(1, ((int) ($memberPayments->max('installment_order') ?? 0)) + 1);
        $hasRecordInMonth = $month !== null && $memberPayments->contains(
            fn (RoscaFundPayment $p) => $p->period_month?->format('Y-m') === $month['month_key']
        );

        $skipCode = match (true) {
            $member->status !== 'active' => 'inactive',
            $monthlyCents <= 0 => 'zero_installment',
            $effectiveObligationCents > 0 && $actualPaidCents >= $effectiveObligationCents => 'completed_obligation',
            $hasRecordInMonth => 'existing_month',
            $nextOrder > $installmentsCount => 'max_installments_reached',
            default => null,
        };

        $willCreate = $skipCode === null && $month !== null;

        return [
            'member_id' => (int) $member->id,
            'turn_order' => (int) $member->turn_order,
            'full_name' => (string) $member->full_name,
            'status' => (string) $member->status,
            'installments_count' => $installmentsCount,
            'installment_order' => $willCreate ? $nextOrder : null,
            'scheduled_cents' => $monthlyCents,
            'scheduled_amount' => RoscaFundCalculator::fromCents($monthlyCents),
            'actual_paid' => RoscaFundCalculator::fromCents($actualPaidCents),
            'total_obligation' => RoscaFundCalculator::fromCents($effectiveObligationCents),
            'remaining_obligation' => RoscaFundCalculator::fromCents(max(0, $effectiveObligationCents - $actualPaidCents)),
            'will_create' => $willCreate,
            'skip_code' => $skipCode,
            'skip_reason' => $skipCode !== null
                ? __('funds.rosca_fund_payments.generate_modal.skip_reasons.'.$skipCode)
                : null,
        ];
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
            foreach ($plan['rows'] as $row) {
                if (! $row['will_create']) {
                    continue;
                }

                $payment = new RoscaFundPayment([
                    'rosca_fund_id' => $lockedFund->id,
                    'rosca_fund_member_id' => $row['member_id'],
                    'period_month' => $plan['period_month'],
                    'installment_order' => $row['installment_order'],
                    'scheduled_amount' => $row['scheduled_amount'],
                    'paid_amount' => 0.00,
                    'payment_status' => FundPaymentStatus::UNPAID,
                    'is_bond_closed' => false,
                    'payment_date' => null,
                    'received_by' => null,
                    'notes' => $cleanNotes,
                    'metadata' => RoscaFundService::appendAuditLog(null, [
                        'action' => 'bulk_generated',
                        'batch_id' => $batchId,
                        'actor_id' => $actor->id,
                        'at' => $timestamp,
                        'period_month' => $plan['period_month'],
                        'installment_order' => $row['installment_order'],
                        'scheduled_amount' => (float) $row['scheduled_amount'],
                    ]),
                ]);

                // Attach already-locked member relation to prevent N+1 SELECT inside creating() hook.
                if ($member = $membersById->get($row['member_id'])) {
                    $payment->setRelation('member', $member);
                }

                $payment->save();
                $createdIds[] = (int) $payment->id;
            }

            $lockedFund->metadata = RoscaFundService::appendAuditLog($lockedFund->metadata, [
                'action' => 'payments_batch_generated',
                'batch_id' => $batchId,
                'actor_id' => $actor->id,
                'at' => $timestamp,
                'period_month' => $plan['period_month'],
                'created_count' => count($createdIds),
                'skipped_count' => $plan['skipped_count'],
                'total_scheduled_amount' => (float) $plan['total_scheduled_amount'],
            ]);
            $lockedFund->saveQuietly();
        });

        return [
            'batch_id' => $batchId,
            'period_month' => (string) $plan['period_month'],
            'month_key' => (string) $plan['month_key'],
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

        RoscaFundService::runInternalWrite(function () use ($payment, $member, $addedCents, $newPaidCents, $confirmedDate, $closeBond, $notes, $updateNotes, $before, $actor): void {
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

            $payment->metadata = RoscaFundService::appendAuditLog($payment->metadata, [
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
            ]);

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
