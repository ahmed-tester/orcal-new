@php
    $sar = __('funds.print.sar');
    $preview = $preview ?? null;
    $counts = $preview['counts'] ?? [];
    $financial = $preview['financial'] ?? [];
    $impacts = $financial['impacts_by_fund'] ?? [];
    $blockers = $preview['blockers'] ?? [];
    $warnings = $preview['warnings'] ?? [];
    $items = $preview['items'] ?? [];
    $itemsTotal = (int) ($preview['items_total'] ?? 0);
    $itemsRemaining = (int) ($preview['items_remaining'] ?? 0);
@endphp

<div class="rfd-wrap" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <style>
        .rfd-wrap { display: flex; flex-direction: column; gap: .9rem; font-size: .84rem; line-height: 1.55; color: #0f172a; }
        .dark .rfd-wrap { color: #f1f5f9; }
        .rfd-box { border-radius: .75rem; padding: .8rem 1rem; border: 1px solid #cbd5e1; background: #f8fafc; }
        .dark .rfd-box { border-color: #334155; background: #1e293b; }
        .rfd-box--danger { border-color: #fca5a5; border-inline-start: 4px solid #dc2626; background: #fef2f2; color: #991b1b; }
        .dark .rfd-box--danger { border-color: rgba(239,68,68,.5); background: rgba(127,29,29,.25); color: #fecaca; }
        .rfd-box--warn { border-color: #fcd34d; border-inline-start: 4px solid #d97706; background: #fffbeb; color: #92400e; }
        .dark .rfd-box--warn { border-color: rgba(217,119,6,.5); background: rgba(180,83,9,.2); color: #fde68a; }
        .rfd-title { font-weight: 800; margin-bottom: .3rem; }
        .rfd-list { margin: .25rem 0 0; padding-inline-start: 1.15rem; list-style: disc; }
        .rfd-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(135px, 1fr)); gap: .65rem; }
        .rfd-stat { background: #f8fafc; border: 1px solid #e2e8f0; border-top: 3px solid #dc2626; border-radius: .7rem; padding: .65rem .8rem; }
        .dark .rfd-stat { background: #1e293b; border-color: #334155; border-top-color: #f87171; }
        .rfd-stat-label { font-size: .72rem; font-weight: 700; color: #64748b; margin-bottom: .25rem; }
        .dark .rfd-stat-label { color: #94a3b8; }
        .rfd-stat-val { font-size: 1rem; font-weight: 800; font-variant-numeric: tabular-nums; }
        .rfd-sec-title { font-size: .8rem; font-weight: 800; color: #334155; margin-bottom: .35rem; }
        .dark .rfd-sec-title { color: #cbd5e1; }
        .rfd-table-wrap { max-height: 210px; overflow: auto; border: 1px solid #cbd5e1; border-radius: .7rem; background: #fff; }
        .dark .rfd-table-wrap { border-color: #334155; background: #0f172a; }
        table.rfd-table { width: 100%; border-collapse: collapse; font-size: .78rem; }
        table.rfd-table th { position: sticky; top: 0; background: #082c50; color: #fff; padding: .5rem .65rem; font-weight: 700; text-align: start; white-space: nowrap; }
        .dark table.rfd-table th { background: #1e293b; color: #e2e8f0; }
        table.rfd-table td { padding: .48rem .65rem; border-bottom: 1px solid #e2e8f0; vertical-align: middle; }
        .dark table.rfd-table td { border-bottom-color: #1e293b; color: #e2e8f0; }
        table.rfd-table td.is-num { white-space: nowrap; font-variant-numeric: tabular-nums; }
        .rfd-badge { display: inline-block; padding: .12rem .48rem; border-radius: 999px; font-size: .7rem; font-weight: 700; }
        .rfd-badge--danger { background: #fee2e2; color: #b91c1c; }
        .dark .rfd-badge--danger { background: rgba(185,28,28,.3); color: #fca5a5; }
        .rfd-badge--warn { background: #fef3c7; color: #92400e; }
        .dark .rfd-badge--warn { background: rgba(217,119,6,.25); color: #fde68a; }
        .rfd-neg { color: #dc2626; font-weight: 800; }
        .dark .rfd-neg { color: #f87171; }
    </style>

    <div class="rfd-box rfd-box--danger">
        <div class="rfd-title">{{ __('funds.force_deletion.preview.danger_title') }}</div>
        <div>{{ __('funds.force_deletion.preview.danger_body') }}</div>
    </div>

    @if ($preview === null)
        <div class="rfd-box">
            {{ __('funds.force_deletion.preview.select_fund_prompt') }}
        </div>
    @else
        @if ($blockers !== [])
            <div class="rfd-box rfd-box--danger">
                <div class="rfd-title">{{ __('funds.force_deletion.preview.blockers_title') }}</div>
                <ul class="rfd-list">
                    @foreach ($blockers as $blocker)
                        <li>{{ $blocker }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($warnings !== [])
            <div class="rfd-box rfd-box--warn">
                <div class="rfd-title">{{ __('funds.force_deletion.preview.warnings_title') }}</div>
                <ul class="rfd-list">
                    @foreach ($warnings as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="rfd-grid">
            @if (($counts['funds_count'] ?? 0) > 0)
                <div class="rfd-stat">
                    <div class="rfd-stat-label">{{ __('funds.force_deletion.preview.stats.funds') }}</div>
                    <div class="rfd-stat-val">{{ $counts['funds_count'] }}</div>
                </div>
            @endif
            @if (($counts['members_count'] ?? 0) > 0)
                <div class="rfd-stat">
                    <div class="rfd-stat-label">{{ __('funds.force_deletion.preview.stats.members') }}</div>
                    <div class="rfd-stat-val">{{ $counts['members_count'] }}</div>
                </div>
            @endif
            <div class="rfd-stat">
                <div class="rfd-stat-label">{{ __('funds.force_deletion.preview.stats.payments') }}</div>
                <div class="rfd-stat-val">{{ $counts['payments_count'] ?? 0 }}</div>
            </div>
            <div class="rfd-stat">
                <div class="rfd-stat-label">{{ __('funds.force_deletion.preview.stats.collected_deleted') }}</div>
                <div class="rfd-stat-val">{{ number_format((float) ($financial['total_collected_deleted'] ?? 0), 2) }} {{ $sar }}</div>
            </div>
            <div class="rfd-stat">
                <div class="rfd-stat-label">{{ __('funds.force_deletion.preview.stats.payouts_affected') }}</div>
                <div class="rfd-stat-val">{{ $counts['payout_members_count'] ?? 0 }}</div>
            </div>
        </div>

        @if ($impacts !== [])
            <div>
                <div class="rfd-sec-title">{{ __('funds.force_deletion.preview.impacts_title') }}</div>
                <div class="rfd-table-wrap">
                    <table class="rfd-table">
                        <thead>
                            <tr>
                                <th>{{ __('funds.force_deletion.preview.cols.fund') }}</th>
                                <th>{{ __('funds.force_deletion.preview.cols.collected_before') }}</th>
                                <th>{{ __('funds.force_deletion.preview.cols.disbursed_before') }}</th>
                                <th>{{ __('funds.force_deletion.preview.cols.balance_before') }}</th>
                                <th>{{ __('funds.force_deletion.preview.cols.collected_after') }}</th>
                                <th>{{ __('funds.force_deletion.preview.cols.disbursed_after') }}</th>
                                <th>{{ __('funds.force_deletion.preview.cols.balance_after') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($impacts as $impact)
                                <tr>
                                    <td style="font-weight: 700;">{{ $impact['fund_name'] }}</td>
                                    <td class="is-num">{{ number_format((float) $impact['before']['collected'], 2) }} {{ $sar }}</td>
                                    <td class="is-num">{{ number_format((float) $impact['before']['disbursed'], 2) }} {{ $sar }}</td>
                                    <td class="is-num">
                                        @if ($impact['before']['is_balance_reliable'])
                                            <span class="{{ (float) $impact['before']['balance'] < 0 ? 'rfd-neg' : '' }}">
                                                {{ number_format((float) $impact['before']['balance'], 2) }} {{ $sar }}
                                            </span>
                                        @else
                                            <span class="rfd-badge rfd-badge--warn">{{ __('funds.force_deletion.preview.balance_unreliable') }}</span>
                                        @endif
                                    </td>
                                    @if ($impact['after']['status'] === 'deleted')
                                        <td colspan="3">
                                            <span class="rfd-badge rfd-badge--danger">{{ __('funds.force_deletion.preview.fund_deleted_badge') }}</span>
                                        </td>
                                    @else
                                        <td class="is-num">{{ number_format((float) $impact['after']['collected'], 2) }} {{ $sar }}</td>
                                        <td class="is-num">{{ number_format((float) $impact['after']['disbursed'], 2) }} {{ $sar }}</td>
                                        <td class="is-num">
                                            @if ($impact['after']['is_balance_reliable'])
                                                <span class="{{ (float) $impact['after']['balance'] < 0 ? 'rfd-neg' : '' }}">
                                                    {{ number_format((float) $impact['after']['balance'], 2) }} {{ $sar }}
                                                </span>
                                            @else
                                                <span class="rfd-badge rfd-badge--warn">{{ __('funds.force_deletion.preview.balance_unreliable') }}</span>
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if ($items !== [])
            <div>
                <div class="rfd-sec-title">{{ __('funds.force_deletion.preview.items_title', ['total' => $itemsTotal]) }}</div>
                <div class="rfd-table-wrap">
                    <table class="rfd-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>{{ __('funds.force_deletion.preview.cols.item') }}</th>
                                <th>{{ __('funds.force_deletion.preview.cols.details') }}</th>
                                <th>{{ __('funds.force_deletion.preview.cols.amount') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($items as $item)
                                <tr>
                                    <td class="is-num">{{ $item['id'] }}</td>
                                    <td style="font-weight: 700;">{{ $item['label'] }}</td>
                                    <td>{{ $item['meta'] }}</td>
                                    <td class="is-num">{{ number_format((float) $item['amount'], 2) }} {{ $sar }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($itemsRemaining > 0)
                    <div style="margin-top: .35rem; font-size: .76rem; color: #64748b;">
                        {{ __('funds.force_deletion.preview.items_more', ['count' => $itemsRemaining]) }}
                    </div>
                @endif
            </div>
        @endif
    @endif
</div>
