<?php

namespace App\Filament\Resources\LoanFundMemberPayments\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\LoanFundMemberPayments\LoanFundMemberPaymentResource;
use App\Filament\Traits\HasFilterBarState;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Panel\FilterBarService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListLoanFundMemberPayments extends ListRecords
{
    use HasFilterBarState;

    protected static string $resource = LoanFundMemberPaymentResource::class;

    public mixed $loanFundId = null;

    public mixed $memberId = null;

    public mixed $paymentStatus = null;

    public mixed $paymentMethod = null;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::loanFunds('member_payments'),
            CreateAction::make(),
        ];
    }

    protected function filterBarExtraProperties(): array
    {
        return ['loanFundId', 'memberId', 'paymentStatus', 'paymentMethod'];
    }

    public function filterBarSchema(): array
    {
        return [
            'show_dates' => true,
            'selects' => [
                ['model' => 'loanFundId', 'label' => __('funds.loan_fund_member_payments.fields.fund'), 'options' => FundFilterOptions::loanFunds()],
                ['model' => 'memberId', 'label' => __('funds.loan_fund_member_payments.fields.member'), 'options' => FundFilterOptions::loanFundMembers($this->loanFundId)],
                ['model' => 'paymentStatus', 'label' => __('funds.loan_fund_member_payments.fields.payment_status'), 'options' => FundFilterOptions::paymentStatuses()],
                ['model' => 'paymentMethod', 'label' => __('funds.loan_fund_member_payments.fields.payment_method'), 'options' => FundFilterOptions::paymentMethods()],
            ],
        ];
    }

    protected function getTableQuery(): Builder
    {
        return FilterBarService::applyFilters(parent::getTableQuery(), $this->filterBarState(), [
            'date_column' => 'payment_date',
            'search_columns' => ['voucher_number', 'member.full_name', 'loanFund.fund_name'],
            'where_in' => [
                'loan_fund_id' => $this->loanFundId,
                'loan_fund_member_id' => $this->memberId,
                'payment_status' => $this->paymentStatus,
                'payment_method' => $this->paymentMethod,
            ],
        ]);
    }
}
