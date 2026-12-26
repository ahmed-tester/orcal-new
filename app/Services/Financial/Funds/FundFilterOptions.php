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
use App\Services\Panel\FilterBarService;
use Illuminate\Database\Eloquent\Builder;

class FundFilterOptions
{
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
}
