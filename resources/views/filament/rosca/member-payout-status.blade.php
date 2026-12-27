@php
    $sar = __('funds.print.sar');
    $received = (bool) ($record?->has_received_payout ?? false);
    $hasAmount = $record?->payout_amount !== null;
    $dateText = $received ? ($record?->payout_date?->toDateString() ?? '—') : '—';
@endphp

<div class="rmp-status-bar" dir="rtl">
    <style>
        .rmp-status-bar { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: .75rem; margin-top: .25rem; }
        .rmp-status-card { background: #f8fafc; border: 1px solid #e2e8f0; border-right: 3.5px solid #082c50; border-radius: .7rem; padding: .7rem .9rem; }
        .dark .rmp-status-card { background: #1e293b; border-color: #334155; border-right-color: #38bdf8; }
        .rmp-status-card--ok { border-right-color: #15803d; }
        .rmp-status-card--warn { border-right-color: #d97706; }
        .rmp-status-card--muted { border-right-color: #64748b; }
        .rmp-status-label { font-size: .74rem; font-weight: 700; color: #64748b; margin-bottom: .3rem; }
        .dark .rmp-status-label { color: #94a3b8; }
        .rmp-status-val { font-size: .92rem; font-weight: 800; color: #0f172a; font-variant-numeric: tabular-nums; }
        .dark .rmp-status-val { color: #f8fafc; }
        .rmp-pill { display: inline-block; padding: .15rem .6rem; border-radius: 999px; font-size: .76rem; font-weight: 700; }
        .rmp-pill--ok { background: #dcfce7; color: #166534; }
        .dark .rmp-pill--ok { background: rgba(21, 128, 61, .25); color: #86efac; }
        .rmp-pill--warn { background: #fef3c7; color: #b45309; }
        .dark .rmp-pill--warn { background: rgba(217, 119, 6, .25); color: #fcd34d; }
        .rmp-pill--muted { background: #e2e8f0; color: #475569; }
        .dark .rmp-pill--muted { background: #334155; color: #cbd5e1; }
    </style>

    <div class="rmp-status-card {{ $received ? 'rmp-status-card--ok' : 'rmp-status-card--muted' }}">
        <div class="rmp-status-label">{{ __('funds.rosca_fund_members.fields.has_received_payout') }}</div>
        <div class="rmp-status-val">
            <span class="rmp-pill {{ $received ? 'rmp-pill--ok' : 'rmp-pill--muted' }}">
                {{ $received ? __('funds.filters.received') : __('funds.filters.not_received') }}
            </span>
        </div>
    </div>

    <div class="rmp-status-card {{ $received ? ($hasAmount ? 'rmp-status-card--ok' : 'rmp-status-card--warn') : 'rmp-status-card--muted' }}">
        <div class="rmp-status-label">{{ __('funds.rosca_fund_members.fields.payout_amount') }}</div>
        <div class="rmp-status-val">
            @if (! $received)
                —
            @elseif ($hasAmount)
                {{ number_format((float) $record->payout_amount, 2) }} {{ $sar }}
            @else
                <span class="rmp-pill rmp-pill--warn">{{ __('funds.rosca_statement.labels.unsettled_legacy') }}</span>
            @endif
        </div>
    </div>

    <div class="rmp-status-card {{ $received ? '' : 'rmp-status-card--muted' }}">
        <div class="rmp-status-label">{{ __('funds.rosca_fund_members.fields.payout_date') }}</div>
        <div class="rmp-status-val" style="direction: ltr; unicode-bidi: isolate; text-align: right;">{{ $dateText }}</div>
    </div>
</div>
