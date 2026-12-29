<?php

namespace App\Filament\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Models\RoscaFund;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Financial\Funds\RoscaFundStatementService;
use App\Services\Panel\SectionNavigationService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Livewire\Attributes\Session;

class RoscaFundStatement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?int $navigationSort = 8;

    protected string $view = 'filament.pages.rosca-fund-statement';

    public static function shouldRegisterNavigation(): bool
    {
        return SectionNavigationService::shouldRegisterRoscaFundSubResource(static::class);
    }

    public static function canAccess(): bool
    {
        return RoscaFundStatementService::canAccessStatement(auth()->user());
    }

    // ─── Filter State ─────────────────────────────────────────────────────
    public ?int $fund_id = null;

    public ?int $member_id = null;

    public ?string $period_month = null;

    public ?string $date_from = null;

    public ?string $date_to = null;

    public string $filter_type = 'all';

    public ?string $payment_status = null;

    public ?string $payout_status = null;

    #[Session]
    public string $preset = 'all';

    /** @var array<int, string> */
    #[Session]
    public array $summary_cards = [];

    /** @var array<int, string>|null */
    #[Session]
    public ?array $member_summary_cards = null;

    /** @var array<int, string> */
    #[Session]
    public array $members_columns = [];

    /** @var array<int, string> */
    #[Session]
    public array $payments_columns = [];

    public ?string $membersSort = 'turn_order:asc';

    public ?string $paymentsSort = 'period_month:desc';

    public int $perPage = 25;

    public int $membersPage = 1;

    public int $paymentsPage = 1;

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->member_summary_cards ??= array_keys(RoscaFundStatementService::memberSummaryCards());

        if ($this->preset === 'all' && $this->summary_cards === []) {
            $this->applyPreset('all');
        } elseif ($this->preset === 'all' && $this->hasLegacyDefaultCards()) {
            $this->summary_cards = RoscaFundStatementService::defaultSummaryCards();
        }

        if (in_array($this->preset, ['all', 'turns'], true) && $this->hasLegacyDefaultMembersColumns()) {
            $this->members_columns = array_keys(RoscaFundStatementService::membersColumns());
        }

        $requestedFund = request()->query('fund_id');
        if (is_numeric($requestedFund) && RoscaFund::whereKey((int) $requestedFund)->exists()) {
            $this->fund_id = (int) $requestedFund;
        } else {
            $this->fund_id = RoscaFund::query()->orderBy('id')->value('id');
        }

        $requestedMember = request()->query('member_id');
        if ($this->fund_id && is_numeric($requestedMember)) {
            $member = RoscaFundStatementService::resolveMemberForFund($this->fund_id, (int) $requestedMember);
            $this->member_id = $member?->id;
        }

        $requestedMonth = request()->query('period_month');
        if ($this->fund_id && is_string($requestedMonth) && $requestedMonth !== '') {
            $this->period_month = FundFilterOptions::resolveSelectedRoscaMonth(
                $requestedMonth,
                $this->fund_id,
                FundFilterOptions::ROSCA_MONTH_CONTEXT_STATEMENT,
            );
            $this->syncPeriodMonthBounds();
        }
    }

    public function updatedFundId(): void
    {
        $this->member_id = null;
        $this->period_month = FundFilterOptions::resolveSelectedRoscaMonth(
            $this->period_month,
            $this->fund_id,
            FundFilterOptions::ROSCA_MONTH_CONTEXT_STATEMENT,
        );
        $this->syncPeriodMonthBounds();
        $this->resetPages();
    }

    public function updatedMemberId(): void
    {
        if ($this->fund_id && $this->member_id) {
            $member = RoscaFundStatementService::resolveMemberForFund($this->fund_id, $this->member_id);
            $this->member_id = $member?->id;
        }
        $this->resetPages();
    }

    public function updatedPeriodMonth(): void
    {
        $this->period_month = FundFilterOptions::resolveSelectedRoscaMonth(
            $this->period_month,
            $this->fund_id,
            FundFilterOptions::ROSCA_MONTH_CONTEXT_STATEMENT,
        );
        $this->syncPeriodMonthBounds();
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

    public function updatedPayoutStatus(): void
    {
        $this->resetPages();
    }

    public function applyPreset(string $presetKey): void
    {
        $presets = RoscaFundStatementService::presets();
        if (! isset($presets[$presetKey])) {
            return;
        }

        $p = $presets[$presetKey];
        $this->preset = $presetKey;
        $this->filter_type = $p['filter_type'];
        $this->summary_cards = $p['cards'];
        $this->member_summary_cards = array_keys(RoscaFundStatementService::memberSummaryCards());
        $this->members_columns = $p['members'];
        $this->payments_columns = $p['payments'];
        $this->resetPages();
    }

    public function resetFilters(): void
    {
        $this->member_id = null;
        $this->period_month = null;
        $this->date_from = null;
        $this->date_to = null;
        $this->filter_type = 'all';
        $this->payment_status = null;
        $this->payout_status = null;
        $this->resetPages();
    }

    public function selectAllGroup(string $group): void
    {
        $this->preset = 'custom';
        if ($group === 'cards' && $this->member_id) {
            $this->member_summary_cards = array_keys(RoscaFundStatementService::memberSummaryCards());

            return;
        }
        match ($group) {
            'cards' => $this->summary_cards = array_keys(RoscaFundStatementService::summaryCards()),
            'members' => $this->members_columns = array_keys(RoscaFundStatementService::membersColumns()),
            'payments' => $this->payments_columns = array_keys(RoscaFundStatementService::paymentsColumns()),
            default => null,
        };
    }

    public function clearGroup(string $group): void
    {
        $this->preset = 'custom';
        if ($group === 'cards' && $this->member_id) {
            $this->member_summary_cards = [];

            return;
        }
        match ($group) {
            'cards' => $this->summary_cards = [],
            'members' => $this->members_columns = [],
            'payments' => $this->payments_columns = [],
            default => null,
        };
    }

    public function sortTable(string $table, string $column): void
    {
        $propMap = [
            'members' => ['membersSort', $this->members_columns],
            'payments' => ['paymentsSort', $this->payments_columns],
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

        $this->{$prop} = RoscaFundStatementService::resolveSort($table, $next, $visible);
    }

    public function getFundOptionsProperty(): array
    {
        return RoscaFundStatementService::fundOptions();
    }

    public function getMemberOptionsProperty(): array
    {
        return $this->fund_id ? RoscaFundStatementService::memberOptions($this->fund_id) : [];
    }

    public function getMonthOptionsProperty(): array
    {
        return FundFilterOptions::roscaMonths($this->fund_id, FundFilterOptions::ROSCA_MONTH_CONTEXT_STATEMENT);
    }

    public function getStatementDataProperty(): ?array
    {
        if (! static::canAccess() || ! $this->fund_id) {
            return null;
        }

        $fund = RoscaFund::find($this->fund_id);
        if (! $fund) {
            return null;
        }

        return RoscaFundStatementService::buildStatement($fund, [
            'member_id' => $this->member_id,
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'filter_type' => $this->filter_type,
            'payment_status' => $this->payment_status,
            'payout_status' => $this->payout_status,
            'sections' => [
                'members' => in_array($this->filter_type, ['all', 'members'], true) && $this->members_columns !== [],
                'payments' => in_array($this->filter_type, ['all', 'payments'], true) && $this->payments_columns !== [],
            ],
            'pagination' => [
                'payments' => ['page' => $this->paymentsPage, 'per_page' => $this->perPage],
            ],
            'sorts' => [
                'members' => RoscaFundStatementService::resolveSort('members', $this->membersSort, $this->members_columns),
                'payments' => RoscaFundStatementService::resolveSort('payments', $this->paymentsSort, $this->payments_columns),
            ],
        ]);
    }

    public function getStatementPdfUrl(bool $download = false, ?string $section = null): string
    {
        $params = [
            'fund_id' => $this->fund_id,
            'filter_type' => $section ?? $this->filter_type,
            'preset' => $this->preset,
            'cards' => RoscaFundStatementService::encodeSelection($section ? [] : ($this->member_id ? $this->member_summary_cards ?? [] : $this->summary_cards)),
            'members_cols' => RoscaFundStatementService::encodeSelection($this->members_columns),
            'payments_cols' => RoscaFundStatementService::encodeSelection($this->payments_columns),
        ];

        foreach ([
            'member_id' => $this->member_id,
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'payment_status' => $this->payment_status,
            'payout_status' => $this->payout_status,
            'members_sort' => $this->membersSort,
            'payments_sort' => $this->paymentsSort,
            'download' => $download ? '1' : null,
        ] as $k => $v) {
            if ($v !== null && $v !== '') {
                $params[$k] = $v;
            }
        }

        return route('rosca-funds.statement.pdf', $params);
    }

    private function hasLegacyDefaultCards(): bool
    {
        $current = array_values(array_unique($this->summary_cards));
        $legacy = RoscaFundStatementService::LEGACY_DEFAULT_SUMMARY_CARDS;
        sort($current);
        sort($legacy);

        return $current === $legacy;
    }

    private function hasLegacyDefaultMembersColumns(): bool
    {
        $current = array_values(array_unique($this->members_columns));
        $legacy = RoscaFundStatementService::LEGACY_DEFAULT_MEMBERS_COLUMNS;
        sort($current);
        sort($legacy);

        return $current === $legacy;
    }

    private function syncPeriodMonthBounds(): void
    {
        $bounds = FundFilterOptions::parseMonthBounds($this->period_month);
        $this->period_month = $bounds['month_key'] ?? null;
        $this->date_from = $bounds['start'] ?? null;
        $this->date_to = $bounds['end'] ?? null;
    }

    private function resetPages(): void
    {
        $this->membersPage = 1;
        $this->paymentsPage = 1;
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
        return __('navigation.rosca_fund_statement');
    }

    public function getTitle(): string
    {
        return __('funds.rosca_statement.title');
    }

    protected function getHeaderActions(): array
    {
        return SectionSubNavigationActions::roscaFunds('statement');
    }
}
