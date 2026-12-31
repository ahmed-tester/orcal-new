<?php

namespace App\Services\Financial\Funds;

use App\Enums\RoscaInstallmentType;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\Financial\Funds\Deletion\RoscaDeletionService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Transactional write coordinator for ROSCA funds, members, payments, payouts,
 * legacy settlement, and deletion guards using unified fund-first current-read locking.
 */
class RoscaFundService
{
    private static bool $internalWrite = false;

    public static function isInternalWrite(): bool
    {
        return self::$internalWrite;
    }

    public static function canManageFundAndMembers(?User $user, RoscaFund $fund): bool
    {
        if (! $user) {
            return false;
        }

        return Gate::forUser($user)->allows('update', $fund)
            && Gate::forUser($user)->allows('update', new RoscaFundMember(['rosca_fund_id' => $fund->id]));
    }

    public static function applyFundTypeOrInstallmentChange(
        RoscaFund $fund,
        RoscaInstallmentType $targetType,
        ?float $targetMonthlyInstallment,
        string $expectedFingerprint,
        ?User $actor = null,
    ): RoscaFund {
        $resolvedActor = $actor ?? auth()->user();
        if (! self::canManageFundAndMembers($resolvedActor, $fund)) {
            throw new AuthorizationException(__('funds.rosca_funds.validation.unauthorized_fund_and_member_update'));
        }

        self::assertFingerprintPresent($expectedFingerprint, 'installment_type');

        return DB::transaction(function () use ($fund, $targetType, $targetMonthlyInstallment, $expectedFingerprint, $resolvedActor): RoscaFund {
            $lockedFund = RoscaFund::query()->whereKey($fund->id)->lockForUpdate()->firstOrFail();
            $members = RoscaFundMember::query()->where('rosca_fund_id', $lockedFund->id)->orderBy('id')->lockForUpdate()->get();
            $paidMap = RoscaFundCalculator::memberPaidCentsMap($lockedFund->id, forUpdate: true);

            $mismatches = RoscaFundCalculator::countCrossFundPaymentMismatches($lockedFund->id, forUpdate: true);
            if ($mismatches > 0) {
                throw ValidationException::withMessages([
                    'installment_type' => __('funds.rosca_funds.validation.cross_fund_payment_mismatch', ['count' => $mismatches]),
                ]);
            }

            self::assertFreshFingerprint($expectedFingerprint, RoscaFundCalculator::fundStateFingerprint($lockedFund, $members, $paidMap), 'installment_type');

            $targetMonthlyCents = $targetType === RoscaInstallmentType::FIXED
                ? RoscaFundCalculator::toCents($targetMonthlyInstallment ?? $lockedFund->monthly_installment)
                : 0;

            if ($targetType === RoscaInstallmentType::FIXED) {
                self::assertFixedConversionValid($members, $paidMap, $targetMonthlyCents);
            }

            $before = [
                'installment_type' => $lockedFund->installment_type?->value,
                'monthly_installment' => (float) $lockedFund->monthly_installment,
                'total_pool_amount' => (float) $lockedFund->total_pool_amount,
            ];

            self::withInternalWrite(function () use ($lockedFund, $members, $paidMap, $targetType, $targetMonthlyCents, $before, $resolvedActor): void {
                $lockedFund->installment_type = $targetType;

                if ($targetType === RoscaInstallmentType::FIXED) {
                    $lockedFund->monthly_installment = RoscaFundCalculator::fromCents($targetMonthlyCents);
                    $lockedFund->total_pool_amount = RoscaFundCalculator::fromCents(max(0, (int) $lockedFund->members_count) * $targetMonthlyCents);
                    self::applyUniformInstallmentToMembers($members, $paidMap, $targetMonthlyCents);
                } else {
                    $lockedFund->monthly_installment = 0.00;
                    $monthlySumCents = $members->sum(fn (RoscaFundMember $m) => RoscaFundCalculator::toCents($m->monthly_installment));
                    $lockedFund->total_pool_amount = RoscaFundCalculator::fromCents($monthlySumCents);
                }

                $lockedFund->metadata = self::appendAuditEntry($lockedFund->metadata, [
                    'action' => 'fund_type_or_installment_change',
                    'actor_id' => $resolvedActor->id,
                    'at' => now()->toIso8601String(),
                    'before' => $before,
                    'after' => [
                        'installment_type' => $lockedFund->installment_type?->value,
                        'monthly_installment' => (float) $lockedFund->monthly_installment,
                        'total_pool_amount' => (float) $lockedFund->total_pool_amount,
                    ],
                ]);
                $lockedFund->saveQuietly();
            });

            return $lockedFund->fresh();
        });
    }

    public static function confirmLegacyPayoutSettlement(
        RoscaFund $fund,
        string $expectedFingerprint,
        ?string $reason = null,
        ?User $actor = null,
    ): array {
        $resolvedActor = $actor ?? auth()->user();
        if (! self::canManageFundAndMembers($resolvedActor, $fund)) {
            throw new AuthorizationException(__('funds.rosca_funds.validation.unauthorized_fund_and_member_update'));
        }

        self::assertFingerprintPresent($expectedFingerprint, 'settlement');

        return DB::transaction(function () use ($fund, $expectedFingerprint, $reason, $resolvedActor): array {
            $lockedFund = RoscaFund::query()->whereKey($fund->id)->lockForUpdate()->firstOrFail();
            $members = RoscaFundMember::query()->where('rosca_fund_id', $lockedFund->id)->orderBy('id')->lockForUpdate()->get();
            $paidMap = RoscaFundCalculator::memberPaidCentsMap($lockedFund->id, forUpdate: true);

            $mismatches = RoscaFundCalculator::countCrossFundPaymentMismatches($lockedFund->id, forUpdate: true);
            if ($mismatches > 0) {
                throw ValidationException::withMessages([
                    'settlement' => __('funds.rosca_funds.validation.cross_fund_payment_mismatch', ['count' => $mismatches]),
                ]);
            }

            self::assertFreshFingerprint($expectedFingerprint, RoscaFundCalculator::fundStateFingerprint($lockedFund, $members, $paidMap), 'settlement');

            $unsettled = $members->filter(fn (RoscaFundMember $m) => (bool) $m->has_received_payout && $m->payout_amount === null)->values();
            $settledCount = 0;
            $totalSettledCents = 0;
            $actorId = $resolvedActor->id;
            $timestamp = now()->toIso8601String();

            self::withInternalWrite(function () use ($unsettled, $lockedFund, $reason, $actorId, $timestamp, &$settledCount, &$totalSettledCents): void {
                foreach ($unsettled as $member) {
                    $amountCents = RoscaFundCalculator::toCents($member->total_final_amount);
                    if ($amountCents <= 0) {
                        throw ValidationException::withMessages([
                            'settlement' => __('funds.rosca_funds.validation.legacy_payout_zero_amount', ['member' => $member->full_name]),
                        ]);
                    }

                    $member->payout_amount = RoscaFundCalculator::fromCents($amountCents);
                    $member->metadata = self::appendAuditEntry($member->metadata, [
                        'action' => 'legacy_payout_settled',
                        'actor_id' => $actorId,
                        'at' => $timestamp,
                        'before' => ['payout_amount' => null],
                        'after' => ['payout_amount' => (float) $member->payout_amount],
                        'reason' => $reason ?: 'legacy_settlement',
                    ]);
                    $member->saveQuietly();

                    $settledCount++;
                    $totalSettledCents += $amountCents;
                }

                if ($settledCount > 0) {
                    $lockedFund->metadata = self::appendAuditEntry($lockedFund->metadata, [
                        'action' => 'legacy_payouts_batch_settled',
                        'actor_id' => $actorId,
                        'at' => $timestamp,
                        'settled_count' => $settledCount,
                        'total_settled_amount' => RoscaFundCalculator::fromCents($totalSettledCents),
                        'reason' => $reason ?: 'legacy_settlement',
                    ]);
                    $lockedFund->saveQuietly();
                }
            });

            $snapshot = RoscaFundCalculator::fundSnapshot($lockedFund->id, forUpdate: true);

            return [
                'settled_count' => $settledCount,
                'remaining_unsettled_count' => $snapshot['unsettled_legacy_payouts_count'],
                'total_settled_amount' => RoscaFundCalculator::fromCents($totalSettledCents),
                'available_balance' => RoscaFundCalculator::fromCents($snapshot['available_balance_cents']),
            ];
        });
    }

    public static function confirmMemberPayout(
        RoscaFundMember $member,
        ?string $payoutDate,
        string $expectedFingerprint,
        ?User $actor = null,
    ): RoscaFundMember {
        $resolvedActor = $actor ?? auth()->user();
        if (! $resolvedActor || ! Gate::forUser($resolvedActor)->allows('update', $member)) {
            throw new AuthorizationException(__('funds.rosca_fund_members.validation.unauthorized_payout'));
        }

        self::assertFingerprintPresent($expectedFingerprint, 'payout');

        return DB::transaction(function () use ($member, $payoutDate, $expectedFingerprint, $resolvedActor): RoscaFundMember {
            $lockedFund = RoscaFund::query()->whereKey($member->rosca_fund_id)->lockForUpdate()->firstOrFail();
            $lockedMember = RoscaFundMember::query()->where('rosca_fund_id', $lockedFund->id)->whereKey($member->id)->lockForUpdate()->firstOrFail();

            $snapshot = RoscaFundCalculator::fundSnapshot($lockedFund->id, forUpdate: true);
            self::assertFreshFingerprint($expectedFingerprint, RoscaFundCalculator::payoutPreviewFingerprint($lockedFund, $lockedMember, $snapshot), 'payout');

            $expectedPayoutCents = RoscaFundCalculator::toCents($lockedMember->total_final_amount);
            $blockingReason = RoscaFundCalculator::resolvePayoutBlockingReason($lockedFund, $lockedMember, $snapshot, $expectedPayoutCents);
            if ($blockingReason !== null) {
                throw ValidationException::withMessages(['payout' => $blockingReason]);
            }

            $confirmedDate = $payoutDate ?: now()->toDateString();

            self::withInternalWrite(function () use ($lockedMember, $expectedPayoutCents, $confirmedDate, $snapshot, $resolvedActor): void {
                $lockedMember->has_received_payout = true;
                $lockedMember->payout_date = $confirmedDate;
                $lockedMember->payout_amount = RoscaFundCalculator::fromCents($expectedPayoutCents);
                $lockedMember->metadata = self::appendAuditEntry($lockedMember->metadata, [
                    'action' => 'payout_confirmed',
                    'actor_id' => $resolvedActor->id,
                    'at' => now()->toIso8601String(),
                    'before' => ['has_received_payout' => false, 'payout_date' => null, 'payout_amount' => null],
                    'after' => ['has_received_payout' => true, 'payout_date' => $confirmedDate, 'payout_amount' => (float) $lockedMember->payout_amount],
                    'balance_before' => RoscaFundCalculator::fromCents($snapshot['available_balance_cents']),
                    'balance_after' => RoscaFundCalculator::fromCents($snapshot['available_balance_cents'] - $expectedPayoutCents),
                ]);
                $lockedMember->saveQuietly();
            });

            return $lockedMember->fresh();
        });
    }

    public static function createMember(array $data): RoscaFundMember
    {
        $fundId = (int) ($data['rosca_fund_id'] ?? 0);
        if ($fundId <= 0) {
            throw ValidationException::withMessages(['rosca_fund_id' => __('funds.rosca_fund_members.validation.fund_required')]);
        }
        if (($data['status'] ?? 'active') === 'dropped') {
            throw ValidationException::withMessages(['status' => __('funds.rosca_fund_members.validation.dropped_status_disabled')]);
        }

        return DB::transaction(function () use ($fundId, $data): RoscaFundMember {
            $lockedFund = RoscaFund::query()->whereKey($fundId)->lockForUpdate()->firstOrFail();
            $installmentsCount = max(1, (int) ($data['installments_count'] ?? $lockedFund->members_count ?? 1));
            $monthlyCents = $lockedFund->installment_type === RoscaInstallmentType::FIXED
                ? RoscaFundCalculator::toCents($lockedFund->monthly_installment)
                : RoscaFundCalculator::toCents($data['monthly_installment'] ?? 0);

            if ($monthlyCents <= 0) {
                throw ValidationException::withMessages(['monthly_installment' => __('funds.rosca_fund_members.validation.monthly_installment_positive')]);
            }

            $turnOrder = max(1, (int) ($data['turn_order'] ?? 1));
            $payoutMonth = RoscaFund::calculatePayoutMonth($lockedFund->start_date, $turnOrder);
            self::assertUniqueTurnAndPayoutMonth($lockedFund, $turnOrder, $payoutMonth);

            $clean = $data;
            unset($clean['payout_amount'], $clean['total_final_amount'], $clean['remaining_amount']);
            $clean['rosca_fund_id'] = $lockedFund->id;
            $clean['turn_order'] = $turnOrder;
            $clean['payout_month'] = $payoutMonth;
            $clean['installments_count'] = $installmentsCount;
            $clean['monthly_installment'] = RoscaFundCalculator::fromCents($monthlyCents);
            $clean['paid_amount'] = 0.00;
            $clean['has_received_payout'] = false;
            $clean['payout_date'] = null;

            $member = self::withInternalWrite(fn () => RoscaFundMember::create($clean));
            self::syncVariableFundPool($lockedFund);

            return $member->fresh();
        });
    }

    public static function updateMember(RoscaFundMember $member, array $data): RoscaFundMember
    {
        return DB::transaction(function () use ($member, $data): RoscaFundMember {
            $lockedFund = RoscaFund::query()->whereKey($member->rosca_fund_id)->lockForUpdate()->firstOrFail();
            $lockedMember = RoscaFundMember::query()->where('rosca_fund_id', $lockedFund->id)->whereKey($member->id)->lockForUpdate()->firstOrFail();

            self::assertMemberUpdateAllowed($lockedMember, $data);

            $installmentsCount = array_key_exists('installments_count', $data) ? (int) $data['installments_count'] : (int) $lockedMember->installments_count;
            if ($installmentsCount < 1) {
                throw ValidationException::withMessages(['installments_count' => __('funds.rosca_fund_members.validation.installments_count_positive')]);
            }

            $isFixedFund = $lockedFund->installment_type === RoscaInstallmentType::FIXED;
            $monthlyCents = $isFixedFund
                ? RoscaFundCalculator::toCents($lockedFund->monthly_installment)
                : RoscaFundCalculator::toCents($data['monthly_installment'] ?? $lockedMember->monthly_installment);

            if ($monthlyCents <= 0) {
                throw ValidationException::withMessages(['monthly_installment' => __('funds.rosca_fund_members.validation.monthly_installment_positive')]);
            }

            self::assertObligationCoversActualPaid($lockedMember, $installmentsCount, $monthlyCents, $isFixedFund);

            $turnOrder = array_key_exists('turn_order', $data) ? max(1, (int) $data['turn_order']) : (int) $lockedMember->turn_order;
            $turnChanged = $turnOrder !== (int) $lockedMember->turn_order;
            $shouldComputePayoutMonth = $turnChanged || $lockedMember->payout_month === null;
            $payoutMonth = $shouldComputePayoutMonth
                ? RoscaFund::calculatePayoutMonth($lockedFund->start_date, $turnOrder)
                : $lockedMember->payout_month?->toDateString();
            $parsedPayoutMonth = self::parseOptionalPayoutMonth($payoutMonth);
            $monthChanged = $parsedPayoutMonth?->format('Y-m') !== $lockedMember->payout_month?->format('Y-m');

            if ($turnChanged || $monthChanged) {
                self::assertUniqueTurnAndPayoutMonth(
                    $lockedFund,
                    $turnChanged ? $turnOrder : null,
                    $monthChanged ? $payoutMonth : null,
                    $lockedMember->id,
                );
            }

            $clean = $data;
            unset($clean['rosca_fund_id'], $clean['paid_amount'], $clean['total_final_amount'], $clean['remaining_amount'], $clean['has_received_payout'], $clean['payout_date'], $clean['payout_amount'], $clean['payout_month']);
            $clean['turn_order'] = $turnOrder;
            if ($shouldComputePayoutMonth) {
                $clean['payout_month'] = $payoutMonth;
            }
            $clean['installments_count'] = $installmentsCount;
            $clean['monthly_installment'] = RoscaFundCalculator::fromCents($monthlyCents);

            self::withInternalWrite(function () use ($lockedMember, $clean): void {
                $lockedMember->fill($clean);
                $lockedMember->save();
            });

            self::syncVariableFundPool($lockedFund);

            return $lockedMember->fresh();
        });
    }

    public static function savePayment(array $data, ?RoscaFundPayment $existing = null): RoscaFundPayment
    {
        $member = self::resolveAndValidatePaymentMember($data, $existing);

        return DB::transaction(function () use ($member, $data, $existing): RoscaFundPayment {
            $lockedFund = RoscaFund::query()->whereKey($member->rosca_fund_id)->lockForUpdate()->firstOrFail();
            $lockedMember = RoscaFundMember::query()->where('rosca_fund_id', $lockedFund->id)->whereKey($member->id)->lockForUpdate()->firstOrFail();

            $newPaidCents = RoscaFundCalculator::toCents($data['paid_amount'] ?? ($existing?->paid_amount ?? 0));

            if ($newPaidCents < 0) {
                throw ValidationException::withMessages(['paid_amount' => __('funds.rosca_fund_payments.validation.amount_non_negative')]);
            }

            if ($existing) {
                $lockedPayment = RoscaFundPayment::query()->where('rosca_fund_id', $lockedFund->id)->where('rosca_fund_member_id', $lockedMember->id)->whereKey($existing->id)->lockForUpdate()->firstOrFail();
                $expected = $data['payment_fingerprint'] ?? RoscaPaymentBatchService::confirmationFingerprint($existing);
                self::assertFreshFingerprint((string) $expected, RoscaPaymentBatchService::confirmationFingerprint($lockedPayment), 'paid_amount');
                $oldPaidCents = RoscaFundCalculator::toCents($lockedPayment->paid_amount);
                $lockedScheduledCents = RoscaFundCalculator::toCents($lockedPayment->scheduled_amount);

                if ($newPaidCents > $lockedScheduledCents && $newPaidCents > $oldPaidCents) {
                    throw ValidationException::withMessages([
                        'paid_amount' => __('funds.rosca_fund_payments.validation.paid_exceeds_scheduled', [
                            'scheduled' => number_format(RoscaFundCalculator::fromCents($lockedScheduledCents), 2),
                        ]),
                    ]);
                }

                if ($newPaidCents < $oldPaidCents) {
                    self::assertCollectionReductionAllowed($lockedFund->id, $oldPaidCents - $newPaidCents, forUpdate: true);
                }

                $clean = $data;
                unset($clean['rosca_fund_id'], $clean['rosca_fund_member_id'], $clean['scheduled_amount'], $clean['payment_fingerprint'], $clean['metadata'], $clean['received_by']);
                self::assertPaymentSlotAvailable($lockedFund, $lockedMember, $clean, $lockedPayment);
                $clean = self::prepareManualPaymentUpdate($lockedPayment, $clean, $newPaidCents);

                self::withInternalWrite(function () use ($lockedPayment, $clean): void {
                    $lockedPayment->fill($clean);
                    $lockedPayment->save();
                });

                self::reaggregateMemberPaid($lockedMember, forUpdate: true);

                return $lockedPayment->fresh();
            }

            if ($lockedFund->status !== 'active') {
                throw ValidationException::withMessages([
                    'rosca_fund_id' => __('funds.rosca_fund_payments.validation.generate_fund_not_active'),
                ]);
            }

            if ($lockedMember->status !== 'active') {
                throw ValidationException::withMessages([
                    'rosca_fund_member_id' => __('funds.rosca_fund_payments.validation.member_not_active'),
                ]);
            }

            $authoritativeScheduledCents = max(0, RoscaFundCalculator::toCents($lockedMember->monthly_installment));

            if ($newPaidCents > $authoritativeScheduledCents) {
                throw ValidationException::withMessages([
                    'paid_amount' => __('funds.rosca_fund_payments.validation.paid_exceeds_scheduled', [
                        'scheduled' => number_format(RoscaFundCalculator::fromCents($authoritativeScheduledCents), 2),
                    ]),
                ]);
            }

            $clean = $data;
            unset($clean['payment_fingerprint']);
            $clean['rosca_fund_id'] = $lockedFund->id;
            $clean['rosca_fund_member_id'] = $lockedMember->id;
            $clean['scheduled_amount'] = RoscaFundCalculator::fromCents($authoritativeScheduledCents);
            self::assertPaymentSlotAvailable($lockedFund, $lockedMember, $clean);

            $payment = self::withInternalWrite(fn () => RoscaFundPayment::create($clean));
            self::reaggregateMemberPaid($lockedMember, forUpdate: true);

            return $payment->fresh();
        });
    }

    public static function nextAvailableInstallmentOrder(int $fundId, int $memberId): int
    {
        $usedOrders = RoscaFundPayment::query()
            ->where('rosca_fund_id', $fundId)
            ->where('rosca_fund_member_id', $memberId)
            ->pluck('installment_order')
            ->map(static fn ($order): int => (int) $order)
            ->flip();

        $order = 1;
        while ($usedOrders->has($order)) {
            $order++;
        }

        return $order;
    }

    /** Check new or moved installment slots under the same fund lock as batch generation. */
    private static function assertPaymentSlotAvailable(RoscaFund $fund, RoscaFundMember $member, array $data, ?RoscaFundPayment $existing = null): void
    {
        $order = max(1, (int) ($data['installment_order'] ?? $existing?->installment_order ?? 1));
        $orderChanged = ! $existing || (int) $existing->installment_order !== $order;

        if ($orderChanged) {
            $duplicateOrder = RoscaFundPayment::query()
                ->where('rosca_fund_id', $member->rosca_fund_id)
                ->where('rosca_fund_member_id', $member->id)
                ->where('installment_order', $order)
                ->when($existing, fn ($query) => $query->where('id', '!=', $existing->id))
                ->lockForUpdate()
                ->first(['id', 'period_month']);

            if ($duplicateOrder) {
                throw ValidationException::withMessages([
                    'installment_order' => __('funds.rosca_fund_payments.validation.installment_order_duplicate', [
                        'order' => $order,
                        'month' => $duplicateOrder->period_month?->format('Y-m') ?? '—',
                    ]),
                ]);
            }
        }

        $date = $data['period_month'] ?? $existing?->period_month;
        $normalizedMonth = RoscaPaymentBatchService::normalizePeriodMonth($date);
        if ($normalizedMonth === null) {
            throw ValidationException::withMessages([
                'period_month' => __('funds.rosca_fund_payments.validation.period_month_invalid'),
            ]);
        }

        $dateChanged = ! $existing || $existing->period_month?->toDateString() !== $normalizedMonth['target_date'];
        if ($dateChanged && $fund->start_date && $normalizedMonth['target_date'] < $fund->start_date->toDateString()) {
            throw ValidationException::withMessages([
                'period_month' => __('funds.rosca_fund_payments.validation.period_before_fund_start', [
                    'start' => $fund->start_date->toDateString(),
                ]),
            ]);
        }

        $hasSameMonth = RoscaFundPayment::query()
            ->where('rosca_fund_id', $member->rosca_fund_id)
            ->where('rosca_fund_member_id', $member->id)
            ->whereBetween('period_month', [$normalizedMonth['month_start'], $normalizedMonth['month_end']])
            ->when($existing, fn ($query) => $query->where('id', '!=', $existing->id))
            ->lockForUpdate()
            ->exists();

        if ($hasSameMonth) {
            throw ValidationException::withMessages([
                'period_month' => __('funds.rosca_fund_payments.validation.installment_already_exists'),
            ]);
        }
    }

    /** Preserve individual collection dates when editing an existing voucher. */
    private static function prepareManualPaymentUpdate(RoscaFundPayment $payment, array $data, int $newPaidCents): array
    {
        $oldPaidCents = RoscaFundCalculator::toCents($payment->paid_amount);
        $oldDate = $payment->payment_date?->toDateString();
        $date = array_key_exists('payment_date', $data)
            ? (filled($data['payment_date']) ? Carbon::parse($data['payment_date'])->toDateString() : null)
            : $oldDate;
        $receipts = RoscaPaymentHistory::receipts($payment);

        if ($newPaidCents > $oldPaidCents) {
            $date ??= now()->toDateString();
            $receiver = auth()->id();
            $data['payment_date'] = $date;
            $data['received_by'] = $receiver;
            $data['metadata'] = RoscaPaymentHistory::append($payment, $newPaidCents - $oldPaidCents, $date, $receiver === null ? null : (int) $receiver);
        } elseif ($newPaidCents !== $oldPaidCents || $date !== $oldDate) {
            if (count($receipts) > 1) {
                throw ValidationException::withMessages(['paid_amount' => __('funds.rosca_fund_payments.validation.multiple_receipts_immutable')]);
            }
            $receiver = $payment->received_by === null ? null : (int) $payment->received_by;
            if ($newPaidCents > 0 && $date === null) {
                throw ValidationException::withMessages(['payment_date' => __('funds.rosca_fund_payments.validation.payment_date_required')]);
            }
            $effectiveDate = $newPaidCents > 0 ? $date : null;
            $effectiveReceiver = $newPaidCents > 0 ? $receiver : null;
            $data['payment_date'] = $effectiveDate;
            $data['received_by'] = $effectiveReceiver;
            $data['metadata'] = RoscaPaymentHistory::replaceSingle($payment, $newPaidCents, $effectiveDate, $effectiveReceiver);
        }

        return $data;
    }

    /**
     * @param  Collection<int, RoscaFundPayment>|array<int, RoscaFundPayment>  $payments
     */
    public static function deletePayments(Collection|array $payments): void
    {
        $ids = self::extractSortedIds($payments);
        if ($ids === []) {
            return;
        }

        // Resolve candidate fund IDs BEFORE opening the transaction so no plain SELECT
        // establishes a stale REPEATABLE READ snapshot prior to acquiring the fund lock.
        $fundIds = RoscaFundPayment::query()->whereIn('id', $ids)->pluck('rosca_fund_id')->unique()->sort()->values()->all();
        if ($fundIds === []) {
            return;
        }

        DB::transaction(function () use ($ids, $fundIds): void {
            RoscaFund::query()->whereIn('id', $fundIds)->orderBy('id')->lockForUpdate()->get();

            $lockedPayments = RoscaFundPayment::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($lockedPayments->isEmpty()) {
                return;
            }

            $memberIds = $lockedPayments->pluck('rosca_fund_member_id')->unique()->sort()->values()->all();
            $lockedMembers = RoscaFundMember::query()->whereIn('id', $memberIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($lockedPayments->groupBy('rosca_fund_id') as $fundId => $fundPayments) {
                $reductionCents = $fundPayments->sum(fn (RoscaFundPayment $p) => RoscaFundCalculator::toCents($p->paid_amount));
                self::assertCollectionReductionAllowed((int) $fundId, $reductionCents, forUpdate: true);
            }

            self::withInternalWrite(function () use ($lockedPayments): void {
                foreach ($lockedPayments as $payment) {
                    $payment->delete();
                }
            });

            foreach ($lockedMembers as $member) {
                self::reaggregateMemberPaid($member, forUpdate: true);
            }
        });
    }

    /**
     * @param  Collection<int, RoscaFundMember>|array<int, RoscaFundMember>  $members
     */
    public static function deleteMembers(Collection|array $members): void
    {
        $ids = self::extractSortedIds($members);
        if ($ids === []) {
            return;
        }

        // Resolve candidate fund IDs BEFORE opening the transaction so the first statement
        // inside DB::transaction() is lockForUpdate() on rosca_funds.
        $fundIds = RoscaFundMember::query()->whereIn('id', $ids)->pluck('rosca_fund_id')->unique()->sort()->values()->all();
        if ($fundIds === []) {
            return;
        }

        DB::transaction(function () use ($ids, $fundIds): void {
            $lockedFunds = RoscaFund::query()->whereIn('id', $fundIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lockedMembers = RoscaFundMember::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($lockedMembers->isEmpty()) {
                return;
            }

            $membersWithPayments = RoscaFundPayment::query()
                ->whereIn('rosca_fund_member_id', $lockedMembers->pluck('id')->all())
                ->lockForUpdate()
                ->pluck('rosca_fund_member_id')
                ->unique()
                ->all();

            foreach ($lockedMembers as $member) {
                if ($member->has_received_payout || $member->payout_amount !== null) {
                    throw ValidationException::withMessages([
                        'delete' => __('funds.rosca_fund_members.validation.cannot_delete_with_payout', ['member' => $member->full_name]),
                    ]);
                }
                if (in_array($member->id, $membersWithPayments, true)) {
                    throw ValidationException::withMessages([
                        'delete' => __('funds.rosca_fund_members.validation.cannot_delete_with_payments', ['member' => $member->full_name]),
                    ]);
                }
            }

            self::withInternalWrite(function () use ($lockedMembers): void {
                foreach ($lockedMembers as $member) {
                    $member->delete();
                }
            });

            foreach ($lockedFunds as $fund) {
                self::syncVariableFundPool($fund);
            }
        });
    }

    /**
     * @param  Collection<int, RoscaFund>|array<int, RoscaFund>  $funds
     */
    public static function deleteFunds(Collection|array $funds): void
    {
        $ids = self::extractSortedIds($funds);
        if ($ids === []) {
            return;
        }

        DB::transaction(function () use ($ids): void {
            $lockedFunds = RoscaFund::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

            foreach ($lockedFunds as $fund) {
                $hasPayments = RoscaFundPayment::query()
                    ->where(function ($q) use ($fund): void {
                        $q->where('rosca_fund_id', $fund->id)
                            ->orWhereIn('rosca_fund_member_id', function ($sub) use ($fund): void {
                                $sub->select('id')->from('rosca_fund_members')->where('rosca_fund_id', $fund->id);
                            });
                    })
                    ->lockForUpdate()
                    ->exists();
                $hasPayouts = RoscaFundMember::query()
                    ->where('rosca_fund_id', $fund->id)
                    ->where(fn ($q) => $q->where('has_received_payout', true)->orWhereNotNull('payout_amount'))
                    ->lockForUpdate()
                    ->exists();

                if ($hasPayments || $hasPayouts) {
                    throw ValidationException::withMessages([
                        'delete' => __('funds.rosca_funds.validation.cannot_delete_with_transactions', ['fund' => $fund->fund_name]),
                    ]);
                }
            }

            self::withInternalWrite(function () use ($lockedFunds): void {
                foreach ($lockedFunds as $fund) {
                    $fund->delete();
                }
            });
        });
    }

    public static function assertCollectionReductionAllowed(int $fundId, int $reductionCents, bool $forUpdate = false): void
    {
        if ($reductionCents <= 0) {
            return;
        }

        $snapshot = RoscaFundCalculator::fundSnapshot($fundId, forUpdate: $forUpdate);
        if ($snapshot['cross_fund_payment_mismatch_count'] > 0) {
            throw ValidationException::withMessages([
                'paid_amount' => __('funds.rosca_funds.validation.cross_fund_payment_mismatch', [
                    'count' => $snapshot['cross_fund_payment_mismatch_count'],
                ]),
            ]);
        }

        if ($snapshot['unsettled_legacy_payouts_count'] > 0) {
            throw ValidationException::withMessages([
                'paid_amount' => __('funds.rosca_fund_payments.validation.cannot_reduce_with_unsettled_payouts', [
                    'count' => $snapshot['unsettled_legacy_payouts_count'],
                ]),
            ]);
        }

        if (($snapshot['total_collected_cents'] - $reductionCents) < $snapshot['total_disbursed_cents']) {
            throw ValidationException::withMessages([
                'paid_amount' => __('funds.rosca_fund_payments.validation.cannot_reduce_below_disbursed', [
                    'disbursed' => number_format(RoscaFundCalculator::fromCents($snapshot['total_disbursed_cents']), 2),
                ]),
            ]);
        }
    }

    public static function reaggregateMemberPaid(RoscaFundMember $member, bool $forUpdate = false): void
    {
        $query = RoscaFundPayment::query()
            ->where('rosca_fund_member_id', $member->id)
            ->selectRaw('COALESCE(SUM(paid_amount), 0) as paid_sum');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        $totalPaidCents = RoscaFundCalculator::toCents($query->value('paid_sum') ?? 0);

        $member->paid_amount = RoscaFundCalculator::fromCents($totalPaidCents);
        RoscaFundMember::calculateMemberTotals($member);
        $member->saveQuietly();
    }

    public static function syncVariableFundPool(RoscaFund $fund): void
    {
        if ($fund->installment_type !== RoscaInstallmentType::VARIABLE) {
            return;
        }

        $monthlySumCents = RoscaFundCalculator::toCents(
            RoscaFundMember::query()
                ->where('rosca_fund_id', $fund->id)
                ->selectRaw('COALESCE(SUM(monthly_installment), 0) as monthly_sum')
                ->lockForUpdate()
                ->value('monthly_sum') ?? 0
        );

        $fund->monthly_installment = 0.00;
        $fund->total_pool_amount = RoscaFundCalculator::fromCents($monthlySumCents);
        $fund->saveQuietly();
    }

    public static function assertUniqueTurnAndPayoutMonth(
        RoscaFund|int $fund,
        ?int $turnOrder,
        mixed $payoutMonth,
        ?int $ignoreMemberId = null,
    ): void {
        $fundId = $fund instanceof RoscaFund ? (int) $fund->id : $fund;

        if ($turnOrder !== null) {
            $duplicateTurn = RoscaFundMember::query()
                ->where('rosca_fund_id', $fundId)
                ->where('turn_order', $turnOrder)
                ->when($ignoreMemberId, fn ($q) => $q->whereKeyNot($ignoreMemberId))
                ->lockForUpdate()
                ->first(['id', 'full_name']);

            if ($duplicateTurn) {
                throw ValidationException::withMessages([
                    'turn_order' => __('funds.rosca_fund_members.validation.turn_order_duplicate', [
                        'turn' => $turnOrder,
                        'member' => $duplicateTurn->full_name,
                    ]),
                ]);
            }
        }

        if (! blank($payoutMonth)) {
            $parsed = self::parseOptionalPayoutMonth($payoutMonth);
            $monthKey = $parsed->format('Y-m');

            $fundStartDate = $fund instanceof RoscaFund
                ? $fund->start_date
                : RoscaFund::query()->whereKey($fundId)->value('start_date');

            if ($fundStartDate) {
                $fundStart = Carbon::parse($fundStartDate)->startOfMonth();
                if ($monthKey < $fundStart->format('Y-m')) {
                    throw ValidationException::withMessages([
                        'payout_month' => __('funds.rosca_fund_members.validation.payout_month_before_fund_start', [
                            'start' => FundFilterOptions::formatMonthYearLabel($fundStart),
                        ]),
                    ]);
                }
            }

            $monthStart = $parsed->copy()->startOfMonth();

            $duplicateMonth = RoscaFundMember::query()
                ->where('rosca_fund_id', $fundId)
                ->where('payout_month', '>=', $monthStart->toDateString())
                ->where('payout_month', '<', $monthStart->copy()->addMonth()->toDateString())
                ->when($ignoreMemberId, fn ($q) => $q->whereKeyNot($ignoreMemberId))
                ->lockForUpdate()
                ->first(['id', 'full_name']);

            if ($duplicateMonth) {
                throw ValidationException::withMessages([
                    'payout_month' => __('funds.rosca_fund_members.validation.payout_month_duplicate', [
                        'month' => $monthKey,
                        'member' => $duplicateMonth->full_name,
                    ]),
                ]);
            }
        }
    }

    private static function parseOptionalPayoutMonth(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'payout_month' => __('funds.rosca_fund_members.validation.payout_month_invalid'),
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

    /**
     * @param  Collection<int, RoscaFundMember>  $members
     * @param  array<int, int>  $paidMap
     */
    private static function assertFixedConversionValid(Collection $members, array $paidMap, int $targetMonthlyCents): void
    {
        if ($targetMonthlyCents <= 0) {
            throw ValidationException::withMessages(['monthly_installment' => __('funds.rosca_funds.validation.fixed_installment_positive')]);
        }

        foreach ($members as $member) {
            $newTotalCents = RoscaFundCalculator::obligationCents((int) $member->installments_count, $targetMonthlyCents);
            $actualPaidCents = $paidMap[$member->id] ?? 0;

            if ($newTotalCents < $actualPaidCents) {
                throw ValidationException::withMessages([
                    'monthly_installment' => __('funds.rosca_funds.validation.member_obligation_below_paid', [
                        'member' => $member->full_name,
                        'obligation' => number_format(RoscaFundCalculator::fromCents($newTotalCents), 2),
                        'paid' => number_format(RoscaFundCalculator::fromCents($actualPaidCents), 2),
                    ]),
                ]);
            }
        }
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $members
     * @param  array<int, int>  $paidMap
     */
    private static function applyUniformInstallmentToMembers(Collection $members, array $paidMap, int $targetMonthlyCents): void
    {
        foreach ($members as $member) {
            $newTotalCents = RoscaFundCalculator::obligationCents((int) $member->installments_count, $targetMonthlyCents);
            $actualPaidCents = $paidMap[$member->id] ?? 0;

            $member->monthly_installment = RoscaFundCalculator::fromCents($targetMonthlyCents);
            $member->total_final_amount = RoscaFundCalculator::fromCents($newTotalCents);
            $member->remaining_amount = RoscaFundCalculator::fromCents(max(0, $newTotalCents - $actualPaidCents));
            $member->saveQuietly();
        }
    }

    private static function assertMemberUpdateAllowed(RoscaFundMember $member, array $data): void
    {
        if (array_key_exists('rosca_fund_id', $data) && (int) $data['rosca_fund_id'] !== (int) $member->rosca_fund_id) {
            throw ValidationException::withMessages(['rosca_fund_id' => __('funds.rosca_fund_members.validation.fund_immutable')]);
        }

        if (array_key_exists('status', $data) && $data['status'] === 'dropped' && $member->status !== 'dropped') {
            throw ValidationException::withMessages(['status' => __('funds.rosca_fund_members.validation.dropped_status_disabled')]);
        }
    }

    private static function assertObligationCoversActualPaid(
        RoscaFundMember $member,
        int $installmentsCount,
        int $monthlyCents,
        bool $isFixedFund = false,
    ): void {
        $paidStats = RoscaFundPayment::query()
            ->where('rosca_fund_member_id', $member->id)
            ->selectRaw('COALESCE(SUM(paid_amount), 0) as paid_sum')
            ->selectRaw('SUM(CASE WHEN paid_amount > 0 THEN 1 ELSE 0 END) as paid_vouchers_count')
            ->lockForUpdate()
            ->first();

        $actualPaidCents = RoscaFundCalculator::toCents($paidStats?->paid_sum ?? 0);
        $newTotalCents = RoscaFundCalculator::obligationCents($installmentsCount, $monthlyCents);

        if ($newTotalCents < $actualPaidCents) {
            $safeCount = max(1, $installmentsCount);
            $field = $isFixedFund ? 'installments_count' : 'monthly_installment';
            $key = $isFixedFund
                ? 'funds.rosca_fund_members.validation.obligation_below_paid_fixed'
                : 'funds.rosca_fund_members.validation.obligation_below_paid_variable';

            throw ValidationException::withMessages([
                $field => __($key, [
                    'member' => $member->full_name,
                    'count' => $safeCount,
                    'monthly' => number_format(RoscaFundCalculator::fromCents($monthlyCents), 2),
                    'obligation' => number_format(RoscaFundCalculator::fromCents($newTotalCents), 2),
                    'paid' => number_format(RoscaFundCalculator::fromCents($actualPaidCents), 2),
                    'difference' => number_format(RoscaFundCalculator::fromCents($actualPaidCents - $newTotalCents), 2),
                    'vouchers' => (int) ($paidStats?->paid_vouchers_count ?? 0),
                    'min_installments' => $monthlyCents > 0 ? intdiv($actualPaidCents + $monthlyCents - 1, $monthlyCents) : $safeCount,
                    'min_monthly' => number_format(RoscaFundCalculator::fromCents(intdiv($actualPaidCents + $safeCount - 1, $safeCount)), 2),
                ]),
            ]);
        }
    }

    private static function resolveAndValidatePaymentMember(array $data, ?RoscaFundPayment $existing): RoscaFundMember
    {
        $memberId = $existing ? (int) $existing->rosca_fund_member_id : (int) ($data['rosca_fund_member_id'] ?? 0);
        $member = RoscaFundMember::find($memberId);
        if (! $member) {
            throw ValidationException::withMessages(['rosca_fund_member_id' => __('funds.rosca_fund_payments.validation.member_required')]);
        }

        if ($existing) {
            $fundChanged = array_key_exists('rosca_fund_id', $data) && (int) $data['rosca_fund_id'] !== (int) $existing->rosca_fund_id;
            $memberChanged = array_key_exists('rosca_fund_member_id', $data) && (int) $data['rosca_fund_member_id'] !== (int) $existing->rosca_fund_member_id;
            if ($fundChanged || $memberChanged) {
                throw ValidationException::withMessages(['rosca_fund_member_id' => __('funds.rosca_fund_payments.validation.fund_and_member_immutable')]);
            }
        } elseif (! empty($data['rosca_fund_id']) && (int) $data['rosca_fund_id'] !== (int) $member->rosca_fund_id) {
            throw ValidationException::withMessages(['rosca_fund_member_id' => __('funds.rosca_fund_payments.validation.member_fund_mismatch')]);
        }

        return $member;
    }

    /**
     * @param  Collection<int, mixed>|array<int, mixed>  $records
     * @return array<int, int>
     */
    private static function extractSortedIds(Collection|array $records): array
    {
        $collection = $records instanceof Collection ? $records : collect($records);

        return $collection->pluck('id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    /**
     * @internal Bridge for sibling ROSCA domain services sharing the internal-write guard.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function runInternalWrite(callable $callback): mixed
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['class'] ?? null;
        if (! in_array($caller, [RoscaPaymentBatchService::class, RoscaDeletionService::class], true)
            || DB::transactionLevel() === 0) {
            throw new \LogicException('ROSCA internal writes require an authorized ROSCA service and an active transaction.');
        }

        return self::withInternalWrite($callback);
    }

    /**
     * @internal Shared structured audit log helper for sibling ROSCA domain services.
     */
    public static function appendAuditLog(mixed $existingMetadata, array $entry): array
    {
        return self::appendAuditEntry($existingMetadata, $entry);
    }

    private static function appendAuditEntry(mixed $existingMetadata, array $entry): array
    {
        $meta = is_array($existingMetadata) ? $existingMetadata : [];
        $log = is_array($meta['audit_log'] ?? null) ? $meta['audit_log'] : [];
        $log[] = $entry;
        $meta['audit_log'] = $log;

        return $meta;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private static function withInternalWrite(callable $callback): mixed
    {
        $previous = self::$internalWrite;
        self::$internalWrite = true;

        try {
            return $callback();
        } finally {
            self::$internalWrite = $previous;
        }
    }
}
