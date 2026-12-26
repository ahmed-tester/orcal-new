<?php

namespace App\Filament\Resources\LoanFundLoans\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\LoanFundLoans\LoanFundLoanResource;
use App\Filament\Traits\HasFilterBarState;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Panel\FilterBarService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListLoanFundLoans extends ListRecords
{
    use HasFilterBarState;

    protected static string $resource = LoanFundLoanResource::class;

    public mixed $loanFundId = null;

    public mixed $memberId = null;

    public ?string $closureStatus = null;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::loanFunds('loans'),
            CreateAction::make(),
        ];
    }

    protected function filterBarExtraProperties(): array
    {
        return ['loanFundId', 'memberId', 'closureStatus'];
    }

    public function filterBarSchema(): array
    {
        return [
            'selects' => [
                ['model' => 'loanFundId', 'label' => __('funds.loan_fund_loans.fields.fund'), 'options' => FundFilterOptions::loanFunds()],
                ['model' => 'memberId', 'label' => __('funds.loan_fund_loans.fields.member'), 'options' => FundFilterOptions::loanFundMembers($this->loanFundId)],
                ['model' => 'status', 'label' => __('funds.loan_fund_loans.fields.status'), 'options' => FundFilterOptions::loanStatuses()],
                ['model' => 'closureStatus', 'label' => __('funds.filters.closure_status'), 'options' => FundFilterOptions::closureStatuses(), 'multiple' => false, 'searchable' => false],
            ],
        ];
    }

    protected function getTableQuery(): Builder
    {
        return FilterBarService::applyFilters(parent::getTableQuery(), $this->filterBarState(), [
            'status' => true,
            'search_columns' => ['loan_number', 'member.full_name', 'loanFund.fund_name'],
            'where_in' => [
                'loan_fund_id' => $this->loanFundId,
                'loan_fund_member_id' => $this->memberId,
            ],
            'extra' => [
                fn (Builder $query) => FundFilterOptions::applyClosureFilter($query, $this->closureStatus),
            ],
        ]);
    }
}
