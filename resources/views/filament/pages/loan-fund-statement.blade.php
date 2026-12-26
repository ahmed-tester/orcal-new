<x-filament-panels::page>
    <style>
        .sf-card { background: #fff; border: 1px solid #e2e8f0; border-radius: .875rem; padding: 1.25rem; box-shadow: 0 1px 3px rgba(0,0,0,.05); margin-bottom: 1.25rem; }
        .dark .sf-card { background: #1e293b; border-color: #334155; }
        .sf-title { font-size: 1.2rem; font-weight: 800; color: #082c50; margin-bottom: .25rem; }
        .dark .sf-title { color: #f8fafc; }
        .sf-subtitle { font-size: .85rem; color: #64748b; margin-bottom: 1rem; }
        .sf-filter-grid { display: grid; grid-template-columns: 1fr; gap: .95rem; }
        @media (min-width: 640px) and (max-width: 1023px) {
            .sf-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (min-width: 1024px) {
            .sf-filter-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        }
        .sf-label { font-size: .84rem; font-weight: 700; color: #1e293b; margin-bottom: .38rem; display: block; }
        .dark .sf-label { color: #e2e8f0; }
        .sf-input { width: 100%; min-height: 42px; padding: .6rem .85rem; border-radius: .6rem; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: .9rem; transition: border-color .15s ease, box-shadow .15s ease; }
        .sf-input:focus { outline: none; border-color: #082c50; box-shadow: 0 0 0 3px rgba(8,44,80,.1); }
        .dark .sf-input { background: #0f172a; border-color: #334155; color: #f8fafc; }
        .dark .sf-input:focus { border-color: #38bdf8; box-shadow: 0 0 0 3px rgba(56,189,248,.15); }
        .sf-actions { display: flex; flex-wrap: wrap; gap: .65rem; margin-top: 1.15rem; align-items: stretch; }
        .sf-btn { display: inline-flex; align-items: center; justify-content: center; gap: .4rem; padding: .48rem .95rem; border-radius: .55rem; font-size: .82rem; font-weight: 700; text-decoration: none; border: none; cursor: pointer; transition: filter .15s ease, transform .12s ease; }
        .sf-btn:hover { filter: brightness(1.06); transform: translateY(-1px); }
        .sf-actions .sf-btn { flex: 1 1 auto; min-height: 42px; padding: .65rem 1rem; font-size: .86rem; text-align: center; white-space: nowrap; }
        .sf-btn-primary { background: #082c50; color: #fff; }
        .sf-btn-success { background: #15803d; color: #fff; }
        .sf-btn-blue { background: #1d4ed8; color: #fff; }
        .sf-btn-gray { background: #e2e8f0; color: #1e293b; }
        .dark .sf-btn-gray { background: #334155; color: #f8fafc; }
        .sf-stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(225px, 1fr)); gap: .9rem; margin-bottom: 1.25rem; }
        .sf-stat { position: relative; display: flex; flex-direction: column; justify-content: space-between; gap: .65rem; min-height: 112px; background: #fff; border: 1px solid #e2e8f0; border-top: 3px solid var(--stat-accent, #082c50); border-radius: .875rem; padding: .95rem 1.05rem; box-shadow: 0 1px 2px rgba(15,23,42,.04), 0 4px 12px rgba(15,23,42,.03); transition: transform .15s ease, box-shadow .15s ease, border-color .15s ease; }
        .sf-stat:hover { transform: translateY(-2px); box-shadow: 0 6px 18px rgba(15,23,42,.07); }
        .dark .sf-stat { background: #1e293b; border-color: #334155; border-top-color: var(--stat-accent-dark, var(--stat-accent, #38bdf8)); box-shadow: 0 2px 8px rgba(0,0,0,.22); }
        .sf-stat-head { display: flex; align-items: flex-start; justify-content: space-between; gap: .6rem; }
        .sf-stat-label { font-size: .78rem; font-weight: 700; line-height: 1.4; color: #64748b; }
        .dark .sf-stat-label { color: #94a3b8; }
        .sf-stat-icon { flex-shrink: 0; width: 2.1rem; height: 2.1rem; border-radius: .6rem; display: inline-flex; align-items: center; justify-content: center; background: var(--stat-bg, rgba(8,44,80,.08)); color: var(--stat-accent, #082c50); }
        .dark .sf-stat-icon { background: var(--stat-bg-dark, rgba(56,189,248,.14)); color: var(--stat-accent-dark, var(--stat-accent, #38bdf8)); }
        .sf-stat-icon svg { width: 1.15rem; height: 1.15rem; }
        .sf-stat-body { display: flex; flex-direction: column; gap: .25rem; min-width: 0; }
        .sf-stat-val-wrap { display: flex; align-items: baseline; gap: .32rem; flex-wrap: nowrap; min-width: 0; }
        .sf-stat-val { font-size: 1.25rem; font-weight: 800; line-height: 1.2; color: #0f172a; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .dark .sf-stat-val { color: #f8fafc; }
        .sf-stat-unit { font-size: .76rem; font-weight: 700; color: #64748b; white-space: nowrap; flex-shrink: 0; }
        .dark .sf-stat-unit { color: #94a3b8; }
        .sf-stat-sub { font-size: .72rem; line-height: 1.35; color: #64748b; }
        .dark .sf-stat-sub { color: #94a3b8; }
        .sf-stat--navy { --stat-accent: #082c50; --stat-bg: rgba(8,44,80,.08); --stat-accent-dark: #60a5fa; --stat-bg-dark: rgba(96,165,250,.14); }
        .sf-stat--sky { --stat-accent: #0284c7; --stat-bg: rgba(2,132,199,.1); --stat-accent-dark: #38bdf8; --stat-bg-dark: rgba(56,189,248,.14); }
        .sf-stat--emerald { --stat-accent: #15803d; --stat-bg: rgba(21,128,61,.1); --stat-accent-dark: #4ade80; --stat-bg-dark: rgba(74,222,128,.14); }
        .sf-stat--emerald .sf-stat-val { color: #166534; }
        .dark .sf-stat--emerald .sf-stat-val { color: #4ade80; }
        .sf-stat--teal { --stat-accent: #0d9488; --stat-bg: rgba(13,148,136,.1); --stat-accent-dark: #2dd4bf; --stat-bg-dark: rgba(45,212,191,.14); }
        .sf-stat--teal .sf-stat-val { color: #115e59; }
        .dark .sf-stat--teal .sf-stat-val { color: #2dd4bf; }
        .sf-stat--amber { --stat-accent: #d97706; --stat-bg: rgba(217,119,6,.11); --stat-accent-dark: #fbbf24; --stat-bg-dark: rgba(251,191,36,.14); }
        .sf-stat--amber .sf-stat-val { color: #b45309; }
        .dark .sf-stat--amber .sf-stat-val { color: #fbbf24; }
        .sf-stat--rose { --stat-accent: #dc2626; --stat-bg: rgba(220,38,38,.1); --stat-accent-dark: #f87171; --stat-bg-dark: rgba(248,113,113,.14); }
        .sf-stat--rose .sf-stat-val { color: #b91c1c; }
        .dark .sf-stat--rose .sf-stat-val { color: #f87171; }
        .sf-stat--indigo { --stat-accent: #4f46e5; --stat-bg: rgba(79,70,229,.1); --stat-accent-dark: #818cf8; --stat-bg-dark: rgba(129,140,248,.14); }
        .sf-stat--slate { --stat-accent: #475569; --stat-bg: rgba(71,85,105,.09); --stat-accent-dark: #94a3b8; --stat-bg-dark: rgba(148,163,184,.14); }
        .sf-table-wrap { overflow-x: auto; border: 1px solid #e2e8f0; border-radius: .75rem; }
        .dark .sf-table-wrap { border-color: #334155; }
        table.sf-table { width: 100%; border-collapse: collapse; font-size: .8rem; }
        table.sf-table th { background: #f8fafc; color: #0f172a; border-bottom: 1px solid #cbd5e1; padding: .6rem .55rem; font-weight: 800; text-align: start; white-space: nowrap; }
        .dark table.sf-table th { background: #0f172a; color: #e2e8f0; border-bottom-color: #334155; }
        table.sf-table td { border-bottom: 1px solid #e2e8f0; padding: .55rem; color: #1e293b; }
        .dark table.sf-table td { border-bottom-color: #334155; color: #e2e8f0; }
        .sf-sort-btn { background: transparent; border: none; color: inherit; font-weight: 800; cursor: pointer; display: inline-flex; align-items: center; gap: .25rem; padding: 0; }
        .sf-section-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: .5rem; margin-bottom: .75rem; }
        .sf-section-title { font-size: 1rem; font-weight: 800; color: #082c50; }
        .dark .sf-section-title { color: #f8fafc; }
        .sf-diag { background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; border-radius: .75rem; padding: .85rem 1rem; margin-bottom: 1.25rem; font-size: .82rem; }
        .dark .sf-diag { background: rgba(146,64,14,.2); border-color: #b45309; color: #fde68a; }
        .sf-details { border: 1px solid #e2e8f0; border-radius: .75rem; margin-top: 1rem; overflow: hidden; }
        .dark .sf-details { border-color: #334155; }
        .sf-details > summary { cursor: pointer; padding: .7rem 1rem; font-weight: 800; font-size: .85rem; background: #f8fafc; color: #082c50; }
        .dark .sf-details > summary { background: #0f172a; color: #f8fafc; }
        .sf-preset-btn { padding: .35rem .75rem; border-radius: 999px; border: 1px solid #cbd5e1; background: #fff; font-size: .75rem; font-weight: 700; cursor: pointer; }
        .sf-preset-btn.is-active { background: #082c50; color: #fff; border-color: #082c50; }
        .sf-pager { display: flex; justify-content: space-between; align-items: center; padding: .6rem .75rem; font-size: .78rem; color: #64748b; }
    </style>

    @php
        $statement = $this->statementData;
        $presets = \App\Services\Financial\Funds\LoanFundStatementService::presets();
        $allCards = \App\Services\Financial\Funds\LoanFundStatementService::summaryCards();
        $membersColsDefs = \App\Services\Financial\Funds\LoanFundStatementService::membersColumns();
        $subsColsDefs = \App\Services\Financial\Funds\LoanFundStatementService::subscriptionsColumns();
        $loansColsDefs = \App\Services\Financial\Funds\LoanFundStatementService::loansColumns();
        $loanPaysColsDefs = \App\Services\Financial\Funds\LoanFundStatementService::loanPaymentsColumns();
        $overdueColsDefs = \App\Services\Financial\Funds\LoanFundStatementService::overdueColumns();
    @endphp

    <div class="sf-card">
        <div class="sf-title">{{ __('funds.loan_statement.title') }}</div>
        <div class="sf-subtitle">{{ __('funds.loan_statement.subtitle') }}</div>

        <div class="sf-filter-grid">
            <div>
                <label class="sf-label">{{ __('funds.loan_statement.fields.fund') }}</label>
                <select wire:model.live="fund_id" class="sf-input">
                    <option value="">—</option>
                    @foreach ($this->fundOptions as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="sf-label">{{ __('funds.loan_statement.fields.member') }}</label>
                <select wire:model.live="member_id" class="sf-input">
                    <option value="">{{ __('funds.print.all_members') }}</option>
                    @foreach ($this->memberOptions as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="sf-label">{{ __('funds.loan_statement.fields.date_from') }}</label>
                <input type="date" wire:model.live="date_from" class="sf-input" />
            </div>

            <div>
                <label class="sf-label">{{ __('funds.loan_statement.fields.date_to') }}</label>
                <input type="date" wire:model.live="date_to" class="sf-input" />
            </div>

            <div>
                <label class="sf-label">{{ __('funds.loan_statement.fields.filter_type') }}</label>
                <select wire:model.live="filter_type" class="sf-input">
                    @foreach (\App\Services\Financial\Funds\LoanFundStatementService::filterTypes() as $k => $v)
                        <option value="{{ $k }}">{{ $v }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="sf-label">{{ __('funds.loan_statement.fields.payment_status') }}</label>
                <select wire:model.live="payment_status" class="sf-input">
                    <option value="">—</option>
                    @foreach (\App\Services\Financial\Funds\FundFilterOptions::paymentStatuses() as $k => $v)
                        <option value="{{ $k }}">{{ $v }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="sf-label">{{ __('funds.loan_statement.fields.loan_status') }}</label>
                <select wire:model.live="loan_status" class="sf-input">
                    <option value="">—</option>
                    @foreach (\App\Services\Financial\Funds\FundFilterOptions::loanStatuses() as $k => $v)
                        <option value="{{ $k }}">{{ $v }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="sf-label">{{ __('funds.loan_statement.fields.closure_status') }}</label>
                <select wire:model.live="closure_status" class="sf-input">
                    <option value="">-</option>
                    @foreach (\App\Services\Financial\Funds\FundFilterOptions::closureStatuses() as $k => $v)
                        <option value="{{ $k }}">{{ $v }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        @if ($statement && $statement['filters']['date_error'])
            <div class="sf-diag" style="margin-top: .75rem; margin-bottom: 0;">
                {{ $statement['filters']['date_error'] }}
            </div>
        @endif

        @if ($statement)
            <div class="sf-actions">
                <a href="{{ $this->getStatementPdfUrl(false) }}" target="_blank" class="sf-btn sf-btn-primary">
                    {{ __('funds.print.print_statement') }}
                </a>
                <a href="{{ $this->getStatementPdfUrl(true) }}" class="sf-btn sf-btn-success">
                    {{ __('funds.print.download_statement_pdf') }}
                </a>
                <a href="{{ $this->getStatementPdfUrl(false, 'members') }}" target="_blank" class="sf-btn sf-btn-blue">
                    {{ __('funds.print.print_members') }}
                </a>
                <a href="{{ $this->getStatementPdfUrl(true, 'members') }}" class="sf-btn sf-btn-gray">
                    {{ __('funds.print.download_members_pdf') }}
                </a>
                <a href="{{ $this->getVouchersPdfUrl(false) }}" target="_blank" class="sf-btn sf-btn-blue">
                    {{ __('funds.print.print_vouchers') }}
                </a>
                <a href="{{ $this->getVouchersPdfUrl(true) }}" class="sf-btn sf-btn-gray">
                    {{ __('funds.print.download_vouchers_pdf') }}
                </a>
                <button type="button" wire:click="resetFilters" class="sf-btn sf-btn-gray">
                    {{ __('funds.loan_statement.customize.reset_filters') }}
                </button>
            </div>
        @endif

        <details class="sf-details">
            <summary>{{ __('funds.loan_statement.customize.title') }}</summary>
            <div style="padding: 1rem;">
                <div style="display: flex; flex-wrap: wrap; gap: .4rem; align-items: center; margin-bottom: 1rem;">
                    <span style="font-size: .78rem; font-weight: 700;">{{ __('funds.loan_statement.customize.presets_label') }}</span>
                    @foreach ($presets as $pKey => $pDef)
                        <button type="button" wire:click="applyPreset('{{ $pKey }}')" class="sf-preset-btn {{ $preset === $pKey ? 'is-active' : '' }}">
                            {{ $pDef['label'] }}
                        </button>
                    @endforeach
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: .85rem;">
                    <div>
                        <div style="display:flex; justify-content:space-between; margin-bottom:.4rem; font-size:.78rem; font-weight:800;">
                            <span>{{ __('funds.loan_statement.customize.cards_group') }}</span>
                            <span>
                                <button type="button" wire:click="selectAllGroup('cards')" class="sf-sort-btn">{{ __('funds.loan_statement.customize.select_all') }}</button> /
                                <button type="button" wire:click="clearGroup('cards')" class="sf-sort-btn">{{ __('funds.loan_statement.customize.clear_all') }}</button>
                            </span>
                        </div>
                        @foreach ($allCards as $cKey => $cDef)
                            <label style="display:flex; gap:.4rem; font-size:.76rem; margin-bottom:.25rem;">
                                <input type="checkbox" wire:model.live="summary_cards" value="{{ $cKey }}" />
                                <span>{{ $cDef['label'] }}</span>
                            </label>
                        @endforeach
                    </div>

                    <div>
                        <div style="display:flex; justify-content:space-between; margin-bottom:.4rem; font-size:.78rem; font-weight:800;">
                            <span>{{ __('funds.loan_statement.customize.members_group') }}</span>
                            <span>
                                <button type="button" wire:click="selectAllGroup('members')" class="sf-sort-btn">{{ __('funds.loan_statement.customize.select_all') }}</button> /
                                <button type="button" wire:click="clearGroup('members')" class="sf-sort-btn">{{ __('funds.loan_statement.customize.clear_all') }}</button>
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
                            <span>{{ __('funds.loan_statement.customize.overdue_group') }}</span>
                            <span>
                                <button type="button" wire:click="selectAllGroup('overdue')" class="sf-sort-btn">{{ __('funds.loan_statement.customize.select_all') }}</button> /
                                <button type="button" wire:click="clearGroup('overdue')" class="sf-sort-btn">{{ __('funds.loan_statement.customize.clear_all') }}</button>
                            </span>
                        </div>
                        @foreach ($overdueColsDefs as $cKey => $cDef)
                            <label style="display:flex; gap:.4rem; font-size:.76rem; margin-bottom:.25rem;">
                                <input type="checkbox" wire:model.live="overdue_columns" value="{{ $cKey }}" />
                                <span>{{ $cDef['label'] }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>
            </div>
        </details>
    </div>

    @if (! $statement)
        <div class="sf-card" style="text-align: center; color: #64748b;">
            {{ __('funds.loan_statement.select_fund_prompt') }}
        </div>
    @else
        @if (! empty($statement['diagnostics']))
            <div class="sf-diag">
                <strong>{{ __('funds.loan_statement.sections.diagnostics') }}:</strong>
                <ul style="margin: .35rem 0 0 0; padding-inline-start: 1.25rem; list-style: disc;">
                    @foreach ($statement['diagnostics'] as $msg)
                        <li>{{ $msg }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (! empty($summary_cards))
            @php
                $sarLabel = __('funds.print.sar');
                $toneMap = [
                    'navy' => 'navy',
                    'emerald' => 'emerald',
                    'green' => 'emerald',
                    'teal' => 'teal',
                    'cyan' => 'sky',
                    'blue' => 'sky',
                    'amber' => 'amber',
                    'red' => 'rose',
                    'rose' => 'rose',
                    'indigo' => 'indigo',
                    'slate' => 'slate',
                ];
                $iconMap = [
                    'fund_net_balance' => 'wallet',
                    'fund_available_for_lending' => 'coins',
                    'opening_balance' => 'scale',
                    'period_inflows' => 'arrow-down',
                    'period_outflows' => 'arrow-up',
                    'closing_balance' => 'wallet',
                    'subscriptions_collected_count' => 'layers',
                    'cumulative_sub_paid_installments' => 'layers',
                    'subscriptions_collected_amount' => 'check-circle',
                    'loan_payments_collected_count' => 'layers',
                    'cumulative_loan_paid_installments' => 'layers',
                    'loan_payments_collected_amount' => 'check-circle',
                    'loans_disbursed_amount' => 'arrow-up',
                    'loans_count' => 'document',
                    'members_count' => 'users',
                    'overdue_total_count' => 'alert',
                    'overdue_total_amount' => 'alert',
                ];
            @endphp
            <div class="sf-stats-grid">
                @foreach ($summary_cards as $cKey)
                    @if (isset($allCards[$cKey]))
                        @php
                            $def = $allCards[$cKey];
                            $val = $statement['summary'][$cKey] ?? 0;
                            $tone = $toneMap[$def['color'] ?? 'navy'] ?? 'navy';
                            $icon = $iconMap[$cKey] ?? 'wallet';
                            $isMoney = ($def['format'] ?? '') === 'money';
                            $valueText = $isMoney
                                ? number_format((float) $val, 2)
                                : number_format((int) $val);
                            $unitText = $isMoney ? $sarLabel : null;
                        @endphp
                        <div class="sf-stat sf-stat--{{ $tone }}">
                            <div class="sf-stat-head">
                                <div class="sf-stat-label">{{ $def['label'] }}</div>
                                <span class="sf-stat-icon" aria-hidden="true">
                                    @switch($icon)
                                        @case('wallet')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12a2.25 2.25 0 0 0-2.25-2.25H15a3 3 0 1 1-6 0H5.25A2.25 2.25 0 0 0 3 12m18 0v6a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 18v-6m18 0V9M3 12V9m18 0a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 9m18 0V6a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 6v3" /></svg>
                                            @break
                                        @case('coins')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z" /></svg>
                                            @break
                                        @case('scale')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v17.25m0 0c-1.472 0-2.882.265-4.185.75M12 20.25c1.472 0 2.882.265 4.185.75M18.75 4.97A48.416 48.416 0 0 0 12 4.5c-2.291 0-4.545.16-6.75.47m13.5 0c1.01.143 2.01.317 3 .52m-3-.52 2.62 10.726c.122.499-.106 1.028-.589 1.202a5.988 5.988 0 0 1-2.031.352 5.988 5.988 0 0 1-2.031-.352c-.483-.174-.711-.703-.59-1.202L18.75 4.971Zm-16.5.52c.99-.203 1.99-.377 3-.52m0 0 2.62 10.726c.122.499-.106 1.028-.589 1.202a5.989 5.989 0 0 1-2.031.352 5.989 5.989 0 0 1-2.031-.352c-.483-.174-.711-.703-.59-1.202L5.25 4.971Z" /></svg>
                                            @break
                                        @case('arrow-down')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 13.5 12 21m0 0-7.5-7.5M12 21V3" /></svg>
                                            @break
                                        @case('arrow-up')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 10.5 12 3m0 0 7.5 7.5M12 3v18" /></svg>
                                            @break
                                        @case('layers')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.429 9.75 2.25 12l4.179 2.25m0-4.5 5.571 3 5.571-3m-11.142 0L2.25 7.5 12 2.25l9.75 5.25-4.179 2.25m0 0L21.75 12l-4.179 2.25m0 0 4.179 2.25L12 21.75 2.25 16.5l4.179-2.25m11.142 0-5.571 3-5.571-3" /></svg>
                                            @break
                                        @case('check-circle')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                                            @break
                                        @case('document')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" /></svg>
                                            @break
                                        @case('users')
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" /></svg>
                                            @break
                                        @default
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" /></svg>
                                    @endswitch
                                </span>
                            </div>
                            <div class="sf-stat-body">
                                <div class="sf-stat-val-wrap">
                                    <span class="sf-stat-val">{{ $valueText }}</span>
                                    @if ($unitText)
                                        <span class="sf-stat-unit">{{ $unitText }}</span>
                                    @endif
                                </div>
                                @if ($cKey === 'fund_net_balance')
                                    <div class="sf-stat-sub">
                                        {{ __('funds.loan_statement.cards.fund_scope_note') }}
                                        @if ($statement['summary']['fund_has_deficit'])
                                            — <strong style="color:#dc2626;">{{ __('funds.loan_statement.cards.deficit_badge') }}</strong>
                                        @endif
                                    </div>
                                @elseif ($cKey === 'fund_available_for_lending' && ! $statement['summary']['is_target_reached'])
                                    <div class="sf-stat-sub" style="color:#d97706;">{{ __('funds.loan_statement.cards.target_not_reached_badge') }}</div>
                                @elseif ($cKey === 'overdue_total_count')
                                    <div class="sf-stat-sub">
                                        {{ __('funds.loan_statement.cards.overdue_subscriptions') }}: {{ $statement['summary']['overdue_subscriptions_count'] }} |
                                        {{ __('funds.loan_statement.cards.overdue_loans') }}: {{ $statement['summary']['overdue_loans_count'] }}
                                    </div>
                                @elseif ($cKey === 'overdue_total_amount')
                                    <div class="sf-stat-sub">
                                        {{ __('funds.loan_statement.cards.overdue_subscriptions') }}: {{ number_format($statement['summary']['overdue_subscriptions_amount'], 2) }} |
                                        {{ __('funds.loan_statement.cards.overdue_loans') }}: {{ number_format($statement['summary']['overdue_loans_amount'], 2) }}
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
        @endif

        @php
            $showMembers = in_array($filter_type, ['all', 'members'], true) && count($members_columns) > 0;
            $showSubs = in_array($filter_type, ['all', 'subscriptions'], true) && count($subscriptions_columns) > 0;
            $showLoans = in_array($filter_type, ['all', 'loans'], true) && count($loans_columns) > 0;
            $showLoanPays = in_array($filter_type, ['all', 'loan_payments'], true) && count($loan_payments_columns) > 0;
            $showOverdue = in_array($filter_type, ['all', 'overdue'], true) && count($overdue_columns) > 0;
        @endphp

        {{-- 1. Members table --}}
        @if ($showMembers)
            @php
                $mRows = $statement['members'];
                $mSlice = $mRows->forPage($membersPage, $perPage);
                $mLastPage = max(1, (int) ceil($mRows->count() / $perPage));
            @endphp
            <div class="sf-card">
                <div class="sf-section-head">
                    <div class="sf-section-title">{{ __('funds.loan_statement.sections.members') }} ({{ $mRows->count() }})</div>
                    <div style="display:flex; gap:.4rem;">
                        <a href="{{ $this->getStatementPdfUrl(false, 'members') }}" target="_blank" class="sf-btn sf-btn-gray">{{ __('funds.print.print_pdf') }}</a>
                        <a href="{{ $this->getStatementPdfUrl(true, 'members') }}" class="sf-btn sf-btn-gray">{{ __('funds.print.download_pdf') }}</a>
                    </div>
                </div>
                <div class="sf-table-wrap">
                    <table class="sf-table">
                        <thead>
                            <tr>
                                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                                @foreach ($members_columns as $col)
                                    @if (isset($membersColsDefs[$col]))
                                        <th>
                                            @if ($membersColsDefs[$col]['sortable'])
                                                <button type="button" wire:click="sortTable('members', '{{ $col }}')" class="sf-sort-btn">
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
                            @forelse ($mSlice as $idx => $row)
                                <tr>
                                    <td>{{ (($membersPage - 1) * $perPage) + $loop->iteration }}</td>
                                    @foreach ($members_columns as $col)
                                        @if (isset($membersColsDefs[$col]))
                                            <td>
                                                @if (in_array($col, ['monthly_installment', 'subscriptions_paid', 'subscriptions_remaining', 'loans_total', 'loans_paid', 'loans_remaining', 'overdue_amount'], true))
                                                    {{ number_format((float) $row[$col], 2) }}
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
                    <div class="sf-pager">
                        <span>{{ $membersPage }} / {{ $mLastPage }}</span>
                        <div style="display:flex; gap:.4rem;">
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('membersPage', {{ max(1, $membersPage - 1) }})" @disabled($membersPage <= 1)>‹</button>
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('membersPage', {{ min($mLastPage, $membersPage + 1) }})" @disabled($membersPage >= $mLastPage)>›</button>
                        </div>
                    </div>
                @endif
            </div>
        @endif

        {{-- 2. Subscriptions table --}}
        @if ($showSubs)
            @php
                $sSlice = $statement['subscriptions'];
                $sTotal = $statement['totals']['subscriptions'] ?? $sSlice->count();
                $sLastPage = max(1, (int) ceil($sTotal / $perPage));
            @endphp
            <div class="sf-card">
                <div class="sf-section-head">
                    <div class="sf-section-title">{{ __('funds.loan_statement.sections.subscriptions') }} ({{ $sTotal }})</div>
                    <div style="display:flex; gap:.4rem;">
                        <a href="{{ $this->getStatementPdfUrl(false, 'subscriptions') }}" target="_blank" class="sf-btn sf-btn-gray">{{ __('funds.print.print_pdf') }}</a>
                        <a href="{{ $this->getStatementPdfUrl(true, 'subscriptions') }}" class="sf-btn sf-btn-gray">{{ __('funds.print.download_pdf') }}</a>
                    </div>
                </div>
                <div class="sf-table-wrap">
                    <table class="sf-table">
                        <thead>
                            <tr>
                                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                                @foreach ($subscriptions_columns as $col)
                                    @if (isset($subsColsDefs[$col]))
                                        <th>
                                            @if ($subsColsDefs[$col]['sortable'])
                                                <button type="button" wire:click="sortTable('subscriptions', '{{ $col }}')" class="sf-sort-btn">
                                                    {{ $subsColsDefs[$col]['label'] }}
                                                    @if ($subscriptionsSort === $col.':asc') ▲ @elseif ($subscriptionsSort === $col.':desc') ▼ @endif
                                                </button>
                                            @else
                                                {{ $subsColsDefs[$col]['label'] }}
                                            @endif
                                        </th>
                                    @endif
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($sSlice as $row)
                                <tr>
                                    <td>{{ (($subscriptionsPage - 1) * $perPage) + $loop->iteration }}</td>
                                    @foreach ($subscriptions_columns as $col)
                                        @if (isset($subsColsDefs[$col]))
                                            <td>
                                                @if ($col === 'amount')
                                                    {{ number_format((float) $row[$col], 2) }}
                                                @elseif ($col === 'payment_status')
                                                    {{ $row['payment_status_label'] }}
                                                @else
                                                    {{ $row[$col] }}
                                                @endif
                                            </td>
                                        @endif
                                    @endforeach
                                </tr>
                            @empty
                                <tr><td colspan="{{ count($subscriptions_columns) + 1 }}" style="text-align:center;">{{ __('funds.print.no_records') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($sLastPage > 1)
                    <div class="sf-pager">
                        <span>{{ $subscriptionsPage }} / {{ $sLastPage }}</span>
                        <div style="display:flex; gap:.4rem;">
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('subscriptionsPage', {{ max(1, $subscriptionsPage - 1) }})" @disabled($subscriptionsPage <= 1)>‹</button>
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('subscriptionsPage', {{ min($sLastPage, $subscriptionsPage + 1) }})" @disabled($subscriptionsPage >= $sLastPage)>›</button>
                        </div>
                    </div>
                @endif
            </div>
        @endif

        {{-- 3. Loans table --}}
        @if ($showLoans)
            @php
                $lSlice = $statement['loans'];
                $lTotal = $statement['totals']['loans'] ?? $lSlice->count();
                $lLastPage = max(1, (int) ceil($lTotal / $perPage));
            @endphp
            <div class="sf-card">
                <div class="sf-section-head">
                    <div class="sf-section-title">{{ __('funds.loan_statement.sections.loans') }} ({{ $lTotal }})</div>
                    <div style="display:flex; gap:.4rem;">
                        <a href="{{ $this->getStatementPdfUrl(false, 'loans') }}" target="_blank" class="sf-btn sf-btn-gray">{{ __('funds.print.print_pdf') }}</a>
                        <a href="{{ $this->getStatementPdfUrl(true, 'loans') }}" class="sf-btn sf-btn-gray">{{ __('funds.print.download_pdf') }}</a>
                    </div>
                </div>
                <div class="sf-table-wrap">
                    <table class="sf-table">
                        <thead>
                            <tr>
                                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                                @foreach ($loans_columns as $col)
                                    @if (isset($loansColsDefs[$col]))
                                        <th>
                                            @if ($loansColsDefs[$col]['sortable'])
                                                <button type="button" wire:click="sortTable('loans', '{{ $col }}')" class="sf-sort-btn">
                                                    {{ $loansColsDefs[$col]['label'] }}
                                                    @if ($loansSort === $col.':asc') ▲ @elseif ($loansSort === $col.':desc') ▼ @endif
                                                </button>
                                            @else
                                                {{ $loansColsDefs[$col]['label'] }}
                                            @endif
                                        </th>
                                    @endif
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($lSlice as $row)
                                <tr>
                                    <td>{{ (($loansPage - 1) * $perPage) + $loop->iteration }}</td>
                                    @foreach ($loans_columns as $col)
                                        @if (isset($loansColsDefs[$col]))
                                            <td>
                                                @if (in_array($col, ['loan_amount', 'monthly_installment', 'paid_amount', 'remaining_amount'], true))
                                                    {{ number_format((float) $row[$col], 2) }}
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
                                <tr><td colspan="{{ count($loans_columns) + 1 }}" style="text-align:center;">{{ __('funds.print.no_records') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($lLastPage > 1)
                    <div class="sf-pager">
                        <span>{{ $loansPage }} / {{ $lLastPage }}</span>
                        <div style="display:flex; gap:.4rem;">
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('loansPage', {{ max(1, $loansPage - 1) }})" @disabled($loansPage <= 1)>‹</button>
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('loansPage', {{ min($lLastPage, $loansPage + 1) }})" @disabled($loansPage >= $lLastPage)>›</button>
                        </div>
                    </div>
                @endif
            </div>
        @endif

        {{-- 4. Loan payments table --}}
        @if ($showLoanPays)
            @php
                $lpSlice = $statement['loan_payments'];
                $lpTotal = $statement['totals']['loan_payments'] ?? $lpSlice->count();
                $lpLastPage = max(1, (int) ceil($lpTotal / $perPage));
            @endphp
            <div class="sf-card">
                <div class="sf-section-head">
                    <div class="sf-section-title">{{ __('funds.loan_statement.sections.loan_payments') }} ({{ $lpTotal }})</div>
                    <div style="display:flex; gap:.4rem;">
                        <a href="{{ $this->getStatementPdfUrl(false, 'loan_payments') }}" target="_blank" class="sf-btn sf-btn-gray">{{ __('funds.print.print_pdf') }}</a>
                        <a href="{{ $this->getStatementPdfUrl(true, 'loan_payments') }}" class="sf-btn sf-btn-gray">{{ __('funds.print.download_pdf') }}</a>
                    </div>
                </div>
                <div class="sf-table-wrap">
                    <table class="sf-table">
                        <thead>
                            <tr>
                                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                                @foreach ($loan_payments_columns as $col)
                                    @if (isset($loanPaysColsDefs[$col]))
                                        <th>
                                            @if ($loanPaysColsDefs[$col]['sortable'])
                                                <button type="button" wire:click="sortTable('loan_payments', '{{ $col }}')" class="sf-sort-btn">
                                                    {{ $loanPaysColsDefs[$col]['label'] }}
                                                    @if ($loanPaymentsSort === $col.':asc') ▲ @elseif ($loanPaymentsSort === $col.':desc') ▼ @endif
                                                </button>
                                            @else
                                                {{ $loanPaysColsDefs[$col]['label'] }}
                                            @endif
                                        </th>
                                    @endif
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($lpSlice as $row)
                                <tr>
                                    <td>{{ (($loanPaymentsPage - 1) * $perPage) + $loop->iteration }}</td>
                                    @foreach ($loan_payments_columns as $col)
                                        @if (isset($loanPaysColsDefs[$col]))
                                            <td>
                                                @if (in_array($col, ['scheduled_amount', 'collected_amount', 'remaining_balance'], true))
                                                    {{ number_format((float) $row[$col], 2) }}
                                                @else
                                                    {{ $row[$col] }}
                                                @endif
                                            </td>
                                        @endif
                                    @endforeach
                                </tr>
                            @empty
                                <tr><td colspan="{{ count($loan_payments_columns) + 1 }}" style="text-align:center;">{{ __('funds.print.no_records') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($lpLastPage > 1)
                    <div class="sf-pager">
                        <span>{{ $loanPaymentsPage }} / {{ $lpLastPage }}</span>
                        <div style="display:flex; gap:.4rem;">
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('loanPaymentsPage', {{ max(1, $loanPaymentsPage - 1) }})" @disabled($loanPaymentsPage <= 1)>‹</button>
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('loanPaymentsPage', {{ min($lpLastPage, $loanPaymentsPage + 1) }})" @disabled($loanPaymentsPage >= $lpLastPage)>›</button>
                        </div>
                    </div>
                @endif
            </div>
        @endif

        {{-- 5. Overdue table --}}
        @if ($showOverdue)
            @php
                $oRows = $statement['overdue'];
                $oSlice = $oRows->forPage($overduePage, $perPage);
                $oLastPage = max(1, (int) ceil($oRows->count() / $perPage));
            @endphp
            <div class="sf-card">
                <div class="sf-section-head">
                    <div class="sf-section-title">{{ __('funds.loan_statement.sections.overdue') }} ({{ $oRows->count() }})</div>
                    <div style="display:flex; gap:.4rem;">
                        <a href="{{ $this->getStatementPdfUrl(false, 'overdue') }}" target="_blank" class="sf-btn sf-btn-gray">{{ __('funds.print.print_pdf') }}</a>
                        <a href="{{ $this->getStatementPdfUrl(true, 'overdue') }}" class="sf-btn sf-btn-gray">{{ __('funds.print.download_pdf') }}</a>
                    </div>
                </div>
                <div class="sf-table-wrap">
                    <table class="sf-table">
                        <thead>
                            <tr>
                                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                                @foreach ($overdue_columns as $col)
                                    @if (isset($overdueColsDefs[$col]))
                                        <th>
                                            @if ($overdueColsDefs[$col]['sortable'])
                                                <button type="button" wire:click="sortTable('overdue', '{{ $col }}')" class="sf-sort-btn">
                                                    {{ $overdueColsDefs[$col]['label'] }}
                                                    @if ($overdueSort === $col.':asc') ▲ @elseif ($overdueSort === $col.':desc') ▼ @endif
                                                </button>
                                            @else
                                                {{ $overdueColsDefs[$col]['label'] }}
                                            @endif
                                        </th>
                                    @endif
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($oSlice as $row)
                                <tr>
                                    <td>{{ (($overduePage - 1) * $perPage) + $loop->iteration }}</td>
                                    @foreach ($overdue_columns as $col)
                                        @if (isset($overdueColsDefs[$col]))
                                            <td>
                                                @if (in_array($col, ['due_amount', 'allocated_paid', 'overdue_balance'], true))
                                                    {{ number_format((float) $row[$col], 2) }}
                                                @elseif ($col === 'obligation_type')
                                                    {{ $row['obligation_type_label'] }}
                                                @else
                                                    {{ $row[$col] }}
                                                @endif
                                            </td>
                                        @endif
                                    @endforeach
                                </tr>
                            @empty
                                <tr><td colspan="{{ count($overdue_columns) + 1 }}" style="text-align:center;">{{ __('funds.print.no_records') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($oLastPage > 1)
                    <div class="sf-pager">
                        <span>{{ $overduePage }} / {{ $oLastPage }}</span>
                        <div style="display:flex; gap:.4rem;">
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('overduePage', {{ max(1, $overduePage - 1) }})" @disabled($overduePage <= 1)>‹</button>
                            <button type="button" class="sf-btn sf-btn-gray" wire:click="$set('overduePage', {{ min($oLastPage, $overduePage + 1) }})" @disabled($overduePage >= $oLastPage)>›</button>
                        </div>
                    </div>
                @endif
            </div>
        @endif
    @endif
</x-filament-panels::page>
