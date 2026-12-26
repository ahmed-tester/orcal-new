<?php

namespace App\Filament\Resources\LoanFunds\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\LoanFunds\LoanFundResource;
use App\Filament\Traits\HasFilterBarState;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Panel\FilterBarService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListLoanFunds extends ListRecords
{
    use HasFilterBarState;

    protected static string $resource = LoanFundResource::class;

    public mixed $fundId = null;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::loanFunds('funds'),
            CreateAction::make(),
        ];
    }

    protected function filterBarExtraProperties(): array
    {
        return ['fundId'];
    }

    public function filterBarSchema(): array
    {
        return [
            'selects' => [
                ['model' => 'fundId', 'label' => __('funds.loan_funds.fields.fund_name'), 'options' => FundFilterOptions::loanFunds()],
                ['model' => 'status', 'label' => __('funds.loan_funds.fields.status'), 'options' => FundFilterOptions::loanFundStatuses()],
            ],
        ];
    }

    protected function getTableQuery(): Builder
    {
        return FilterBarService::applyFilters(parent::getTableQuery(), $this->filterBarState(), [
            'status' => true,
            'search_columns' => ['fund_number', 'fund_name', 'trustee_name'],
            'where_in' => [
                'id' => $this->fundId,
            ],
        ]);
    }
}
