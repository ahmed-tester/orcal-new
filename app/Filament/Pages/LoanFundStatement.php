<?php

namespace App\Filament\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Models\LoanFund;
use App\Services\Financial\Funds\LoanFundStatementService;
use App\Services\Panel\SectionNavigationService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Livewire\Attributes\Session;

class LoanFundStatement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?int $navigationSort = 7;

    protected string $view = 'filament.pages.loan-fund-statement';

    public static function shouldRegisterNavigation(): bool
    {
        return SectionNavigationService::shouldRegisterLoanFundSubResource(static::class);
    }

    public static function canAccess(): bool
    {
        return LoanFundStatementService::canAccessStatement(auth()->user());
    }

    // ─── Filter State ─────────────────────────────────────────────────────
    public ?int $fund_id = null;

    public ?int $member_id = null;

    public ?string $date_from = null;

    public ?string $date_to = null;

    public string $filter_type = 'all';

    public ?string $payment_status = null;

    public ?string $loan_status = null;

    public ?string $closure_status = null;

    #[Session]
    public string $preset = 'all';

    /** @var array<int, string> */
    #[Session]
    public array $summary_cards = [];

    /** @var array<int, string> */
    #[Session]
    public array $members_columns = [];

    /** @var array<int, string> */
    #[Session]
    public array $subscriptions_columns = [];

    /** @var array<int, string> */
    #[Session]
    public array $loans_columns = [];

    /** @var array<int, string> */
    #[Session]
    public array $loan_payments_columns = [];

    /** @var array<int, string> */
    #[Session]
    public array $overdue_columns = [];

    public ?string $membersSort = 'member_name:asc';

    public ?string $subscriptionsSort = 'payment_date:desc';

    public ?string $loansSort = 'loan_date:desc';

    public ?string $loanPaymentsSort = 'installment_date:desc';

    public ?string $overdueSort = 'due_date:asc';

    public int $perPage = 25;

    public int $membersPage = 1;

    public int $subscriptionsPage = 1;

    public int $loansPage = 1;

    public int $loanPaymentsPage = 1;

    public int $overduePage = 1;

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->preset === 'all' && $this->summary_cards === []) {
            $this->applyPreset('all');
        } elseif ($this->preset === 'all' && $this->hasLegacyDefaultCards()) {
            $this->summary_cards = LoanFundStatementService::defaultSummaryCards();
        }

        $requestedFund = request()->query('fund_id');
        if (is_numeric($requestedFund) && LoanFund::whereKey((int) $requestedFund)->exists()) {
            $this->fund_id = (int) $requestedFund;
        } else {
            $this->fund_id = LoanFund::query()->orderBy('id')->value('id');
        }

        $requestedMember = request()->query('member_id');
        if ($this->fund_id && is_numeric($requestedMember)) {
            $member = LoanFundStatementService::resolveMemberForFund($this->fund_id, (int) $requestedMember);
            $this->member_id = $member?->id;
        }
    }

    public function updatedFundId(): void
    {
        $this->member_id = null;
        $this->resetPages();
    }

    public function updatedMemberId(): void
    {
        if ($this->fund_id && $this->member_id) {
            $member = LoanFundStatementService::resolveMemberForFund($this->fund_id, $this->member_id);
            $this->member_id = $member?->id;
        }
        $this->resetPages();
    }

    public function updatedDateFrom(): void
    {
        $this->resetPages();
    }

    public function updatedDateTo(): void
    {
        $this->resetPages();
    }

    public function updatedFilterType(): void
    {
        $this->resetPages();
    }

    public function updatedPaymentStatus(): void
    {
        $this->resetPages();
    }

    public function updatedLoanStatus(): void
    {
        $this->resetPages();
    }

    public function updatedClosureStatus(): void
    {
        $this->resetPages();
    }

    public function updatedSummaryCards(): void
    {
        $this->preset = 'custom';
    }

    private function hasLegacyDefaultCards(): bool
    {
        $allCards = array_keys(LoanFundStatementService::summaryCards());
        $beforeInstallmentCounts = array_values(array_diff($allCards, [
            'cumulative_sub_paid_installments',
            'cumulative_loan_paid_installments',
        ]));

        return $this->summary_cards === $allCards || $this->summary_cards === $beforeInstallmentCounts;
    }

    public function applyPreset(string $presetKey): void
    {
        $presets = LoanFundStatementService::presets();
        if (! isset($presets[$presetKey])) {
            return;
        }

        $p = $presets[$presetKey];
        $this->preset = $presetKey;
        $this->filter_type = $p['filter_type'];
        $this->summary_cards = $p['cards'];
        $this->members_columns = $p['members'];
        $this->subscriptions_columns = $p['subscriptions'];
        $this->loans_columns = $p['loans'];
        $this->loan_payments_columns = $p['loan_payments'];
        $this->overdue_columns = $p['overdue'];
        $this->resetPages();
    }

    public function resetFilters(): void
    {
        $this->member_id = null;
        $this->date_from = null;
        $this->date_to = null;
        $this->filter_type = 'all';
        $this->payment_status = null;
        $this->loan_status = null;
        $this->closure_status = null;
        $this->resetPages();
    }

    public function selectAllGroup(string $group): void
    {
        $this->preset = 'custom';
        match ($group) {
            'cards' => $this->summary_cards = array_keys(LoanFundStatementService::summaryCards()),
            'members' => $this->members_columns = array_keys(LoanFundStatementService::membersColumns()),
            'subscriptions' => $this->subscriptions_columns = array_keys(LoanFundStatementService::subscriptionsColumns()),
            'loans' => $this->loans_columns = array_keys(LoanFundStatementService::loansColumns()),
            'loan_payments' => $this->loan_payments_columns = array_keys(LoanFundStatementService::loanPaymentsColumns()),
            'overdue' => $this->overdue_columns = array_keys(LoanFundStatementService::overdueColumns()),
            default => null,
        };
    }

    public function clearGroup(string $group): void
    {
        $this->preset = 'custom';
        match ($group) {
            'cards' => $this->summary_cards = [],
            'members' => $this->members_columns = [],
            'subscriptions' => $this->subscriptions_columns = [],
            'loans' => $this->loans_columns = [],
            'loan_payments' => $this->loan_payments_columns = [],
            'overdue' => $this->overdue_columns = [],
            default => null,
        };
    }

    public function sortTable(string $table, string $column): void
    {
        $propMap = [
            'members' => ['membersSort', $this->members_columns],
            'subscriptions' => ['subscriptionsSort', $this->subscriptions_columns],
            'loans' => ['loansSort', $this->loans_columns],
            'loan_payments' => ['loanPaymentsSort', $this->loan_payments_columns],
            'overdue' => ['overdueSort', $this->overdue_columns],
        ];

        if (! isset($propMap[$table])) {
            return;
        }

        [$prop, $visible] = $propMap[$table];
        $next = match ($this->{$prop}) {
            $column.':asc' => $column.':desc',
            $column.':desc' => null,
            default => $column.':asc',
        };

        $this->{$prop} = LoanFundStatementService::resolveSort($table, $next, $visible);
    }

    public function getFundOptionsProperty(): array
    {
        return LoanFundStatementService::fundOptions();
    }

    public function getMemberOptionsProperty(): array
    {
        return $this->fund_id ? LoanFundStatementService::memberOptions($this->fund_id) : [];
    }

    public function getStatementDataProperty(): ?array
    {
        if (! static::canAccess() || ! $this->fund_id) {
            return null;
        }

        $fund = LoanFund::find($this->fund_id);
        if (! $fund) {
            return null;
        }

        return LoanFundStatementService::buildStatement($fund, [
            'member_id' => $this->member_id,
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'filter_type' => $this->filter_type,
            'payment_status' => $this->payment_status,
            'loan_status' => $this->loan_status,
            'closure_status' => $this->closure_status,
            'summary_cards' => $this->summary_cards,
            'sections' => [
                'members' => in_array($this->filter_type, ['all', 'members'], true) && $this->members_columns !== [],
                'subscriptions' => in_array($this->filter_type, ['all', 'subscriptions'], true) && $this->subscriptions_columns !== [],
                'loans' => in_array($this->filter_type, ['all', 'loans'], true) && $this->loans_columns !== [],
                'loan_payments' => in_array($this->filter_type, ['all', 'loan_payments'], true) && $this->loan_payments_columns !== [],
                'overdue' => in_array($this->filter_type, ['all', 'overdue'], true) && $this->overdue_columns !== [],
            ],
            'pagination' => [
                'subscriptions' => ['page' => $this->subscriptionsPage, 'per_page' => $this->perPage],
                'loans' => ['page' => $this->loansPage, 'per_page' => $this->perPage],
                'loan_payments' => ['page' => $this->loanPaymentsPage, 'per_page' => $this->perPage],
            ],
            'sorts' => [
                'members' => LoanFundStatementService::resolveSort('members', $this->membersSort, $this->members_columns),
                'subscriptions' => LoanFundStatementService::resolveSort('subscriptions', $this->subscriptionsSort, $this->subscriptions_columns),
                'loans' => LoanFundStatementService::resolveSort('loans', $this->loansSort, $this->loans_columns),
                'loan_payments' => LoanFundStatementService::resolveSort('loan_payments', $this->loanPaymentsSort, $this->loan_payments_columns),
                'overdue' => LoanFundStatementService::resolveSort('overdue', $this->overdueSort, $this->overdue_columns),
            ],
        ]);
    }

    public function getStatementPdfUrl(bool $download = false, ?string $section = null): string
    {
        $params = [
            'fund_id' => $this->fund_id,
            'filter_type' => $section ?? $this->filter_type,
            'preset' => $this->preset,
            'cards' => $section ? LoanFundStatementService::NONE_SENTINEL : LoanFundStatementService::encodeSelection($this->summary_cards),
            'members_cols' => LoanFundStatementService::encodeSelection($this->members_columns),
            'subs_cols' => LoanFundStatementService::encodeSelection($this->subscriptions_columns),
            'loans_cols' => LoanFundStatementService::encodeSelection($this->loans_columns),
            'loan_pays_cols' => LoanFundStatementService::encodeSelection($this->loan_payments_columns),
            'overdue_cols' => LoanFundStatementService::encodeSelection($this->overdue_columns),
        ];

        foreach ([
            'member_id' => $this->member_id,
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'payment_status' => $this->payment_status,
            'loan_status' => $this->loan_status,
            'closure_status' => $this->closure_status,
            'members_sort' => $this->membersSort,
            'subs_sort' => $this->subscriptionsSort,
            'loans_sort' => $this->loansSort,
            'loan_pays_sort' => $this->loanPaymentsSort,
            'overdue_sort' => $this->overdueSort,
            'download' => $download ? '1' : null,
        ] as $k => $v) {
            if ($v !== null && $v !== '') {
                $params[$k] = $v;
            }
        }

        return route('loan-funds.statement.pdf', $params);
    }

    public function getVouchersPdfUrl(bool $download = false): string
    {
        return route('loan-funds.vouchers.pdf', [
            'fund' => $this->fund_id,
            'type' => 'all',
            'member_id' => $this->member_id,
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'payment_status' => $this->payment_status,
            'loan_status' => $this->loan_status,
            'closure_status' => $this->closure_status,
            'download' => $download ? 1 : null,
        ]);
    }

    private function resetPages(): void
    {
        $this->membersPage = 1;
        $this->subscriptionsPage = 1;
        $this->loansPage = 1;
        $this->loanPaymentsPage = 1;
        $this->overduePage = 1;
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('navigation.funds_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('navigation.loan_fund_statement');
    }

    public function getTitle(): string
    {
        return __('funds.loan_statement.title');
    }

    protected function getHeaderActions(): array
    {
        return SectionSubNavigationActions::loanFunds('statement');
    }
}
