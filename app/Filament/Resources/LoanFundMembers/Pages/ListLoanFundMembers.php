<?php

namespace App\Filament\Resources\LoanFundMembers\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\LoanFundMembers\LoanFundMemberResource;
use App\Filament\Traits\HasFilterBarState;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Panel\FilterBarService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListLoanFundMembers extends ListRecords
{
    use HasFilterBarState;

    protected static string $resource = LoanFundMemberResource::class;

    public mixed $loanFundId = null;

    public mixed $memberId = null;

    public mixed $paymentStatus = null;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::loanFunds('members'),
            CreateAction::make(),
        ];
    }

    protected function filterBarExtraProperties(): array
    {
        return ['loanFundId', 'memberId', 'paymentStatus'];
    }

    public function filterBarSchema(): array
    {
        return [
            'selects' => [
                ['model' => 'loanFundId', 'label' => __('funds.loan_fund_members.fields.fund'), 'options' => FundFilterOptions::loanFunds()],
                ['model' => 'memberId', 'label' => __('funds.loan_fund_members.fields.full_name'), 'options' => FundFilterOptions::loanFundMembers($this->loanFundId)],
                ['model' => 'paymentStatus', 'label' => __('funds.loan_fund_members.fields.payment_status'), 'options' => FundFilterOptions::paymentStatuses()],
            ],
        ];
    }

    protected function getTableQuery(): Builder
    {
        return FilterBarService::applyFilters(parent::getTableQuery(), $this->filterBarState(), [
            'search_columns' => ['full_name', 'national_id', 'phone', 'loanFund.fund_name'],
            'where_in' => [
                'id' => $this->memberId,
                'loan_fund_id' => $this->loanFundId,
                'payment_status' => $this->paymentStatus,
            ],
        ]);
    }
}
