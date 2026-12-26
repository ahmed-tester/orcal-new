<?php

namespace App\Filament\Resources\RoscaFundMembers\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\RoscaFundMembers\RoscaFundMemberResource;
use App\Filament\Traits\HasFilterBarState;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Panel\FilterBarService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListRoscaFundMembers extends ListRecords
{
    use HasFilterBarState;

    protected static string $resource = RoscaFundMemberResource::class;

    public mixed $roscaFundId = null;

    public mixed $memberId = null;

    public ?string $payoutStatus = null;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::roscaFunds('members'),
            CreateAction::make(),
        ];
    }

    protected function filterBarExtraProperties(): array
    {
        return ['roscaFundId', 'memberId', 'payoutStatus'];
    }

    public function filterBarSchema(): array
    {
        return [
            'selects' => [
                ['model' => 'roscaFundId', 'label' => __('funds.rosca_fund_members.fields.fund'), 'options' => FundFilterOptions::roscaFunds()],
                ['model' => 'memberId', 'label' => __('funds.rosca_fund_members.fields.full_name'), 'options' => FundFilterOptions::roscaFundMembers($this->roscaFundId)],
                ['model' => 'status', 'label' => __('funds.rosca_fund_members.fields.status'), 'options' => FundFilterOptions::roscaMemberStatuses()],
                ['model' => 'payoutStatus', 'label' => __('funds.filters.payout_status'), 'options' => FundFilterOptions::payoutStatuses(), 'multiple' => false, 'searchable' => false],
            ],
        ];
    }

    protected function getTableQuery(): Builder
    {
        return FilterBarService::applyFilters(parent::getTableQuery(), $this->filterBarState(), [
            'status' => true,
            'search_columns' => ['full_name', 'national_id', 'phone', 'roscaFund.fund_name'],
            'where_in' => [
                'id' => $this->memberId,
                'rosca_fund_id' => $this->roscaFundId,
            ],
            'extra' => [
                fn (Builder $query) => FundFilterOptions::applyPayoutFilter($query, $this->payoutStatus),
            ],
        ]);
    }
}
