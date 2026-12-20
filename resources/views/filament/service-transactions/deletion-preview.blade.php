@php
    $preview = $preview ?? [];
    $transactions = $preview['transactions'] ?? [];
    $counts = $preview['counts'] ?? [];
    $companyImpacts = $preview['company_impacts'] ?? [];
    $blockers = $preview['blockers'] ?? [];
@endphp

<style>
    .srv-del-wrap {
        display: flex;
        flex-direction: column;
        gap: 14px;
        font-size: 13px;
        line-height: 1.6;
        color: #1f2937;
    }
    .dark .srv-del-wrap {
        color: #e5e7eb;
    }
    .srv-del-alert {
        border-radius: 10px;
        padding: 12px 14px;
        border: 1px solid #fca5a5;
        background: #fef2f2;
        color: #991b1b;
    }
    .dark .srv-del-alert {
        border-color: rgba(239, 68, 68, 0.45);
        background: rgba(127, 29, 29, 0.25);
        color: #fecaca;
    }
    .srv-del-alert-title {
        font-weight: 700;
        font-size: 13.5px;
        margin-bottom: 4px;
    }
    .srv-del-blocker-box {
        border-radius: 10px;
        padding: 12px 14px;
        border: 1px solid #ef4444;
        background: #fee2e2;
        color: #7f1d1d;
    }
    .dark .srv-del-blocker-box {
        border-color: rgba(248, 113, 113, 0.6);
        background: rgba(153, 27, 27, 0.35);
        color: #fecaca;
    }
    .srv-del-blocker-list {
        margin: 6px 0 0;
        padding-inline-start: 18px;
        list-style: disc;
    }
    .srv-del-blocker-list li {
        margin-bottom: 4px;
    }
    .srv-del-stats {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 8px;
    }
    @media (max-width: 640px) {
        .srv-del-stats {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }
    .srv-del-stat-card {
        border-radius: 8px;
        border: 1px solid #e5e7eb;
        background: #f9fafb;
        padding: 8px 10px;
        text-align: center;
    }
    .dark .srv-del-stat-card {
        border-color: #374151;
        background: rgba(31, 41, 55, 0.7);
    }
    .srv-del-stat-label {
        font-size: 11.5px;
        color: #6b7280;
    }
    .dark .srv-del-stat-label {
        color: #9ca3af;
    }
    .srv-del-stat-value {
        margin-top: 2px;
        font-size: 16px;
        font-weight: 700;
        color: #111827;
    }
    .dark .srv-del-stat-value {
        color: #f9fafb;
    }
    .srv-del-table-box {
        border-radius: 10px;
        border: 1px solid #e5e7eb;
        overflow: hidden;
    }
    .dark .srv-del-table-box {
        border-color: #374151;
    }
    .srv-del-table-scroll {
        max-height: 190px;
        overflow-y: auto;
        overflow-x: auto;
    }
    .srv-del-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 12.5px;
    }
    .srv-del-table thead th {
        background: #f3f4f6;
        color: #374151;
        font-weight: 700;
        padding: 8px 12px;
        text-align: start;
        border-bottom: 1px solid #e5e7eb;
        white-space: nowrap;
    }
    .dark .srv-del-table thead th {
        background: #1f2937;
        color: #d1d5db;
        border-bottom-color: #374151;
    }
    .srv-del-table tbody td {
        padding: 8px 12px;
        border-bottom: 1px solid #f3f4f6;
        vertical-align: top;
    }
    .dark .srv-del-table tbody td {
        border-bottom-color: #374151;
    }
    .srv-del-table tbody tr:last-child td {
        border-bottom: none;
    }
    .srv-del-mono {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        direction: ltr;
        unicode-bidi: isolate;
        white-space: nowrap;
    }
    .srv-del-badge-ok {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 9999px;
        font-size: 11.5px;
        font-weight: 600;
        background: #dcfce7;
        color: #166534;
    }
    .dark .srv-del-badge-ok {
        background: rgba(22, 101, 52, 0.35);
        color: #86efac;
    }
    .srv-del-badge-err {
        display: inline-block;
        padding: 3px 8px;
        border-radius: 6px;
        font-size: 11.5px;
        font-weight: 600;
        background: #fee2e2;
        color: #991b1b;
    }
    .dark .srv-del-badge-err {
        background: rgba(153, 27, 27, 0.4);
        color: #fca5a5;
    }
    .srv-del-num-neg {
        color: #dc2626;
        font-weight: 700;
    }
    .srv-del-num-pos {
        color: #16a34a;
        font-weight: 700;
    }
</style>

<div class="srv-del-wrap">
    <div class="srv-del-alert">
        <div class="srv-del-alert-title">{{ __('services_tracking.permanent_deletion.warning_lead') }}</div>
        <div>{{ __('services_tracking.permanent_deletion.warning_body') }}</div>
    </div>

    @if (! empty($blockers))
        <div class="srv-del-blocker-box">
            <div class="srv-del-alert-title">{{ __('services_tracking.permanent_deletion.blockers_title') }}</div>
            <ul class="srv-del-blocker-list">
                @foreach ($blockers as $blocker)
                    <li>
                        @if (! empty($blocker['transaction_number']))
                            <strong>{{ $blocker['transaction_number'] }}:</strong>
                        @endif
                        {{ $blocker['message'] }}
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="srv-del-stats">
        <div class="srv-del-stat-card">
            <div class="srv-del-stat-label">{{ __('services_tracking.permanent_deletion.count_transactions') }}</div>
            <div class="srv-del-stat-value">{{ $counts['transactions'] ?? 0 }}</div>
        </div>
        <div class="srv-del-stat-card">
            <div class="srv-del-stat-label">{{ __('services_tracking.permanent_deletion.count_receipts') }}</div>
            <div class="srv-del-stat-value">{{ $counts['receipts'] ?? 0 }}</div>
        </div>
        <div class="srv-del-stat-card">
            <div class="srv-del-stat-label">{{ __('services_tracking.permanent_deletion.count_handovers') }}</div>
            <div class="srv-del-stat-value">{{ $counts['handovers'] ?? 0 }}</div>
        </div>
        <div class="srv-del-stat-card">
            <div class="srv-del-stat-label">{{ __('services_tracking.permanent_deletion.count_disbursements') }}</div>
            <div class="srv-del-stat-value">{{ $counts['disbursements'] ?? 0 }}</div>
        </div>
        <div class="srv-del-stat-card">
            <div class="srv-del-stat-label">{{ __('services_tracking.permanent_deletion.count_invoices') }}</div>
            <div class="srv-del-stat-value">{{ $counts['invoices'] ?? 0 }}</div>
        </div>
        <div class="srv-del-stat-card">
            <div class="srv-del-stat-label">{{ __('services_tracking.permanent_deletion.count_debts') }}</div>
            <div class="srv-del-stat-value">{{ $counts['debts'] ?? 0 }}</div>
        </div>
        <div class="srv-del-stat-card">
            <div class="srv-del-stat-label">{{ __('services_tracking.permanent_deletion.count_suspense') }}</div>
            <div class="srv-del-stat-value">{{ $counts['suspense_amounts'] ?? 0 }}</div>
        </div>
        <div class="srv-del-stat-card">
            <div class="srv-del-stat-label">{{ __('services_tracking.permanent_deletion.count_tasks') }}</div>
            <div class="srv-del-stat-value">{{ $counts['open_tasks'] ?? 0 }}</div>
        </div>
    </div>

    @if (! empty($companyImpacts))
        <div class="srv-del-table-box">
            <div class="srv-del-table-scroll">
                <table class="srv-del-table">
                    <thead>
                        <tr>
                            <th>{{ __('services_tracking.permanent_deletion.col_company') }}</th>
                            <th>{{ __('services_tracking.permanent_deletion.col_treasury_delta') }}</th>
                            <th>{{ __('services_tracking.permanent_deletion.col_custody_delta') }}</th>
                            <th>{{ __('services_tracking.permanent_deletion.col_receivables_delta') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($companyImpacts as $impact)
                            @php
                                $tDelta = (float) ($impact['treasury_delta'] ?? 0);
                                $cDelta = (float) ($impact['custody_delta'] ?? 0);
                                $rDelta = (float) ($impact['receivables_delta'] ?? 0);
                            @endphp
                            <tr>
                                <td><strong>{{ $impact['company_name'] }}</strong></td>
                                <td class="srv-del-mono {{ $tDelta < 0 ? 'srv-del-num-neg' : ($tDelta > 0 ? 'srv-del-num-pos' : '') }}">
                                    {{ number_format($tDelta, 2) }}
                                </td>
                                <td class="srv-del-mono {{ $cDelta < 0 ? 'srv-del-num-neg' : ($cDelta > 0 ? 'srv-del-num-pos' : '') }}">
                                    {{ number_format($cDelta, 2) }}
                                </td>
                                <td class="srv-del-mono {{ $rDelta < 0 ? 'srv-del-num-neg' : ($rDelta > 0 ? 'srv-del-num-pos' : '') }}">
                                    {{ number_format($rDelta, 2) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if (! empty($transactions))
        <div class="srv-del-table-box">
            <div class="srv-del-table-scroll">
                <table class="srv-del-table">
                    <thead>
                        <tr>
                            <th>{{ __('services_tracking.permanent_deletion.col_tx_number') }}</th>
                            <th>{{ __('services_tracking.permanent_deletion.col_company') }}</th>
                            <th>{{ __('services_tracking.permanent_deletion.col_amount') }}</th>
                            <th>{{ __('services_tracking.permanent_deletion.col_status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($transactions as $tx)
                            <tr>
                                <td class="srv-del-mono"><strong>{{ $tx['transaction_number'] }}</strong></td>
                                <td>{{ $tx['company_name'] }}</td>
                                <td class="srv-del-mono">{{ number_format((float) ($tx['total_amount'] ?? 0), 2) }}</td>
                                <td>
                                    @if (! empty($tx['blockers']))
                                        <span class="srv-del-badge-err">{{ implode(' | ', $tx['blockers']) }}</span>
                                    @else
                                        <span class="srv-del-badge-ok">{{ __('services_tracking.permanent_deletion.status_ready') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
