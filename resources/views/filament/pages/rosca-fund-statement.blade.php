<x-filament-panels::page>
    <style>
        .rf-card { background: #fff; border: 1px solid #e2e8f0; border-radius: .875rem; padding: 1.25rem; box-shadow: 0 1px 3px rgba(0,0,0,.05); margin-bottom: 1.25rem; }
        .dark .rf-card { background: #1e293b; border-color: #334155; }
        .rf-title { font-size: 1.2rem; font-weight: 800; color: #082c50; margin-bottom: .25rem; }
        .dark .rf-title { color: #f8fafc; }
        .rf-subtitle { font-size: .85rem; color: #64748b; margin-bottom: 1rem; }
        .rf-filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: .85rem; }
        .rf-label { font-size: .8rem; font-weight: 700; color: #1e293b; margin-bottom: .3rem; display: block; }
        .dark .rf-label { color: #e2e8f0; }
        .rf-input { width: 100%; padding: .5rem .7rem; border-radius: .5rem; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: .85rem; }
        .dark .rf-input { background: #0f172a; border-color: #334155; color: #f8fafc; }
        .rf-actions { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: 1rem; align-items: center; }
        .rf-btn { display: inline-flex; align-items: center; gap: .35rem; padding: .45rem .9rem; border-radius: .5rem; font-size: .8rem; font-weight: 700; text-decoration: none; border: none; cursor: pointer; }
        .rf-btn-primary { background: #082c50; color: #fff; }
        .rf-btn-success { background: #15803d; color: #fff; }
        .rf-btn-blue { background: #1d4ed8; color: #fff; }
        .rf-btn-gray { background: #e2e8f0; color: #1e293b; }
        .dark .rf-btn-gray { background: #334155; color: #f8fafc; }
        .rf-stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: .85rem; margin-bottom: 1.25rem; }
        .rf-stat { background: #fff; border: 1px solid #e2e8f0; border-inline-start: 4px solid #082c50; border-radius: .75rem; padding: .9rem 1rem; }
        .dark .rf-stat { background: #1e293b; border-color: #334155; }
        .rf-stat-label { font-size: .75rem; font-weight: 700; color: #64748b; }
        .dark .rf-stat-label { color: #94a3b8; }
        .rf-stat-val { font-size: 1.2rem; font-weight: 800; color: #0f172a; margin-top: .25rem; }
        .dark .rf-stat-val { color: #f8fafc; }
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
        $allCards = \App\Services\Financial\Funds\RoscaFundStatementService::summaryCards();
        $membersColsDefs = \App\Services\Financial\Funds\RoscaFundStatementService::membersColumns();
        $paymentsColsDefs = \App\Services\Financial\Funds\RoscaFundStatementService::paymentsColumns();
    @endphp

    <div class="rf-card">
        <div class="rf-title">{{ __('funds.rosca_statement.title') }}</div>
        <div class="rf-subtitle">{{ __('funds.rosca_statement.subtitle') }}</div>

        <div class="rf-filter-grid">
            <div>
                <label class="rf-label">{{ __('funds.rosca_statement.fields.fund') }}</label>
                <select wire:model.live="fund_id" class="rf-input">
                    <option value="">—</option>
                    @foreach ($this->fundOptions as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="rf-label">{{ __('funds.rosca_statement.fields.member') }}</label>
                <select wire:model.live="member_id" class="rf-input">
                    <option value="">{{ __('funds.print.all_members') }}</option>
                    @foreach ($this->memberOptions as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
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
                <a href="{{ route('rosca-funds.members.pdf', ['fund' => $this->fund_id, 'member_id' => $this->member_id, 'payout_status' => $this->payout_status]) }}" target="_blank" class="rf-btn rf-btn-blue">
                    {{ __('funds.print.print_members') }}
                </a>
                <a href="{{ route('rosca-funds.members.pdf', ['fund' => $this->fund_id, 'member_id' => $this->member_id, 'payout_status' => $this->payout_status, 'download' => 1]) }}" class="rf-btn rf-btn-gray">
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
                                <input type="checkbox" wire:model.live="summary_cards" value="{{ $cKey }}" />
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
        <div class="rf-info">
            <strong>{{ __('funds.rosca_statement.sections.payout_notice_title') }}:</strong>
            {{ __('funds.rosca_statement.sections.payout_notice_body') }}
        </div>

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

        @if (! empty($summary_cards))
            <div class="rf-stats-grid">
                @foreach ($summary_cards as $cKey)
                    @if (isset($allCards[$cKey]))
                        @php
                            $def = $allCards[$cKey];
                            $val = $statement['summary'][$cKey] ?? 0;
                            $formatted = match ($def['format']) {
                                'money' => number_format((float) $val, 2).' '.__('funds.print.sar'),
                                'int' => number_format((int) $val),
                                default => (string) $val,
                            };
                        @endphp
                        <div class="rf-stat">
                            <div class="rf-stat-label">{{ $def['label'] }}</div>
                            <div class="rf-stat-val">{{ $formatted }}</div>
                        </div>
                    @endif
                @endforeach
            </div>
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
