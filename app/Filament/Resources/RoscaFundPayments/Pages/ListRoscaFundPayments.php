<?php

namespace App\Filament\Resources\RoscaFundPayments\Pages;

use App\Filament\Components\RoscaDeletionActions;
use App\Filament\Components\RoscaPaymentActions;
use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\RoscaFundPayments\RoscaFundPaymentResource;
use App\Filament\Traits\HasFilterBarState;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Panel\FilterBarService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListRoscaFundPayments extends ListRecords
{
    use HasFilterBarState;

    protected static string $resource = RoscaFundPaymentResource::class;

    public mixed $roscaFundId = null;

    public mixed $memberId = null;

    public mixed $paymentStatus = null;

    public ?string $closureStatus = null;

    public ?string $periodMonth = null;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::roscaFunds('payments'),
            RoscaPaymentActions::generateForFundAction(
                resolveSelectedFundIds: fn (): array => FilterBarService::values($this->roscaFundId),
                afterGenerated: fn () => $this->resetTable(),
            ),
            RoscaDeletionActions::clearFundPaymentsFromListAction(
                resolveSelectedFundIds: fn (): array => FilterBarService::values($this->roscaFundId),
                afterDeleted: fn () => $this->resetTable(),
            ),
            CreateAction::make(),
        ];
    }

    protected function filterBarExtraProperties(): array
    {
        return ['roscaFundId', 'memberId', 'paymentStatus', 'closureStatus', 'periodMonth'];
    }

    public function updatedRoscaFundId(): void
    {
        $this->memberId = is_array($this->memberId) ? [] : null;
        $this->periodMonth = FundFilterOptions::resolveSelectedRoscaMonth(
            $this->periodMonth,
            $this->roscaFundId,
            FundFilterOptions::ROSCA_MONTH_CONTEXT_PAYMENTS,
        );
    }

    public function updatedPeriodMonth(): void
    {
        $this->periodMonth = FundFilterOptions::resolveSelectedRoscaMonth(
            $this->periodMonth,
            $this->roscaFundId,
            FundFilterOptions::ROSCA_MONTH_CONTEXT_PAYMENTS,
        );
    }

    public function filterBarSchema(): array
    {
        return [
            'selects' => [
                ['model' => 'roscaFundId', 'label' => __('funds.rosca_fund_payments.fields.fund'), 'options' => FundFilterOptions::roscaFunds()],
                [
                    'model' => 'periodMonth',
                    'label' => __('funds.rosca_fund_payments.fields.period_month'),
                    'options' => FundFilterOptions::roscaMonths($this->roscaFundId, FundFilterOptions::ROSCA_MONTH_CONTEXT_PAYMENTS),
                    'multiple' => false,
                    'searchable' => true,
                ],
                ['model' => 'memberId', 'label' => __('funds.rosca_fund_payments.fields.member'), 'options' => FundFilterOptions::roscaFundMembers($this->roscaFundId)],
                ['model' => 'paymentStatus', 'label' => __('funds.rosca_fund_payments.fields.payment_status'), 'options' => FundFilterOptions::paymentStatuses()],
                ['model' => 'closureStatus', 'label' => __('funds.filters.closure_status'), 'options' => FundFilterOptions::closureStatuses(), 'multiple' => false, 'searchable' => false],
            ],
        ];
    }

    protected function getTableQuery(): Builder
    {
        return FilterBarService::applyFilters(parent::getTableQuery(), $this->filterBarState(), [
            'search_columns' => ['member.full_name', 'roscaFund.fund_name'],
            'where_in' => [
                'rosca_fund_id' => $this->roscaFundId,
                'rosca_fund_member_id' => $this->memberId,
                'payment_status' => $this->paymentStatus,
            ],
            'extra' => [
                fn (Builder $query) => FundFilterOptions::applyMonthFilter($query, $this->periodMonth, 'period_month'),
                fn (Builder $query) => FundFilterOptions::applyClosureFilter($query, $this->closureStatus, 'is_bond_closed'),
            ],
        ]);
    }
}
