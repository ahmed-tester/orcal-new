<x-filament-panels::page>
    <style>
        .rf-card { background: #fff; border: 1px solid #e2e8f0; border-radius: .875rem; padding: 1.25rem; box-shadow: 0 1px 3px rgba(0,0,0,.05); margin-bottom: 1.25rem; }
        .dark .rf-card { background: #1e293b; border-color: #334155; }
        .rf-title { font-size: 1.2rem; font-weight: 800; color: #082c50; margin-bottom: .25rem; }
        .dark .rf-title { color: #f8fafc; }
        .rf-subtitle { font-size: .85rem; color: #64748b; margin-bottom: 1rem; }
        .rf-filter-grid { display: grid; grid-template-columns: 1fr; gap: .95rem; }
        @media (min-width: 640px) and (max-width: 1023px) {
            .rf-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .rf-filter-grid > :last-child { grid-column: 1 / -1; }
        }
        @media (min-width: 1024px) {
            .rf-filter-grid { grid-template-columns: repeat(12, minmax(0, 1fr)); }
            .rf-filter-grid > :nth-child(-n+4) { grid-column: span 3; }
            .rf-filter-grid > :nth-child(n+5) { grid-column: span 4; }
        }
        .rf-label { font-size: .84rem; font-weight: 700; color: #1e293b; margin-bottom: .38rem; display: block; }
        .dark .rf-label { color: #e2e8f0; }
        .rf-input { width: 100%; min-height: 42px; padding: .6rem .85rem; border-radius: .6rem; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: .9rem; transition: border-color .15s ease, box-shadow .15s ease; }
        .rf-input:focus { outline: none; border-color: #082c50; box-shadow: 0 0 0 3px rgba(8,44,80,.1); }
        .dark .rf-input { background: #0f172a; border-color: #334155; color: #f8fafc; }
        .dark .rf-input:focus { border-color: #38bdf8; box-shadow: 0 0 0 3px rgba(56,189,248,.15); }
        .rf-filter-grid .fb-col { width: 100%; }
        .rf-filter-grid .fb-label { font-size: .84rem; font-weight: 700; color: #1e293b; margin-bottom: .38rem; display: block; }
        .dark .rf-filter-grid .fb-label { color: #e2e8f0; }
        .rf-filter-grid .fb-select-trigger { width: 100%; min-height: 42px; padding: .55rem .85rem; border-radius: .6rem; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: .88rem; font-weight: 600; display: flex; align-items: center; justify-content: space-between; gap: .5rem; cursor: pointer; text-align: right; transition: border-color .15s ease, box-shadow .15s ease; }
        .rf-filter-grid .fb-select-trigger:hover { border-color: #94a3b8; }
        .rf-filter-grid .fb-select-trigger.active { border-color: #082c50; box-shadow: 0 0 0 3px rgba(8,44,80,.1); }
        .dark .rf-filter-grid .fb-select-trigger { background: #0f172a; border-color: #334155; color: #f8fafc; }
        .dark .rf-filter-grid .fb-select-trigger.active { border-color: #38bdf8; box-shadow: 0 0 0 3px rgba(56,189,248,.15); }
        .rf-filter-grid .fb-select-label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .rf-filter-grid .fb-select-arrow { width: 1rem; height: 1rem; color: #64748b; flex-shrink: 0; }
        .rf-filter-grid .fb-select-dropdown { position: absolute; inset-inline: 0; top: calc(100% + 6px); z-index: 40; background: #fff; border: 1px solid #cbd5e1; border-radius: .75rem; box-shadow: 0 12px 28px rgba(15,23,42,.14); overflow: hidden; }
        .dark .rf-filter-grid .fb-select-dropdown { background: #1e293b; border-color: #334155; box-shadow: 0 12px 28px rgba(0,0,0,.4); }
        .rf-filter-grid .fb-select-search-box { display: flex; align-items: center; gap: .45rem; padding: .5rem .65rem; border-bottom: 1px solid #e2e8f0; background: #f8fafc; }
        .dark .rf-filter-grid .fb-select-search-box { border-bottom-color: #334155; background: #0f172a; }
        .rf-filter-grid .search-icon { width: .95rem; height: .95rem; color: #64748b; flex-shrink: 0; }
        .rf-filter-grid .fb-select-search-input { width: 100%; border: none; background: transparent; font-size: .82rem; color: #0f172a; outline: none; }
        .dark .rf-filter-grid .fb-select-search-input { color: #f8fafc; }
        .rf-filter-grid .search-clear-btn { border: none; background: transparent; color: #64748b; cursor: pointer; display: inline-flex; padding: .1rem; }
        .rf-filter-grid .fb-select-list { max-height: 230px; overflow-y: auto; list-style: none; margin: 0; padding: .35rem; }
        .rf-filter-grid .fb-select-option { display: flex; align-items: center; justify-content: space-between; gap: .5rem; padding: .5rem .7rem; border-radius: .5rem; font-size: .84rem; color: #1e293b; cursor: pointer; transition: background .12s ease; }
        .rf-filter-grid .fb-select-option:hover { background: #f1f5f9; }
        .rf-filter-grid .fb-select-option.selected { background: rgba(8,44,80,.09); color: #082c50; font-weight: 700; }
        .dark .rf-filter-grid .fb-select-option { color: #e2e8f0; }
        .dark .rf-filter-grid .fb-select-option:hover { background: #334155; }
        .dark .rf-filter-grid .fb-select-option.selected { background: rgba(56,189,248,.16); color: #38bdf8; }
        .rf-filter-grid .fb-select-check-icon { width: .95rem; height: .95rem; color: #082c50; flex-shrink: 0; }
        .dark .rf-filter-grid .fb-select-check-icon { color: #38bdf8; }
        .rf-filter-grid .fb-select-empty { padding: .75rem; text-align: center; font-size: .8rem; color: #64748b; }
        .rf-actions { display: flex; flex-wrap: wrap; gap: .65rem; margin-top: 1.15rem; align-items: stretch; }
        .rf-btn { display: inline-flex; align-items: center; justify-content: center; gap: .4rem; padding: .48rem .95rem; border-radius: .55rem; font-size: .82rem; font-weight: 700; text-decoration: none; border: none; cursor: pointer; transition: filter .15s ease, transform .12s ease; }
        .rf-btn:hover { filter: brightness(1.06); transform: translateY(-1px); }
        .rf-actions .rf-btn { flex: 1 1 auto; min-height: 42px; padding: .65rem 1rem; font-size: .86rem; text-align: center; white-space: nowrap; }
        .rf-btn-primary { background: #082c50; color: #fff; }
        .rf-btn-success { background: #15803d; color: #fff; }
        .rf-btn-blue { background: #1d4ed8; color: #fff; }
        .rf-btn-gray { background: #e2e8f0; color: #1e293b; }
        .dark .rf-btn-gray { background: #334155; color: #f8fafc; }
        .rf-stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(225px, 1fr)); gap: .9rem; margin-bottom: 1.25rem; }
        @media (min-width: 1280px) { .rf-stats-grid--member { grid-template-columns: repeat(5, minmax(0, 1fr)); } }
        .rf-stat { position: relative; display: flex; flex-direction: column; justify-content: space-between; gap: .75rem; min-height: 108px; background: #fff; border: 1px solid #e2e8f0; border-top: 3px solid var(--stat-accent, #082c50); border-radius: .875rem; padding: .95rem 1.05rem; box-shadow: 0 1px 2px rgba(15,23,42,.04), 0 4px 12px rgba(15,23,42,.03); transition: transform .15s ease, box-shadow .15s ease, border-color .15s ease; }
        .rf-stat:hover { transform: translateY(-2px); box-shadow: 0 6px 18px rgba(15,23,42,.07); }
        .dark .rf-stat { background: #1e293b; border-color: #334155; border-top-color: var(--stat-accent-dark, var(--stat-accent, #38bdf8)); box-shadow: 0 2px 8px rgba(0,0,0,.22); }
        .rf-stat-head { display: flex; align-items: flex-start; justify-content: space-between; gap: .6rem; }
        .rf-stat-label { font-size: .78rem; font-weight: 700; line-height: 1.4; color: #64748b; }
        .dark .rf-stat-label { color: #94a3b8; }
        .rf-stat-icon { flex-shrink: 0; width: 2.1rem; height: 2.1rem; border-radius: .6rem; display: inline-flex; align-items: center; justify-content: center; background: var(--stat-bg, rgba(8,44,80,.08)); color: var(--stat-accent, #082c50); }
        .dark .rf-stat-icon { background: var(--stat-bg-dark, rgba(56,189,248,.14)); color: var(--stat-accent-dark, var(--stat-accent, #38bdf8)); }
        .rf-stat-icon svg { width: 1.15rem; height: 1.15rem; }
        .rf-stat-val-wrap { display: flex; align-items: baseline; gap: .32rem; flex-wrap: nowrap; min-width: 0; }
        .rf-stat-val { font-size: 1.25rem; font-weight: 800; line-height: 1.2; color: #0f172a; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .rf-stat-val.is-compact { font-size: clamp(.98rem, 1.15vw, 1.12rem); }
        .rf-stats-grid--member .rf-stat-val.is-compact { white-space: normal; overflow-wrap: anywhere; }
        .rf-stat-val.is-ltr { direction: ltr; unicode-bidi: isolate; }
        .dark .rf-stat-val { color: #f8fafc; }
        .rf-stat-unit { font-size: .76rem; font-weight: 700; color: #64748b; white-space: nowrap; flex-shrink: 0; }
        .dark .rf-stat-unit { color: #94a3b8; }
        .rf-stat--navy { --stat-accent: #082c50; --stat-bg: rgba(8,44,80,.08); --stat-accent-dark: #60a5fa; --stat-bg-dark: rgba(96,165,250,.14); }
        .rf-stat--sky { --stat-accent: #0284c7; --stat-bg: rgba(2,132,199,.1); --stat-accent-dark: #38bdf8; --stat-bg-dark: rgba(56,189,248,.14); }
        .rf-stat--emerald { --stat-accent: #15803d; --stat-bg: rgba(21,128,61,.1); --stat-accent-dark: #4ade80; --stat-bg-dark: rgba(74,222,128,.14); }
        .rf-stat--emerald .rf-stat-val { color: #166534; }
        .dark .rf-stat--emerald .rf-stat-val { color: #4ade80; }
        .rf-stat--teal { --stat-accent: #0d9488; --stat-bg: rgba(13,148,136,.1); --stat-accent-dark: #2dd4bf; --stat-bg-dark: rgba(45,212,191,.14); }
        .rf-stat--teal .rf-stat-val { color: #115e59; }
        .dark .rf-stat--teal .rf-stat-val { color: #2dd4bf; }
        .rf-stat--amber { --stat-accent: #d97706; --stat-bg: rgba(217,119,6,.11); --stat-accent-dark: #fbbf24; --stat-bg-dark: rgba(251,191,36,.14); }
        .rf-stat--amber .rf-stat-val { color: #b45309; }
        .dark .rf-stat--amber .rf-stat-val { color: #fbbf24; }
        .rf-stat--indigo { --stat-accent: #4f46e5; --stat-bg: rgba(79,70,229,.1); --stat-accent-dark: #818cf8; --stat-bg-dark: rgba(129,140,248,.14); }
        .rf-stat--violet { --stat-accent: #7c3aed; --stat-bg: rgba(124,58,237,.1); --stat-accent-dark: #a78bfa; --stat-bg-dark: rgba(167,139,250,.14); }
        .rf-stat--slate { --stat-accent: #475569; --stat-bg: rgba(71,85,105,.09); --stat-accent-dark: #94a3b8; --stat-bg-dark: rgba(148,163,184,.14); }
        .rf-table-wrap { overflow-x: auto; border: 1px solid #e2e8f0; border-radius: .75rem; }
        .dark .rf-table-wrap { border-color: #334155; }
        table.rf-table { width: 100%; border-collapse: collapse; font-size: .8rem; }
        table.rf-table th { background: #f8fafc; color: #0f172a; border-bottom: 1px solid #cbd5e1; padding: .6rem .55rem; font-weight: 800; text-align: start; white-space: nowrap; }
        .dark table.rf-table th { background: #0f172a; color: #e2e8f0; border-bottom-color: #334155; }
        table.rf-table td { border-bottom: 1px solid #e2e8f0; padding: .55rem; color: #1e293b; }
        .dark table.rf-table td { border-bottom-color: #334155; color: #e2e8f0; }
        .rf-sort-btn { background: transparent; border: none; color: inherit; font-weight: 800; cursor: pointer; display: inline-flex; align-items: center; gap: .25rem; padding: 0; }
        .rf-section-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: .5rem; margin-bottom: .75rem; }
        .rf-section-title { font-size: 1rem; font-weight: 800; color: #082c50; }
        .dark .rf-section-title { color: #f8fafc; }
        .rf-diag { background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; border-radius: .75rem; padding: .85rem 1rem; margin-bottom: 1.25rem; font-size: .82rem; }
        .dark .rf-diag { background: rgba(146,64,14,.2); border-color: #b45309; color: #fde68a; }
        .rf-info { background: #eff6ff; border: 1px solid #93c5fd; color: #1e3a8a; border-radius: .75rem; padding: .85rem 1rem; margin-bottom: 1.25rem; font-size: .82rem; }
        .dark .rf-info { background: rgba(30,58,138,.25); border-color: #3b82f6; color: #bfdbfe; }
        .rf-details { border: 1px solid #e2e8f0; border-radius: .75rem; margin-top: 1rem; overflow: hidden; }
        .dark .rf-details { border-color: #334155; }
        .rf-details > summary { cursor: pointer; padding: .7rem 1rem; font-weight: 800; font-size: .85rem; background: #f8fafc; color: #082c50; }
        .dark .rf-details > summary { background: #0f172a; color: #f8fafc; }
        .rf-preset-btn { padding: .35rem .75rem; border-radius: 999px; border: 1px solid #cbd5e1; background: #fff; font-size: .75rem; font-weight: 700; cursor: pointer; }
        .rf-preset-btn.is-active { background: #082c50; color: #fff; border-color: #082c50; }
        .rf-pager { display: flex; justify-content: space-between; align-items: center; padding: .6rem .75rem; font-size: .78rem; color: #64748b; }
    </style>

    @php
        $statement = $this->statementData;
        $presets = \App\Services\Financial\Funds\RoscaFundStatementService::presets();
        $memberMode = ! empty($statement['selected_member']);
        $allCards = $memberMode ? \App\Services\Financial\Funds\RoscaFundStatementService::memberSummaryCards() : \App\Services\Financial\Funds\RoscaFundStatementService::summaryCards();
        $visibleCards = $memberMode
            ? \App\Services\Financial\Funds\RoscaFundStatementService::visibleMemberCards($member_summary_cards ?? [], $statement['filters']['date_from'], $statement['filters']['date_to'])
            : $summary_cards;
        $membersColsDefs = \App\Services\Financial\Funds\RoscaFundStatementService::membersColumns();
        $paymentsColsDefs = \App\Services\Financial\Funds\RoscaFundStatementService::paymentsColumns();
    @endphp

    <div class="rf-card">
        <div class="rf-title">{{ __('funds.rosca_statement.title') }}</div>
        <div class="rf-subtitle">{{ __('funds.rosca_statement.subtitle') }}</div>

        <div class="rf-filter-grid">
            <div wire:key="rosca-fund-filter">
                <x-filter-select
                    :label="__('funds.rosca_statement.fields.fund')"
                    :placeholder="'—'"
                    :options="$this->fundOptions"
                    wire:model.live="fund_id"
                />
            </div>

            <div wire:key="rosca-member-filter-{{ $fund_id ?? 'none' }}">
                <x-filter-select
                    :label="__('funds.rosca_statement.fields.member')"
                    :placeholder="__('funds.print.all_members')"
                    :options="$this->memberOptions"
                    wire:model.live="member_id"
                />
            </div>

            <div>
                <label class="rf-label">{{ __('funds.rosca_statement.fields.date_from') }}</label>
                <input type="date" wire:model.live="date_from" class="rf-input" />
            </div>

            <div>
                <label class="rf-label">{{ __('funds.rosca_statement.fields.date_to') }}</label>
                <input type="date" wire:model.live="date_to" class="rf-input" />
            </div>

            <div>
                <label class="rf-label">{{ __('funds.rosca_statement.fields.filter_type') }}</label>
                <select wire:model.live="filter_type" class="rf-input">
                    @foreach (\App\Services\Financial\Funds\RoscaFundStatementService::filterTypes() as $k => $v)
                        <option value="{{ $k }}">{{ $v }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="rf-label">{{ __('funds.rosca_statement.fields.payment_status') }}</label>
                <select wire:model.live="payment_status" class="rf-input">
                    <option value="">—</option>
                    @foreach (\App\Services\Financial\Funds\FundFilterOptions::paymentStatuses() as $k => $v)
                        <option value="{{ $k }}">{{ $v }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="rf-label">{{ __('funds.rosca_statement.fields.payout_status') }}</label>
                <select wire:model.live="payout_status" class="rf-input">
                    <option value="">—</option>
                    @foreach (\App\Services\Financial\Funds\FundFilterOptions::payoutStatuses() as $k => $v)
                        <option value="{{ $k }}">{{ $v }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        @if ($statement && $statement['filters']['date_error'])
            <div class="rf-diag" style="margin-top: .75rem; margin-bottom: 0;">
                {{ $statement['filters']['date_error'] }}
            </div>
        @endif

        @if ($statement)
            <div class="rf-actions">
                <a href="{{ $this->getStatementPdfUrl(false) }}" target="_blank" class="rf-btn rf-btn-primary">
                    {{ __('funds.print.print_statement') }}
                </a>
                <a href="{{ $this->getStatementPdfUrl(true) }}" class="rf-btn rf-btn-success">
                    {{ __('funds.print.download_statement_pdf') }}
                </a>
                <a href="{{ $this->getStatementPdfUrl(false, 'members') }}" target="_blank" class="rf-btn rf-btn-blue">
                    {{ __('funds.print.print_members') }}
                </a>
                <a href="{{ $this->getStatementPdfUrl(true, 'members') }}" class="rf-btn rf-btn-gray">
                    {{ __('funds.print.download_members_pdf') }}
                </a>
                <a href="{{ route('rosca-funds.vouchers.pdf', ['fund' => $this->fund_id, 'member_id' => $this->member_id, 'date_from' => $this->date_from, 'date_to' => $this->date_to, 'payment_status' => $this->payment_status]) }}" target="_blank" class="rf-btn rf-btn-blue">
                    {{ __('funds.print.print_vouchers') }}
                </a>
                <a href="{{ route('rosca-funds.vouchers.pdf', ['fund' => $this->fund_id, 'member_id' => $this->member_id, 'date_from' => $this->date_from, 'date_to' => $this->date_to, 'payment_status' => $this->payment_status, 'download' => 1]) }}" class="rf-btn rf-btn-gray">
                    {{ __('funds.print.download_vouchers_pdf') }}
                </a>
                <button type="button" wire:click="resetFilters" class="rf-btn rf-btn-gray">
                    {{ __('funds.rosca_statement.customize.reset_filters') }}
                </button>
            </div>
        @endif

        <details class="rf-details">
            <summary>{{ __('funds.rosca_statement.customize.title') }}</summary>
            <div style="padding: 1rem;">
                <div style="display: flex; flex-wrap: wrap; gap: .4rem; align-items: center; margin-bottom: 1rem;">
                    <span style="font-size: .78rem; font-weight: 700;">{{ __('funds.rosca_statement.customize.presets_label') }}</span>
                    @foreach ($presets as $pKey => $pDef)
                        <button type="button" wire:click="applyPreset('{{ $pKey }}')" class="rf-preset-btn {{ $preset === $pKey ? 'is-active' : '' }}">
                            {{ $pDef['label'] }}
                        </button>
                    @endforeach
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: .85rem;">
                    <div>
                        <div style="display:flex; justify-content:space-between; margin-bottom:.4rem; font-size:.78rem; font-weight:800;">
                            <span>{{ __('funds.rosca_statement.customize.cards_group') }}</span>
                            <span>
                                <button type="button" wire:click="selectAllGroup('cards')" class="rf-sort-btn">{{ __('funds.rosca_statement.customize.select_all') }}</button> /
                                <button type="button" wire:click="clearGroup('cards')" class="rf-sort-btn">{{ __('funds.rosca_statement.customize.clear_all') }}</button>
                            </span>
                        </div>
                        @foreach ($allCards as $cKey => $cDef)
                            <label style="display:flex; gap:.4rem; font-size:.76rem; margin-bottom:.25rem;">
                                <input type="checkbox" wire:key="rosca-card-{{ $memberMode ? 'member' : 'fund' }}-{{ $cKey }}" wire:model.live="{{ $memberMode ? 'member_summary_cards' : 'summary_cards' }}" value="{{ $cKey }}" />
                                <span>{{ $cDef['label'] }}</span>
                            </label>
                        @endforeach
                    </div>

                    <div>
                        <div style="display:flex; justify-content:space-between; margin-bottom:.4rem; font-size:.78rem; font-weight:800;">
                            <span>{{ __('funds.rosca_statement.customize.members_group') }}</span>
                            <span>
                                <button type="button" wire:click="selectAllGroup('members')" class="rf-sort-btn">{{ __('funds.rosca_statement.customize.select_all') }}</button> /
                                <button type="button" wire:click="clearGroup('members')" class="rf-sort-btn">{{ __('funds.rosca_statement.customize.clear_all') }}</button>
                            </span>
                        </div>
                        @foreach ($membersColsDefs as $cKey => $cDef)
                            <label style="display:flex; gap:.4rem; font-size:.76rem; margin-bottom:.25rem;">
                                <input type="checkbox" wire:model.live="members_columns" value="{{ $cKey }}" />
                                <span>{{ $cDef['label'] }}</span>
                            </label>
                        @endforeach
                    </div>

                    <div>
                        <div style="display:flex; justify-content:space-between; margin-bottom:.4rem; font-size:.78rem; font-weight:800;">
                            <span>{{ __('funds.rosca_statement.customize.payments_group') }}</span>
                            <span>
                                <button type="button" wire:click="selectAllGroup('payments')" class="rf-sort-btn">{{ __('funds.rosca_statement.customize.select_all') }}</button> /
                                <button type="button" wire:click="clearGroup('payments')" class="rf-sort-btn">{{ __('funds.rosca_statement.customize.clear_all') }}</button>
                            </span>
                        </div>
                        @foreach ($paymentsColsDefs as $cKey => $cDef)
                            <label style="display:flex; gap:.4rem; font-size:.76rem; margin-bottom:.25rem;">
                                <input type="checkbox" wire:model.live="payments_columns" value="{{ $cKey }}" />
                                <span>{{ $cDef['label'] }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>
            </div>
        </details>
    </div>

    @if (! $statement)
        <div class="rf-card" style="text-align: center; color: #64748b;">
            {{ __('funds.rosca_statement.select_fund_prompt') }}
        </div>
    @else
        @unless ($memberMode)
        <div class="rf-info">
            <strong>{{ __('funds.rosca_statement.sections.payout_notice_title') }}:</strong>
            @if (! ($statement['summary']['is_balance_reliable'] ?? true))
                {{ __('funds.rosca_statement.sections.payout_notice_unsettled', ['count' => $statement['summary']['unsettled_legacy_payouts_count'] ?? 0]) }}
            @else
                {{ __('funds.rosca_statement.sections.payout_notice_settled') }}
            @endif
        </div>
        @endunless

        @if (! empty($statement['diagnostics']))
            <div class="rf-diag">
                <strong>{{ __('funds.rosca_statement.sections.diagnostics') }}:</strong>
                <ul style="margin: .35rem 0 0 0; padding-inline-start: 1.25rem; list-style: disc;">
                    @foreach ($statement['diagnostics'] as $msg)
                        <li>{{ $msg }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (! empty($visibleCards))
            @php
                $sarLabel = __('funds.print.sar');
                $cardStyles = [
                    'installment_type' => ['tone' => 'indigo', 'icon' => 'layers'],
                    'total_pool_amount' => ['tone' => 'navy', 'icon' => 'wallet'],
                    'total_obligations' => ['tone' => 'indigo', 'icon' => 'coins'],
                    'installments_count' => ['tone' => 'slate', 'icon' => 'layers'],
                    'monthly_installment' => ['tone' => 'sky', 'icon' => 'coins'],
                    'members_count' => ['tone' => 'indigo', 'icon' => 'users'],
                    'start_date' => ['tone' => 'slate', 'icon' => 'calendar'],
                    'end_date' => ['tone' => 'slate', 'icon' => 'calendar-check'],
                    'total_collected' => ['tone' => 'emerald', 'icon' => 'check-circle'],
                    'total_disbursed' => ['tone' => 'violet', 'icon' => 'wallet'],
                    'available_balance' => ['tone' => ($statement['summary']['available_balance'] ?? 0) < 0 ? 'amber' : 'teal', 'icon' => 'wallet'],
                    'total_remaining' => ['tone' => 'amber', 'icon' => 'clock'],
                    'period_collected' => ['tone' => 'teal', 'icon' => 'trending'],
                    'payouts_received' => ['tone' => 'violet', 'icon' => 'badge-check'],
                    'member_installments_count' => ['tone' => 'slate', 'icon' => 'layers'],
                    'member_paid_installments' => ['tone' => 'emerald', 'icon' => 'check-circle'],
                    'member_remaining_installments' => ['tone' => 'amber', 'icon' => 'clock'],
                    'member_monthly_installment' => ['tone' => 'sky', 'icon' => 'coins'],
                    'member_total_obligation' => ['tone' => 'indigo', 'icon' => 'coins'],
                    'member_total_paid' => ['tone' => 'emerald', 'icon' => 'check-circle'],
                    'member_remaining' => ['tone' => 'amber', 'icon' => 'clock'],
                    'member_overpayment' => ['tone' => 'teal', 'icon' => 'wallet'],
                    'member_payout_status' => ['tone' => 'violet', 'icon' => 'badge-check'],
                    'member_payout_amount' => ['tone' => 'navy', 'icon' => 'wallet'],
                ];
            @endphp
            <div class="rf-stats-grid {{ $memberMode ? 'rf-stats-grid--member' : '' }}">
                @foreach ($visibleCards as $cKey)
                    @if (isset($allCards[$cKey]))
                        @php
                            $def = $allCards[$cKey];
                            $val = $statement['summary'][$cKey] ?? ($def['format'] === 'nullable_money' ? null : 0);
                            $meta = $cardStyles[$cKey] ?? ['tone' => 'navy', 'icon' => 'wallet'];
                            $unitText = null;
                            if ($def['format'] === 'nullable_money' && $val === null) {
                                $valueText = '—';
                            } elseif (in_array($def['format'], ['money', 'nullable_money'], true)) {
                                $valueText = number_format((float) $val, 2);
                                $unitText = $sarLabel;
                            } elseif ($def['format'] === 'int') {
                                $valueText = number_format((int) $val);
                            } else {
                                $rawText = (string) $val;
                                $suffix = ' '.$sarLabel;
                                if ($sarLabel !== '' && str_ends_with($rawText, $suffix)) {
                                    $valueText = substr($rawText, 0, -strlen($suffix));
                                    $unitText = $sarLabel;
                                } else {
                                    $valueText = $rawText;
                                }
                            }
                            $isCompact = str_contains($valueText, '/') && strlen($valueText) > 10;
                            $isDate = in_array($cKey, ['start_date', 'end_date'], true);
                        @endphp
                        <div class="rf-stat rf-stat--{{ $meta['tone'] }}">
                            <div class="rf-stat-head">
                                <div class="rf-stat-label">{{ $def['label'] }}</div>
                                <span class="rf-stat-icon" aria-hidden="true">
                                    @switch($meta['icon'])
                                        @case('wallet')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12a2.25 2.25 0 0 0-2.25-2.25H15a3 3 0 1 1-6 0H5.25A2.25 2.25 0 0 0 3 12m18 0v6a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 18v-6m18 0V9M3 12V9m18 0a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 9m18 0V6a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 6v3" /></svg>
                                            @break
                                        @case('layers')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.429 9.75 2.25 12l4.179 2.25m0-4.5 5.571 3 5.571-3m-11.142 0L2.25 7.5 12 2.25l9.75 5.25-4.179 2.25m0 0L21.75 12l-4.179 2.25m0 0 4.179 2.25L12 21.75 2.25 16.5l4.179-2.25m11.142 0-5.571 3-5.571-3" /></svg>
                                            @break
                                        @case('coins')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z" /></svg>
                                            @break
                                        @case('users')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" /></svg>
                                            @break
                                        @case('calendar')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5" /></svg>
                                            @break
                                        @case('calendar-check')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5m-9-3.75 1.5 1.5 3-3" /></svg>
                                            @break
                                        @case('check-circle')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                                            @break
                                        @case('clock')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                                            @break
                                        @case('trending')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18 9 11.25l4.306 4.306a11.95 11.95 0 0 1 5.814-5.518l2.74-1.22m0 0-5.94-2.281m5.94 2.28-2.28 5.941" /></svg>
                                            @break
                                        @default
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12c0 1.268-.63 2.39-1.593 3.068a3.745 3.745 0 0 1-1.043 3.296 3.745 3.745 0 0 1-3.296 1.043A3.745 3.745 0 0 1 12 21c-1.268 0-2.39-.63-3.068-1.593a3.746 3.746 0 0 1-3.296-1.043 3.745 3.745 0 0 1-1.043-3.296A3.745 3.745 0 0 1 3 12c0-1.268.63-2.39 1.593-3.068a3.745 3.745 0 0 1 1.043-3.296 3.746 3.746 0 0 1 3.296-1.043A3.746 3.746 0 0 1 12 3c1.268 0 2.39.63 3.068 1.593a3.746 3.746 0 0 1 3.296 1.043 3.746 3.746 0 0 1 1.043 3.296A3.745 3.745 0 0 1 21 12Z" /></svg>
                                    @endswitch
                                </span>
                            </div>
                            <div class="rf-stat-val-wrap">
                                <span class="rf-stat-val {{ $isCompact || $cKey === 'member_payout_status' ? 'is-compact' : '' }} {{ $isDate ? 'is-ltr' : '' }}">{{ $valueText }}</span>
                                @if ($unitText)
                                    <span class="rf-stat-unit">{{ $unitText }}</span>
                                @endif
                            </div>
                            @if ($cKey === 'available_balance' && ! ($statement['summary']['is_balance_reliable'] ?? true))
                                <div style="font-size: .72rem; font-weight: 700; color: #b45309;">{{ __('funds.rosca_statement.labels.balance_unreliable') }}</div>
                            @endif
                        </div>
                    @endif
                @endforeach
            </div>
            @if ($memberMode && in_array('member_total_paid', $visibleCards, true))
                <div style="margin-bottom: 1.25rem;">
                    <label for="rosca-member-progress">{{ __('funds.rosca_statement.cards.member_payment_progress') }}: {{ number_format($statement['summary']['member_payment_progress'], 1) }}%</label>
                    <progress id="rosca-member-progress" value="{{ $statement['summary']['member_payment_progress'] }}" max="100" style="width:100%; accent-color:#15803d;"></progress>
                </div>
            @endif
        @endif

        @php
            $showMembers = in_array($filter_type, ['all', 'members'], true) && count($members_columns) > 0;
            $showPayments = in_array($filter_type, ['all', 'payments'], true) && count($payments_columns) > 0;
        @endphp

        @if ($showMembers)
            @php
                $mRows = $statement['members'];
                $mSlice = $mRows->forPage($membersPage, $perPage);
                $mLastPage = max(1, (int) ceil($mRows->count() / $perPage));
            @endphp
            <div class="rf-card">
                <div class="rf-section-head">
                    <div class="rf-section-title">{{ __('funds.rosca_statement.sections.members') }} ({{ $mRows->count() }})</div>
                    <div style="display:flex; gap:.4rem;">
                        <a href="{{ $this->getStatementPdfUrl(false, 'members') }}" target="_blank" class="rf-btn rf-btn-gray">{{ __('funds.print.print_pdf') }}</a>
                        <a href="{{ $this->getStatementPdfUrl(true, 'members') }}" class="rf-btn rf-btn-gray">{{ __('funds.print.download_pdf') }}</a>
                    </div>
                </div>
                <div class="rf-table-wrap">
                    <table class="rf-table">
                        <thead>
                            <tr>
                                <th>{{ __('funds.rosca_statement.cols.index') }}</th>
                                @foreach ($members_columns as $col)
                                    @if (isset($membersColsDefs[$col]))
                                        <th>
                                            @if ($membersColsDefs[$col]['sortable'])
                                                <button type="button" wire:click="sortTable('members', '{{ $col }}')" class="rf-sort-btn">
                                                    {{ $membersColsDefs[$col]['label'] }}
                                                    @if ($membersSort === $col.':asc') ▲ @elseif ($membersSort === $col.':desc') ▼ @endif
                                                </button>
                                            @else
                                                {{ $membersColsDefs[$col]['label'] }}
                                            @endif
                                        </th>
                                    @endif
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($mSlice as $row)
                                <tr>
                                    <td>{{ (($membersPage - 1) * $perPage) + $loop->iteration }}</td>
                                    @foreach ($members_columns as $col)
                                        @if (isset($membersColsDefs[$col]))
                                            <td>
                                                @if (in_array($col, ['monthly_installment', 'total_final_amount', 'paid_amount', 'remaining_amount'], true))
                                                    {{ number_format((float) $row[$col], 2) }}
                                                @elseif ($col === 'payout_amount')
                                                    {{ $row['payout_amount_display'] }}
                                                @elseif ($col === 'has_received_payout')
                                                    {{ $row['has_received_payout_label'] }}
                                                @elseif ($col === 'status')
                                                    {{ $row['status_label'] }}
                                                @else
                                                    {{ $row[$col] }}
                                                @endif
                                            </td>
                                        @endif
                                    @endforeach
                                </tr>
                            @empty
                                <tr><td colspan="{{ count($members_columns) + 1 }}" style="text-align:center;">{{ __('funds.print.no_records') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($mLastPage > 1)
                    <div class="rf-pager">
                        <span>{{ $membersPage }} / {{ $mLastPage }}</span>
                        <div style="display:flex; gap:.4rem;">
                            <button type="button" class="rf-btn rf-btn-gray" wire:click="$set('membersPage', {{ max(1, $membersPage - 1) }})" @disabled($membersPage <= 1)>‹</button>
                            <button type="button" class="rf-btn rf-btn-gray" wire:click="$set('membersPage', {{ min($mLastPage, $membersPage + 1) }})" @disabled($membersPage >= $mLastPage)>›</button>
                        </div>
                    </div>
                @endif
            </div>
        @endif

        @if ($showPayments)
            @php
                $pSlice = $statement['payments'];
                $pTotal = $statement['totals']['payments'] ?? $pSlice->count();
                $pLastPage = max(1, (int) ceil($pTotal / $perPage));
            @endphp
            <div class="rf-card">
                <div class="rf-section-head">
                    <div class="rf-section-title">{{ __('funds.rosca_statement.sections.payments') }} ({{ $pTotal }})</div>
                    <div style="display:flex; gap:.4rem;">
                        <a href="{{ $this->getStatementPdfUrl(false, 'payments') }}" target="_blank" class="rf-btn rf-btn-gray">{{ __('funds.print.print_pdf') }}</a>
                        <a href="{{ $this->getStatementPdfUrl(true, 'payments') }}" class="rf-btn rf-btn-gray">{{ __('funds.print.download_pdf') }}</a>
                    </div>
                </div>
                <div class="rf-table-wrap">
                    <table class="rf-table">
                        <thead>
                            <tr>
                                <th>{{ __('funds.rosca_statement.cols.index') }}</th>
                                @foreach ($payments_columns as $col)
                                    @if (isset($paymentsColsDefs[$col]))
                                        <th>
                                            @if ($paymentsColsDefs[$col]['sortable'])
                                                <button type="button" wire:click="sortTable('payments', '{{ $col }}')" class="rf-sort-btn">
                                                    {{ $paymentsColsDefs[$col]['label'] }}
                                                    @if ($paymentsSort === $col.':asc') ▲ @elseif ($paymentsSort === $col.':desc') ▼ @endif
                                                </button>
                                            @else
                                                {{ $paymentsColsDefs[$col]['label'] }}
                                            @endif
                                        </th>
                                    @endif
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($pSlice as $row)
                                <tr>
                                    <td>{{ (($paymentsPage - 1) * $perPage) + $loop->iteration }}</td>
                                    @foreach ($payments_columns as $col)
                                        @if (isset($paymentsColsDefs[$col]))
                                            <td>
                                                @if (in_array($col, ['scheduled_amount', 'paid_amount'], true))
                                                    {{ number_format((float) $row[$col], 2) }}
                                                @elseif ($col === 'payment_status')
                                                    {{ $row['payment_status_label'] }}
                                                @elseif ($col === 'is_bond_closed')
                                                    {{ $row['is_bond_closed_label'] }}
                                                @else
                                                    {{ $row[$col] }}
                                                @endif
                                            </td>
                                        @endif
                                    @endforeach
                                </tr>
                            @empty
                                <tr><td colspan="{{ count($payments_columns) + 1 }}" style="text-align:center;">{{ __('funds.print.no_records') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($pLastPage > 1)
                    <div class="rf-pager">
                        <span>{{ $paymentsPage }} / {{ $pLastPage }}</span>
                        <div style="display:flex; gap:.4rem;">
                            <button type="button" class="rf-btn rf-btn-gray" wire:click="$set('paymentsPage', {{ max(1, $paymentsPage - 1) }})" @disabled($paymentsPage <= 1)>‹</button>
                            <button type="button" class="rf-btn rf-btn-gray" wire:click="$set('paymentsPage', {{ min($pLastPage, $paymentsPage + 1) }})" @disabled($paymentsPage >= $pLastPage)>›</button>
                        </div>
                    </div>
                @endif
            </div>
        @endif
    @endif
</x-filament-panels::page>
