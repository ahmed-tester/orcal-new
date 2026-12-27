@php
    $sar = __('funds.print.sar');
    $summary = $preview['summary'] ?? [];
    $rows = $preview['rows'] ?? [];
    $conflicts = $preview['conflicts'] ?? [];
    $warnings = $preview['warnings'] ?? [];
@endphp

<div class="rmp-wrap" dir="rtl">
    <style>
        .rmp-wrap { font-size: .85rem; line-height: 1.55; color: #0f172a; display: flex; flex-direction: column; gap: 1rem; }
        .dark .rmp-wrap { color: #f1f5f9; }
        .rmp-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: .75rem; }
        .rmp-stat { background: #f8fafc; border: 1px solid #e2e8f0; border-top: 3px solid #082c50; border-radius: .75rem; padding: .75rem .9rem; }
        .dark .rmp-stat { background: #1e293b; border-color: #334155; border-top-color: #38bdf8; }
        .rmp-stat--emerald { border-top-color: #15803d; }
        .rmp-stat--sky { border-top-color: #0284c7; }
        .rmp-stat--indigo { border-top-color: #4f46e5; }
        .rmp-stat-label { font-size: .74rem; font-weight: 700; color: #64748b; margin-bottom: .35rem; }
        .dark .rmp-stat-label { color: #94a3b8; }
        .rmp-stat-val { font-size: .92rem; font-weight: 800; color: #0f172a; font-variant-numeric: tabular-nums; }
        .dark .rmp-stat-val { color: #f8fafc; }
        .rmp-alert-danger { border-radius: .75rem; padding: .85rem 1rem; font-size: .82rem; border: 1px solid #fca5a5; border-right: 4px solid #dc2626; background: #fef2f2; color: #991b1b; }
        .dark .rmp-alert-danger { background: rgba(185, 28, 28, .2); border-color: #dc2626; color: #fecaca; }
        .rmp-alert-danger ul { margin: .4rem 0 0; padding-inline-start: 1.25rem; list-style: disc; }
        .rmp-alert-warn { border-radius: .75rem; padding: .85rem 1rem; font-size: .82rem; border: 1px solid #fcd34d; border-right: 4px solid #d97706; background: #fffbeb; color: #92400e; }
        .dark .rmp-alert-warn { background: rgba(180, 83, 9, .18); border-color: #b45309; color: #fde68a; }
        .rmp-alert-warn ul { margin: .4rem 0 0; padding-inline-start: 1.25rem; list-style: disc; }
        .rmp-table-wrap { max-height: 270px; overflow: auto; border: 1px solid #cbd5e1; border-radius: .75rem; background: #fff; }
        .dark .rmp-table-wrap { border-color: #334155; background: #0f172a; }
        table.rmp-table { width: 100%; border-collapse: collapse; font-size: .78rem; }
        table.rmp-table th { position: sticky; top: 0; background: #082c50; color: #fff; padding: .6rem .65rem; font-weight: 700; text-align: right; white-space: nowrap; }
        .dark table.rmp-table th { background: #1e293b; color: #e2e8f0; }
        table.rmp-table td { padding: .55rem .65rem; border-bottom: 1px solid #e2e8f0; color: #1e293b; vertical-align: middle; }
        .dark table.rmp-table td { border-bottom-color: #1e293b; color: #e2e8f0; }
        table.rmp-table tbody tr:nth-child(even) td { background: #f8fafc; }
        .dark table.rmp-table tbody tr:nth-child(even) td { background: rgba(30, 41, 59, .45); }
        table.rmp-table tbody tr.is-conflict td { background: #fef2f2; color: #991b1b; }
        .dark table.rmp-table tbody tr.is-conflict td { background: rgba(185, 28, 28, .25); color: #fecaca; }
        table.rmp-table tbody tr.is-warn td { background: #fffbeb; color: #92400e; }
        .dark table.rmp-table tbody tr.is-warn td { background: rgba(180, 83, 9, .2); color: #fde68a; }
        table.rmp-table td.is-num { white-space: nowrap; font-variant-numeric: tabular-nums; }
        table.rmp-table td.is-bold { font-weight: 800; color: #082c50; }
        .dark table.rmp-table td.is-bold { color: #38bdf8; }
        .rmp-note { font-size: .78rem; color: #64748b; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: .65rem; padding: .6rem .85rem; }
        .dark .rmp-note { color: #94a3b8; background: #1e293b; border-color: #334155; }
        .rmp-badge-warn { display: inline-block; padding: .15rem .45rem; border-radius: 999px; font-size: .7rem; font-weight: 700; background: #fef3c7; color: #b45309; }
        .dark .rmp-badge-warn { background: rgba(217, 119, 6, .22); color: #fcd34d; }
    </style>

    <div class="rmp-grid">
        <div class="rmp-stat">
            <div class="rmp-stat-label">{{ __('funds.rosca_funds.preview.affected_members') }}</div>
            <div class="rmp-stat-val">{{ $preview['affected_count'] ?? 0 }} / {{ $preview['members_count'] ?? 0 }}</div>
        </div>
        <div class="rmp-stat rmp-stat--sky">
            <div class="rmp-stat-label">{{ __('funds.rosca_funds.preview.monthly_sum_change') }}</div>
            <div class="rmp-stat-val">
                {{ number_format((float) ($summary['old_monthly_sum'] ?? 0), 2) }} → {{ number_format((float) ($summary['new_monthly_sum'] ?? 0), 2) }} {{ $sar }}
            </div>
        </div>
        <div class="rmp-stat rmp-stat--indigo">
            <div class="rmp-stat-label">{{ __('funds.rosca_funds.preview.obligations_change') }}</div>
            <div class="rmp-stat-val">
                {{ number_format((float) ($summary['old_obligations'] ?? 0), 2) }} → {{ number_format((float) ($summary['new_obligations'] ?? 0), 2) }} {{ $sar }}
            </div>
        </div>
        <div class="rmp-stat rmp-stat--emerald">
            <div class="rmp-stat-label">{{ __('funds.rosca_funds.preview.collected_and_disbursed') }}</div>
            <div class="rmp-stat-val">
                {{ number_format((float) ($summary['total_collected'] ?? 0), 2) }} / {{ number_format((float) ($summary['total_disbursed'] ?? 0), 2) }} {{ $sar }}
            </div>
        </div>
    </div>

    @if (! empty($conflicts))
        <div class="rmp-alert-danger">
            <div style="font-weight: 800;">{{ __('funds.rosca_funds.preview.conflicts_heading') }}</div>
            <ul>
                @foreach ($conflicts as $conflict)
                    <li>{{ $conflict }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! empty($warnings))
        <div class="rmp-alert-warn">
            <div style="font-weight: 800;">{{ __('funds.rosca_funds.preview.warnings_heading') }}</div>
            <ul>
                @foreach ($warnings as $warning)
                    <li>{{ $warning }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! empty($rows))
        <div class="rmp-table-wrap">
            <table class="rmp-table">
                <thead>
                    <tr>
                        <th>{{ __('funds.rosca_statement.cols.member_name') }}</th>
                        <th>{{ __('funds.rosca_statement.cols.installments_count') }}</th>
                        <th>{{ __('funds.rosca_funds.preview.old_monthly') }}</th>
                        <th>{{ __('funds.rosca_funds.preview.new_monthly') }}</th>
                        <th>{{ __('funds.rosca_funds.preview.old_total') }}</th>
                        <th>{{ __('funds.rosca_funds.preview.new_total') }}</th>
                        <th>{{ __('funds.rosca_statement.cols.paid_amount') }}</th>
                        <th>{{ __('funds.rosca_statement.cols.payout_amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr class="{{ $row['has_conflict'] ? 'is-conflict' : (! empty($row['has_warning']) ? 'is-warn' : '') }}">
                            <td style="font-weight: 700;">{{ $row['full_name'] }}</td>
                            <td class="is-num">{{ $row['installments_count'] }}</td>
                            <td class="is-num">{{ number_format((float) $row['old_monthly'], 2) }}</td>
                            <td class="is-num is-bold">{{ number_format((float) $row['new_monthly'], 2) }}</td>
                            <td class="is-num">{{ number_format((float) $row['old_total'], 2) }}</td>
                            <td class="is-num is-bold">{{ number_format((float) $row['new_total'], 2) }}</td>
                            <td class="is-num">{{ number_format((float) $row['actual_paid'], 2) }}</td>
                            <td class="is-num">
                                @if ($row['payout_amount'] !== null)
                                    {{ number_format((float) $row['payout_amount'], 2) }}
                                @elseif ($row['has_received_payout'])
                                    <span class="rmp-badge-warn">{{ __('funds.rosca_statement.labels.unsettled_legacy') }}</span>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="rmp-note" style="text-align: center;">
            {{ __('funds.rosca_funds.preview.no_members') }}
        </div>
    @endif

    <div class="rmp-note">{{ __('funds.rosca_funds.preview.payments_and_payouts_preserved') }}</div>
</div>
