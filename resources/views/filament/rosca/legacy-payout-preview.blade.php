@php
    $sar = __('funds.print.sar');
    $rows = $preview['rows'] ?? [];
    $proj = (float) ($preview['projected_available_balance'] ?? 0);
@endphp

<div class="rmp-wrap" dir="rtl">
    <style>
        .rmp-wrap { font-size: .85rem; line-height: 1.55; color: #0f172a; display: flex; flex-direction: column; gap: 1rem; }
        .dark .rmp-wrap { color: #f1f5f9; }
        .rmp-alert { border-radius: .75rem; padding: .85rem 1rem; font-size: .82rem; border: 1px solid #fcd34d; border-right: 4px solid #d97706; background: #fffbeb; color: #92400e; }
        .dark .rmp-alert { background: rgba(180, 83, 9, .18); border-color: #b45309; color: #fde68a; }
        .rmp-alert--danger { border-color: #fca5a5; border-right-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .dark .rmp-alert--danger { background: rgba(185, 28, 28, .2); border-color: #dc2626; color: #fecaca; }
        .rmp-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(165px, 1fr)); gap: .75rem; }
        .rmp-stat { background: #f8fafc; border: 1px solid #e2e8f0; border-top: 3px solid #082c50; border-radius: .75rem; padding: .75rem .9rem; }
        .dark .rmp-stat { background: #1e293b; border-color: #334155; border-top-color: #38bdf8; }
        .rmp-stat--emerald { border-top-color: #15803d; }
        .rmp-stat--danger { border-top-color: #dc2626; }
        .rmp-stat--amber { border-top-color: #d97706; }
        .rmp-stat-label { font-size: .74rem; font-weight: 700; color: #64748b; margin-bottom: .35rem; }
        .dark .rmp-stat-label { color: #94a3b8; }
        .rmp-stat-val { font-size: 1.05rem; font-weight: 800; color: #0f172a; font-variant-numeric: tabular-nums; direction: ltr; unicode-bidi: isolate; text-align: right; }
        .dark .rmp-stat-val { color: #f8fafc; }
        .rmp-stat-val.is-emerald { color: #15803d; }
        .dark .rmp-stat-val.is-emerald { color: #4ade80; }
        .rmp-stat-val.is-danger { color: #dc2626; }
        .dark .rmp-stat-val.is-danger { color: #f87171; }
        .rmp-table-wrap { max-height: 270px; overflow: auto; border: 1px solid #cbd5e1; border-radius: .75rem; background: #fff; }
        .dark .rmp-table-wrap { border-color: #334155; background: #0f172a; }
        table.rmp-table { width: 100%; border-collapse: collapse; font-size: .8rem; }
        table.rmp-table th { position: sticky; top: 0; background: #082c50; color: #fff; padding: .6rem .75rem; font-weight: 700; text-align: right; white-space: nowrap; border-bottom: 1px solid #1e3a5f; }
        .dark table.rmp-table th { background: #1e293b; color: #e2e8f0; border-bottom-color: #334155; }
        table.rmp-table td { padding: .6rem .75rem; border-bottom: 1px solid #e2e8f0; color: #1e293b; vertical-align: middle; }
        .dark table.rmp-table td { border-bottom-color: #1e293b; color: #e2e8f0; }
        table.rmp-table tbody tr:nth-child(even) td { background: #f8fafc; }
        .dark table.rmp-table tbody tr:nth-child(even) td { background: rgba(30, 41, 59, .45); }
        table.rmp-table td.is-num { white-space: nowrap; font-variant-numeric: tabular-nums; }
        table.rmp-table td.is-bold { font-weight: 800; color: #082c50; }
        .dark table.rmp-table td.is-bold { color: #38bdf8; }
        .rmp-badge { display: inline-block; padding: .15rem .5rem; border-radius: 999px; font-size: .72rem; font-weight: 700; background: #e0f2fe; color: #0369a1; }
        .dark .rmp-badge { background: rgba(2, 132, 199, .22); color: #7dd3fc; }
        .rmp-badge--warn { background: #fef3c7; color: #b45309; }
        .dark .rmp-badge--warn { background: rgba(217, 119, 6, .22); color: #fcd34d; }
    </style>

    <div class="rmp-alert">
        {{ __('funds.rosca_funds.settlement.disclaimer') }}
    </div>

    @if (($preview['cross_fund_payment_mismatch_count'] ?? 0) > 0)
        <div class="rmp-alert rmp-alert--danger">
            {{ __('funds.rosca_funds.validation.cross_fund_payment_mismatch', ['count' => $preview['cross_fund_payment_mismatch_count']]) }}
        </div>
    @endif

    <div class="rmp-grid">
        <div class="rmp-stat rmp-stat--amber">
            <div class="rmp-stat-label">{{ __('funds.rosca_funds.settlement.unsettled_count') }}</div>
            <div class="rmp-stat-val">{{ $preview['unsettled_count'] ?? 0 }}</div>
        </div>
        <div class="rmp-stat">
            <div class="rmp-stat-label">{{ __('funds.rosca_funds.settlement.total_proposed') }}</div>
            <div class="rmp-stat-val">{{ number_format((float) ($preview['total_proposed'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rmp-stat rmp-stat--emerald">
            <div class="rmp-stat-label">{{ __('funds.rosca_funds.settlement.total_collected') }}</div>
            <div class="rmp-stat-val is-emerald">{{ number_format((float) ($preview['total_collected'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rmp-stat {{ $proj < 0 ? 'rmp-stat--danger' : 'rmp-stat--emerald' }}">
            <div class="rmp-stat-label">{{ __('funds.rosca_funds.settlement.projected_balance') }}</div>
            <div class="rmp-stat-val {{ $proj < 0 ? 'is-danger' : 'is-emerald' }}">{{ number_format($proj, 2) }} {{ $sar }}</div>
        </div>
    </div>

    <div class="rmp-table-wrap">
        <table class="rmp-table">
            <thead>
                <tr>
                    <th>{{ __('funds.rosca_statement.cols.turn_order') }}</th>
                    <th>{{ __('funds.rosca_statement.cols.member_name') }}</th>
                    <th>{{ __('funds.rosca_statement.cols.monthly_installment') }}</th>
                    <th>{{ __('funds.rosca_statement.cols.installments_count') }}</th>
                    <th>{{ __('funds.rosca_funds.settlement.proposed_amount') }}</th>
                    <th>{{ __('funds.rosca_statement.cols.payout_date') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td><span class="rmp-badge">#{{ $row['turn_order'] }}</span></td>
                        <td style="font-weight: 700;">{{ $row['full_name'] }}</td>
                        <td class="is-num">{{ number_format((float) $row['monthly_installment'], 2) }} {{ $sar }}</td>
                        <td class="is-num">{{ $row['installments_count'] }}</td>
                        <td class="is-num is-bold">{{ number_format((float) $row['proposed_payout_amount'], 2) }} {{ $sar }}</td>
                        <td class="is-num">
                            @if ($row['payout_date'])
                                {{ $row['payout_date'] }}
                            @else
                                <span class="rmp-badge rmp-badge--warn">{{ __('funds.rosca_funds.settlement.missing_date') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
