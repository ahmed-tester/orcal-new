<?php

namespace App\Filament\Pages;

use App\Enums\AssetFundVoucherType;
use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\AssetFunds\AssetFundResource;
use App\Models\AssetFund;
use App\Models\AssetFundVoucher;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\Funds\AssetFundStatementService;
use App\Services\Panel\SectionNavigationService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Collection;
use Livewire\Attributes\Session;

class AssetFundStatement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?int $navigationSort = 22;

    protected string $view = 'filament.pages.asset-fund-statement';

    public static function shouldRegisterNavigation(): bool
    {
        return SectionNavigationService::shouldRegisterSubResource(AssetFundResource::class, static::class);
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        $auth = app(CompanyAuthorizationService::class);

        return $user->isSuperAdmin()
            || $auth->hasExplicitPermission($user, 'view_asset_fund_statement')
            || $auth->hasExplicitPermission($user, 'view_any_asset_fund');
    }

    // ─── Filter State ─────────────────────────────────────────────────────
    public ?int $fund_id = null;

    public ?string $company_filter = null;

    public ?string $contractor_filter = null;

    public ?string $date_from = null;

    public ?string $date_to = null;

    public string $filter_type = 'all';

    /**
     * Statement purpose preset: all, tax, deductions, totals, custom.
     */
    #[Session]
    public string $preset = 'all';

    /**
     * Selected optional deposit table columns (kept per session).
     *
     * @var array<string>
     */
    #[Session]
    public array $deposit_columns = [
        'contractor', 'company_name', 'gross_amount', 'tax_amount', 'net_after_tax',
        'retention_pct', 'fund_share_pct', 'net_after_deductions', 'notes',
    ];

    /**
     * Selected optional withdrawal table columns (kept per session).
     *
     * @var array<string>
     */
    #[Session]
    public array $withdrawal_columns = [
        'amount_without_tax', 'tax_amount', 'gross_amount', 'notes',
    ];

    /**
     * Selected summary cards (kept per session).
     *
     * @var array<string>
     */
    #[Session]
    public array $summary_cards = [
        'total_deposits', 'total_withdrawals', 'total_tax', 'total_retention', 'net_balance', 'gross_balance',
    ];

    public ?string $depositSort = null;

    public ?string $withdrawalSort = null;

    public function sortTable(string $table, string $column): void
    {
        if (! in_array($table, ['deposit', 'withdrawal'], true)) {
            return;
        }

        $visible = $table === 'deposit' ? $this->selected_deposit_columns : $this->selected_withdrawal_columns;
        $property = $table.'Sort';
        $this->{$property} = AssetFundStatementService::resolveSort($table, match ($this->{$property}) {
            $column.':asc' => $column.':desc',
            $column.':desc' => null,
            default => $column === 'date' ? 'date:desc' : $column.':asc',
        }, $visible);
    }

    public function getActiveDepositSortProperty(): ?string
    {
        return AssetFundStatementService::resolveSort('deposit', $this->depositSort, $this->selected_deposit_columns);
    }

    public function getActiveWithdrawalSortProperty(): ?string
    {
        return AssetFundStatementService::resolveSort('withdrawal', $this->withdrawalSort, $this->selected_withdrawal_columns);
    }

    public function mount(): void
    {
        if ($this->preset === 'all') {
            $this->deposit_columns = array_keys(AssetFundStatementService::customizableDepositColumns());
            $this->summary_cards = array_keys(AssetFundStatementService::summaryCards());
        } elseif (! in_array('gross_balance', $this->summary_cards, true)) {
            $this->summary_cards[] = 'gross_balance';
        }
    }

    public function getTitle(): string
    {
        return __('asset_funds.statement.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('navigation.asset_fund_statement');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('navigation.public_finance_and_services');
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    protected function getHeaderActions(): array
    {
        return SectionSubNavigationActions::assetFunds('statement');
    }

    // ─── Data Getters ──────────────────────────────────────────────────────

    public function getFundsProperty(): Collection
    {
        return AssetFund::query()
            ->accessibleBy(auth()->user())
            ->orderBy('fund_name')
            ->get(['id', 'fund_name', 'fund_number']);
    }

    /**
     * @return array{companies: array<string, string>, contractors: array<string, string>}
     */
    public function getFundFilterOptionsProperty(): array
    {
        if (! $this->selected_fund) {
            return ['companies' => [], 'contractors' => []];
        }

        return AssetFundStatementService::fundFilterOptions($this->selected_fund->id);
    }

    /**
     * @return array<string, string>
     */
    public function getCompanyFilterOptionsProperty(): array
    {
        return $this->fund_filter_options['companies'];
    }

    /**
     * @return array<string, string>
     */
    public function getContractorFilterOptionsProperty(): array
    {
        return $this->fund_filter_options['contractors'];
    }

    public function getDepositVouchersProperty(): Collection
    {
        if (! $this->selected_fund) {
            return collect();
        }

        $query = AssetFundVoucher::with(['company', 'creator', 'linkedDepositVoucher'])
            ->where('asset_fund_id', $this->selected_fund->id)
            ->where(function ($q) {
                $q->where('type', 'deposit')
                    ->orWhere('type', AssetFundVoucherType::DEPOSIT->value);
            });

        if ($this->date_from) {
            $query->whereDate('voucher_date', '>=', $this->date_from);
        }

        if ($this->date_to) {
            $query->whereDate('voucher_date', '<=', $this->date_to);
        }

        AssetFundStatementService::applyPartyFilter(
            $query,
            'deposit',
            $this->company_filter,
            $this->contractor_filter,
        );

        return AssetFundStatementService::sortVouchers($query->get(), 'deposit', $this->active_deposit_sort);
    }

    public function getWithdrawalVouchersProperty(): Collection
    {
        if (! $this->selected_fund) {
            return collect();
        }

        $query = AssetFundVoucher::with(['company', 'creator', 'linkedDepositVoucher'])
            ->where('asset_fund_id', $this->selected_fund->id)
            ->where(function ($q) {
                $q->where('type', 'withdrawal')
                    ->orWhere('type', AssetFundVoucherType::WITHDRAWAL->value);
            });

        if ($this->date_from) {
            $query->whereDate('voucher_date', '>=', $this->date_from);
        }

        if ($this->date_to) {
            $query->whereDate('voucher_date', '<=', $this->date_to);
        }

        AssetFundStatementService::applyPartyFilter(
            $query,
            'withdrawal',
            $this->company_filter,
            $this->contractor_filter,
        );

        return AssetFundStatementService::sortVouchers($query->get(), 'withdrawal', $this->active_withdrawal_sort);
    }

    public function getVouchersProperty(): Collection
    {
        return match ($this->filter_type) {
            'deposit' => $this->deposit_vouchers,
            'withdrawal' => $this->withdrawal_vouchers,
            default => $this->deposit_vouchers->concat($this->withdrawal_vouchers)->sortBy('voucher_date')->values(),
        };
    }

    public function getDepositsSummaryProperty(): array
    {
        return AssetFundStatementService::depositsSummary($this->deposit_vouchers);
    }

    public function getWithdrawalsSummaryProperty(): array
    {
        return AssetFundStatementService::withdrawalsSummary($this->withdrawal_vouchers);
    }

    public function getSummaryProperty(): array
    {
        return AssetFundStatementService::summary($this->deposit_vouchers, $this->withdrawal_vouchers);
    }

    public function getSelectedFundProperty(): ?AssetFund
    {
        return $this->fund_id
            ? AssetFund::query()->accessibleBy(auth()->user())->find($this->fund_id)
            : null;
    }

    /**
     * @return array<string, string>
     */
    public function getDepositColumnOptionsProperty(): array
    {
        return AssetFundStatementService::depositColumnOptions();
    }

    /**
     * @return array<string, string>
     */
    public function getWithdrawalColumnOptionsProperty(): array
    {
        return AssetFundStatementService::withdrawalColumnOptions();
    }

    /**
     * @return array<string, string>
     */
    public function getPresetOptionsProperty(): array
    {
        return [
            'all' => __('asset_funds.statement.columns_panel.presets.all'),
            'tax' => __('asset_funds.statement.columns_panel.presets.tax'),
            'deductions' => __('asset_funds.statement.columns_panel.presets.deductions'),
            'custom' => __('asset_funds.statement.columns_panel.presets.custom'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function getSummaryCardOptionsProperty(): array
    {
        return AssetFundStatementService::summaryCards();
    }

    /**
     * @return array<string>
     */
    public function getSelectedDepositColumnsProperty(): array
    {
        return AssetFundStatementService::resolveActiveDepositColumns(
            $this->deposit_columns,
        );
    }

    /**
     * @return array<string>
     */
    public function getSelectedWithdrawalColumnsProperty(): array
    {
        return AssetFundStatementService::resolveActiveWithdrawalColumns(
            $this->withdrawal_columns,
        );
    }

    /**
     * @return array<string>
     */
    public function getSelectedCardsProperty(): array
    {
        return AssetFundStatementService::resolveActiveCards(
            $this->summary_cards,
            $this->filter_type,
        );
    }

    // ─── Actions & Lifecycle Hooks ───────────────────────────────────────

    public function updatedFundId(): void
    {
        $this->company_filter = null;
        $this->contractor_filter = null;
    }

    public function updatedCompanyFilter(?string $value): void
    {
        if (filled($value)) {
            $this->contractor_filter = null;
        } else {
            $this->company_filter = null;
        }
    }

    public function updatedContractorFilter(?string $value): void
    {
        if (filled($value)) {
            $this->company_filter = null;
        } else {
            $this->contractor_filter = null;
        }
    }

    public function updatedPreset(string $value): void
    {
        $this->applyPreset($value);
    }

    public function updatedDepositColumns(): void
    {
        $this->preset = 'custom';
    }

    public function updatedWithdrawalColumns(): void
    {
        $this->preset = 'custom';
    }

    public function updatedSummaryCards(): void
    {
        $this->preset = 'custom';
    }

    public function applyFilter(): void
    {
        // Livewire reactive
    }

    /**
     * Apply a ready-made column/card preset.
     */
    public function applyPreset(string $preset): void
    {
        $this->preset = $preset;

        $deposit = array_keys(AssetFundStatementService::customizableDepositColumns());
        $withdrawal = array_keys(AssetFundStatementService::customizableWithdrawalColumns());
        $cards = array_keys(AssetFundStatementService::summaryCards());

        switch ($preset) {
            case 'tax':
                $this->deposit_columns = ['contractor', 'company_name', 'gross_amount', 'tax_amount', 'net_after_tax'];
                $this->withdrawal_columns = ['amount_without_tax', 'tax_amount', 'gross_amount'];
                $this->summary_cards = ['total_tax'];
                break;

            case 'deductions':
                $this->deposit_columns = ['contractor', 'company_name', 'gross_amount', 'net_after_tax', 'retention_pct', 'fund_share_pct', 'net_after_deductions'];
                $this->withdrawal_columns = ['gross_amount'];
                $this->summary_cards = ['total_retention'];
                break;

            case 'custom':
                // Retains manual selections
                break;

            case 'all':
            default:
                $this->preset = 'all';
                $this->deposit_columns = $deposit;
                $this->withdrawal_columns = $withdrawal;
                $this->summary_cards = $cards;
                break;
        }
    }

    /**
     * Select every column/card of one group (deposit, withdrawal, cards).
     */
    public function selectAllColumns(string $group): void
    {
        $this->preset = 'custom';

        match ($group) {
            'deposit' => $this->deposit_columns = array_keys(AssetFundStatementService::customizableDepositColumns()),
            'withdrawal' => $this->withdrawal_columns = array_keys(AssetFundStatementService::customizableWithdrawalColumns()),
            'cards' => $this->summary_cards = array_keys(AssetFundStatementService::summaryCards()),
            default => null,
        };
    }

    /**
     * Clear every column/card of one group (deposit, withdrawal, cards).
     */
    public function clearColumns(string $group): void
    {
        $this->preset = 'custom';

        match ($group) {
            'deposit' => $this->deposit_columns = [],
            'withdrawal' => $this->withdrawal_columns = [],
            'cards' => $this->summary_cards = [],
            default => null,
        };
    }

    public function exportPdf(): void
    {
        if (! $this->fund_id) {
            return;
        }

        $params = http_build_query(array_filter([
            'fund_id' => $this->fund_id,
            'company_filter' => $this->company_filter,
            'contractor_filter' => $this->contractor_filter,
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'filter_type' => $this->filter_type,
            'preset' => $this->preset,
            'deposit_sort' => $this->active_deposit_sort,
            'deposit_cols' => implode(',', $this->selected_deposit_columns),
            'withdrawal_sort' => $this->active_withdrawal_sort,
            'withdrawal_cols' => implode(',', $this->selected_withdrawal_columns),
            'cards' => implode(',', $this->selected_cards),
        ], fn ($v) => $v !== null && $v !== ''));

        $this->js("window.open('/asset-fund-statement/pdf?".$params."', '_blank')");
    }
}
