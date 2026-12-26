<?php

namespace App\Services\Financial\Funds;

use App\Models\LoanFundLoan;
use App\Models\LoanFundMember;
use Carbon\Carbon;

/**
 * Dedicated FIFO installment schedule & overdue calculator for Salifni (LoanFund).
 * Uses integer halalas/cents to prevent floating-point drift and guarantees
 * last-installment rounding absorption.
 */
class LoanFundInstallmentScheduleService
{
    /**
     * Allocate collected subscription amount across logical monthly installments (FIFO).
     *
     * @return array{
     *     fully_paid_count: int,
     *     partial_count: int,
     *     remaining_count: int,
     *     overdue_count: int,
     *     overdue_cents: int,
     *     overdue_items: array<int, array<string, mixed>>
     * }
     */
    public static function allocateSubscriptionSchedule(
        LoanFundMember $member,
        string $fundNumber,
        int $collectedCents,
        Carbon $referenceDate,
        int $overdueRowLimit = PHP_INT_MAX,
    ): array {
        $count = max(1, (int) $member->installments_count);
        $monthlyCents = self::toCents($member->monthly_installment);
        $totalCents = self::toCents($member->total_annual_amount);
        if ($totalCents <= 0 && $monthlyCents > 0) {
            $totalCents = $monthlyCents * $count;
        }

        $startDate = $member->joined_date ? Carbon::parse($member->joined_date)->startOfDay() : null;
        $remainingPool = max(0, $collectedCents);
        $allocatedTotal = 0;

        $fullyPaidCount = 0;
        $partialCount = 0;
        $unpaidCount = 0;
        $overdueCount = 0;
        $overdueCents = 0;
        $overdueItems = [];

        for ($i = 1; $i <= $count; $i++) {
            $dueCents = ($i === $count)
                ? max(0, $totalCents - $allocatedTotal)
                : $monthlyCents;
            $allocatedTotal += $dueCents;

            if ($dueCents <= 0) {
                continue;
            }

            $paidForThis = min($remainingPool, $dueCents);
            $remainingPool -= $paidForThis;

            if ($paidForThis >= $dueCents) {
                $fullyPaidCount++;
            } elseif ($paidForThis > 0) {
                $partialCount++;
            } else {
                $unpaidCount++;
            }

            if ($startDate) {
                $dueDate = $startDate->copy()->addMonthsNoOverflow($i - 1);
                if ($dueDate->lte($referenceDate) && $paidForThis < $dueCents) {
                    $shortfall = $dueCents - $paidForThis;
                    $overdueCount++;
                    $overdueCents += $shortfall;
                    if (count($overdueItems) >= $overdueRowLimit) {
                        continue;
                    }
                    $overdueItems[] = [
                        'sort_key' => 'sub-'.$member->id.'-'.$i,
                        'member_id' => $member->id,
                        'member_name' => (string) $member->full_name,
                        'obligation_type' => 'subscription',
                        'obligation_type_label' => __('funds.loan_statement.obligation_types.subscription'),
                        'reference' => $fundNumber,
                        'installment_order' => $i,
                        'due_date' => $dueDate->toDateString(),
                        'due_amount' => self::fromCents($dueCents),
                        'allocated_paid' => self::fromCents($paidForThis),
                        'overdue_balance' => self::fromCents($shortfall),
                    ];
                }
            }
        }

        return [
            'fully_paid_count' => $fullyPaidCount,
            'partial_count' => $partialCount,
            'remaining_count' => $unpaidCount + $partialCount,
            'overdue_count' => $overdueCount,
            'overdue_cents' => $overdueCents,
            'overdue_items' => $overdueItems,
        ];
    }

    /**
     * Allocate collected loan repayments across logical monthly loan installments (FIFO).
     * Ensures last installment absorbs rounding differences so sum(installments) === loan_amount.
     *
     * @return array{
     *     fully_paid_count: int,
     *     partial_count: int,
     *     remaining_count: int,
     *     overdue_count: int,
     *     overdue_cents: int,
     *     overdue_items: array<int, array<string, mixed>>
     * }
     */
    public static function allocateLoanSchedule(
        LoanFundLoan $loan,
        LoanFundMember $member,
        int $collectedCents,
        Carbon $referenceDate,
        int $overdueRowLimit = PHP_INT_MAX,
    ): array {
        $count = max(1, (int) $loan->installments_count);
        $loanAmountCents = self::toCents($loan->loan_amount);
        $monthlyCents = (int) round($loanAmountCents / $count);
        $startDate = $loan->start_due_date
            ? Carbon::parse($loan->start_due_date)->startOfDay()
            : ($loan->loan_date ? Carbon::parse($loan->loan_date)->addMonthNoOverflow()->startOfDay() : null);

        $remainingPool = max(0, $collectedCents);
        $scheduledTotal = 0;

        $fullyPaidCount = 0;
        $partialCount = 0;
        $unpaidCount = 0;
        $overdueCount = 0;
        $overdueCents = 0;
        $overdueItems = [];

        for ($i = 1; $i <= $count; $i++) {
            $dueCents = ($i === $count)
                ? max(0, $loanAmountCents - $scheduledTotal)
                : $monthlyCents;
            $scheduledTotal += $dueCents;

            if ($dueCents <= 0) {
                continue;
            }

            $paidForThis = min($remainingPool, $dueCents);
            $remainingPool -= $paidForThis;

            if ($paidForThis >= $dueCents) {
                $fullyPaidCount++;
            } elseif ($paidForThis > 0) {
                $partialCount++;
            } else {
                $unpaidCount++;
            }

            // Do not hide unpaid installments due on or before closure_date; only skip installments strictly after a recorded closure_date
            $closedBeforeDue = $loan->is_closed
                && $loan->closure_date
                && $startDate
                && $loan->closure_date->lt($startDate->copy()->addMonthsNoOverflow($i - 1));

            if ($startDate && ! $closedBeforeDue) {
                $dueDate = $startDate->copy()->addMonthsNoOverflow($i - 1);
                if ($dueDate->lte($referenceDate) && $paidForThis < $dueCents) {
                    $shortfall = $dueCents - $paidForThis;
                    $overdueCount++;
                    $overdueCents += $shortfall;
                    if (count($overdueItems) >= $overdueRowLimit) {
                        continue;
                    }
                    $overdueItems[] = [
                        'sort_key' => 'loan-'.$loan->id.'-'.$i,
                        'member_id' => $member->id,
                        'member_name' => (string) $member->full_name,
                        'obligation_type' => 'loan',
                        'obligation_type_label' => __('funds.loan_statement.obligation_types.loan'),
                        'reference' => (string) ($loan->loan_number ?? '#'.$loan->id),
                        'installment_order' => $i,
                        'due_date' => $dueDate->toDateString(),
                        'due_amount' => self::fromCents($dueCents),
                        'allocated_paid' => self::fromCents($paidForThis),
                        'overdue_balance' => self::fromCents($shortfall),
                    ];
                }
            }
        }

        return [
            'fully_paid_count' => $fullyPaidCount,
            'partial_count' => $partialCount,
            'remaining_count' => $unpaidCount + $partialCount,
            'overdue_count' => $overdueCount,
            'overdue_cents' => $overdueCents,
            'overdue_items' => $overdueItems,
        ];
    }

    public static function toCents(mixed $amount): int
    {
        return (int) round(((float) ($amount ?? 0)) * 100);
    }

    public static function fromCents(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
