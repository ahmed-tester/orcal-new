<?php

namespace App\Filament\Resources\LoanFundLoanPayments\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\LoanFundLoanPayments\LoanFundLoanPaymentResource;
use App\Filament\Traits\HasFilterBarState;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Panel\FilterBarService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListLoanFundLoanPayments extends ListRecords
{
    use HasFilterBarState;

    protected static string $resource = LoanFundLoanPaymentResource::class;

    public mixed $loanFundId = null;

    public mixed $memberId = null;

    public mixed $loanId = null;

    public ?string $closureStatus = null;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::loanFunds('loan_payments'),
            CreateAction::make(),
        ];
    }

    protected function filterBarExtraProperties(): array
    {
        return ['loanFundId', 'memberId', 'loanId', 'closureStatus'];
    }

    public function filterBarSchema(): array
    {
        return [
            'show_dates' => true,
            'selects' => [
                ['model' => 'loanFundId', 'label' => __('funds.loan_fund_loans.fields.fund'), 'options' => FundFilterOptions::loanFunds()],
                ['model' => 'memberId', 'label' => __('funds.loan_fund_loan_payments.fields.member'), 'options' => FundFilterOptions::loanFundMembers($this->loanFundId)],
                ['model' => 'loanId', 'label' => __('funds.loan_fund_loan_payments.fields.loan'), 'options' => FundFilterOptions::loanFundLoans($this->loanFundId, $this->memberId)],
                ['model' => 'closureStatus', 'label' => __('funds.filters.closure_status'), 'options' => FundFilterOptions::closureStatuses(), 'multiple' => false, 'searchable' => false],
            ],
        ];
    }

    protected function getTableQuery(): Builder
    {
        return FilterBarService::applyFilters(
            parent::getTableQuery()->with('loan:id,loan_fund_id'),
            $this->filterBarState(),
            [
                'date_column' => 'installment_date',
                'search_columns' => ['voucher_number', 'loan.loan_number', 'member.full_name'],
                'where_in' => [
                    'loan.loan_fund_id' => $this->loanFundId,
                    'loan_fund_member_id' => $this->memberId,
                    'loan_fund_loan_id' => $this->loanId,
                ],
                'extra' => [
                    fn (Builder $query) => FundFilterOptions::applyClosureFilter($query, $this->closureStatus),
                ],
            ]);
    }
}
