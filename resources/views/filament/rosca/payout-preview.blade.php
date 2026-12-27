@php
    $sar = __('funds.print.sar');
    $canPayout = (bool) ($preview['can_payout'] ?? false);
    $after = (float) ($preview['balance_after'] ?? 0);
@endphp

<div class="rmp-wrap" dir="rtl">
    <style>
        .rmp-wrap { font-size: .85rem; line-height: 1.55; color: #0f172a; display: flex; flex-direction: column; gap: 1rem; }
        .dark .rmp-wrap { color: #f1f5f9; }
        .rmp-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: .75rem; }
        .rmp-stat { background: #f8fafc; border: 1px solid #e2e8f0; border-top: 3px solid #082c50; border-radius: .75rem; padding: .8rem .95rem; }
        .dark .rmp-stat { background: #1e293b; border-color: #334155; border-top-color: #38bdf8; }
        .rmp-stat--emerald { border-top-color: #15803d; }
        .rmp-stat--blue { border-top-color: #1d4ed8; }
        .rmp-stat--danger { border-top-color: #dc2626; }
        .rmp-stat-label { font-size: .75rem; font-weight: 700; color: #64748b; margin-bottom: .35rem; }
        .dark .rmp-stat-label { color: #94a3b8; }
        .rmp-stat-val { font-size: 1.1rem; font-weight: 800; color: #0f172a; font-variant-numeric: tabular-nums; direction: ltr; unicode-bidi: isolate; text-align: right; }
        .dark .rmp-stat-val { color: #f8fafc; }
        .rmp-stat-val.is-emerald { color: #15803d; }
        .dark .rmp-stat-val.is-emerald { color: #4ade80; }
        .rmp-stat-val.is-blue { color: #1d4ed8; }
        .dark .rmp-stat-val.is-blue { color: #60a5fa; }
        .rmp-stat-val.is-danger { color: #dc2626; }
        .dark .rmp-stat-val.is-danger { color: #f87171; }
        .rmp-alert { border-radius: .75rem; padding: .85rem 1rem; font-size: .82rem; border: 1px solid #93c5fd; border-right: 4px solid #2563eb; background: #eff6ff; color: #1e3a8a; }
        .dark .rmp-alert { background: rgba(30, 58, 138, .25); border-color: #3b82f6; color: #bfdbfe; }
        .rmp-alert--danger { border-color: #fca5a5; border-right-color: #dc2626; background: #fef2f2; color: #991b1b; }
        .dark .rmp-alert--danger { background: rgba(185, 28, 28, .2); border-color: #dc2626; color: #fecaca; }
    </style>

    <div class="rmp-grid">
        <div class="rmp-stat">
            <div class="rmp-stat-label">{{ __('funds.rosca_fund_members.payout_modal.expected_payout') }}</div>
            <div class="rmp-stat-val">{{ number_format((float) ($preview['expected_payout'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rmp-stat rmp-stat--emerald">
            <div class="rmp-stat-label">{{ __('funds.rosca_fund_members.payout_modal.balance_before') }}</div>
            <div class="rmp-stat-val is-emerald">{{ number_format((float) ($preview['balance_before'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rmp-stat {{ $after < 0 ? 'rmp-stat--danger' : 'rmp-stat--blue' }}">
            <div class="rmp-stat-label">{{ __('funds.rosca_fund_members.payout_modal.balance_after') }}</div>
            <div class="rmp-stat-val {{ $after < 0 ? 'is-danger' : 'is-blue' }}">{{ number_format($after, 2) }} {{ $sar }}</div>
        </div>
    </div>

    @if (! $canPayout && ! empty($preview['blocking_reason']))
        <div class="rmp-alert rmp-alert--danger">
            {{ $preview['blocking_reason'] }}
        </div>
    @else
        <div class="rmp-alert">
            {{ __('funds.rosca_fund_members.payout_modal.confirm_note') }}
        </div>
    @endif
</div>
