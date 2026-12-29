<?php

namespace App\Filament\Resources\RoscaFunds\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\RoscaFunds\RoscaFundResource;
use App\Filament\Traits\HasFilterBarState;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Panel\FilterBarService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListRoscaFunds extends ListRecords
{
    use HasFilterBarState;

    protected static string $resource = RoscaFundResource::class;

    public mixed $roscaFundId = null;

    public mixed $allocationMethod = null;

    public ?string $periodMonth = null;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::roscaFunds('funds'),
            CreateAction::make(),
        ];
    }

    protected function filterBarExtraProperties(): array
    {
        return ['roscaFundId', 'allocationMethod', 'periodMonth'];
    }

    public function updatedRoscaFundId(): void
    {
        $this->periodMonth = FundFilterOptions::resolveSelectedRoscaMonth(
            $this->periodMonth,
            $this->roscaFundId,
            FundFilterOptions::ROSCA_MONTH_CONTEXT_FUNDS,
        );
    }

    public function updatedPeriodMonth(): void
    {
        $this->periodMonth = FundFilterOptions::resolveSelectedRoscaMonth(
            $this->periodMonth,
            $this->roscaFundId,
            FundFilterOptions::ROSCA_MONTH_CONTEXT_FUNDS,
        );
    }

    public function filterBarSchema(): array
    {
        return [
            'selects' => [
                [
                    'model' => 'periodMonth',
                    'label' => __('funds.filters.start_month'),
                    'options' => FundFilterOptions::roscaMonths($this->roscaFundId, FundFilterOptions::ROSCA_MONTH_CONTEXT_FUNDS),
                    'multiple' => false,
                    'searchable' => true,
                ],
                ['model' => 'roscaFundId', 'label' => __('funds.rosca_funds.fields.fund_name'), 'options' => FundFilterOptions::roscaFunds()],
                ['model' => 'status', 'label' => __('funds.rosca_funds.fields.status'), 'options' => FundFilterOptions::roscaFundStatuses()],
                ['model' => 'allocationMethod', 'label' => __('funds.rosca_funds.fields.allocation_method'), 'options' => FundFilterOptions::roscaAllocationMethods()],
            ],
        ];
    }

    protected function getTableQuery(): Builder
    {
        return FilterBarService::applyFilters(parent::getTableQuery(), $this->filterBarState(), [
            'status' => true,
            'search_columns' => ['fund_number', 'fund_name', 'manager_name'],
            'where_in' => [
                'id' => $this->roscaFundId,
                'allocation_method' => $this->allocationMethod,
            ],
            'extra' => [
                fn (Builder $query) => FundFilterOptions::applyMonthFilter($query, $this->periodMonth, 'start_date'),
            ],
        ]);
    }
}
