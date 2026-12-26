<x-filament-panels::page>
    <style>
        .sf-card { background: #fff; border: 1px solid #e2e8f0; border-radius: .875rem; padding: 1.25rem; box-shadow: 0 1px 3px rgba(0,0,0,.05); margin-bottom: 1.25rem; }
        .dark .sf-card { background: #1e293b; border-color: #334155; }
        .sf-title { font-size: 1.2rem; font-weight: 800; color: #082c50; margin-bottom: .25rem; }
        .dark .sf-title { color: #f8fafc; }
        .sf-subtitle { font-size: .85rem; color: #64748b; margin-bottom: 1rem; }
        .sf-filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: .85rem; }
        .sf-label { font-size: .8rem; font-weight: 700; color: #1e293b; margin-bottom: .3rem; display: block; }
        .dark .sf-label { color: #e2e8f0; }
        .sf-input { width: 100%; padding: .5rem .7rem; border-radius: .5rem; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: .85rem; }
        .dark .sf-input { background: #0f172a; border-color: #334155; color: #f8fafc; }
        .sf-actions { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: 1rem; align-items: center; }
        .sf-btn { display: inline-flex; align-items: center; gap: .35rem; padding: .45rem .9rem; border-radius: .5rem; font-size: .8rem; font-weight: 700; text-decoration: none; border: none; cursor: pointer; }
        .sf-btn-primary { background: #082c50; color: #fff; }
        .sf-btn-success { background: #15803d; color: #fff; }
        .sf-btn-blue { background: #1d4ed8; color: #fff; }
        .sf-btn-gray { background: #e2e8f0; color: #1e293b; }
        .dark .sf-btn-gray { background: #334155; color: #f8fafc; }
        .sf-stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: .85rem; margin-bottom: 1.25rem; }
        .sf-stat { background: #fff; border: 1px solid #e2e8f0; border-inline-start: 4px solid #082c50; border-radius: .75rem; padding: .9rem 1rem; }
        .dark .sf-stat { background: #1e293b; border-color: #334155; }
        .sf-stat-label { font-size: .75rem; font-weight: 700; color: #64748b; }
        .dark .sf-stat-label { color: #94a3b8; }
        .sf-stat-val { font-size: 1.25rem; font-weight: 800; color: #0f172a; margin-top: .25rem; }
        .dark .sf-stat-val { color: #f8fafc; }
        .sf-stat-sub { font-size: .72rem; color: #64748b; margin-top: .2rem; }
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
                <a href="{{ route('loan-funds.members.pdf', ['fund' => $this->fund_id, 'member_id' => $this->member_id, 'date_from' => $this->date_from, 'date_to' => $this->date_to]) }}" target="_blank" class="sf-btn sf-btn-blue">
                    {{ __('funds.print.print_members') }}
                </a>
                <a href="{{ route('loan-funds.members.pdf', ['fund' => $this->fund_id, 'member_id' => $this->member_id, 'date_from' => $this->date_from, 'date_to' => $this->date_to, 'download' => 1]) }}" class="sf-btn sf-btn-gray">
                    {{ __('funds.print.download_members_pdf') }}
                </a>
                <a href="{{ route('loan-funds.vouchers.pdf', ['fund' => $this->fund_id, 'type' => 'all', 'member_id' => $this->member_id, 'date_from' => $this->date_from, 'date_to' => $this->date_to]) }}" target="_blank" class="sf-btn sf-btn-blue">
                    {{ __('funds.print.print_vouchers') }}
                </a>
                <a href="{{ route('loan-funds.vouchers.pdf', ['fund' => $this->fund_id, 'type' => 'all', 'member_id' => $this->member_id, 'date_from' => $this->date_from, 'date_to' => $this->date_to, 'download' => 1]) }}" class="sf-btn sf-btn-gray">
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
            <div class="sf-stats-grid">
                @foreach ($summary_cards as $cKey)
                    @if (isset($allCards[$cKey]))
                        @php
                            $def = $allCards[$cKey];
                            $val = $statement['summary'][$cKey] ?? 0;
                            $formatted = $def['format'] === 'money'
                                ? number_format((float) $val, 2).' '.__('funds.print.sar')
                                : number_format((int) $val);
                        @endphp
                        <div class="sf-stat">
                            <div class="sf-stat-label">{{ $def['label'] }}</div>
                            <div class="sf-stat-val">{{ $formatted }}</div>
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
