@php
    $preview = $preview ?? [];
    $records = $preview['records'] ?? [];
    $counts = $preview['counts'] ?? [];
    $companyImpacts = $preview['company_impacts'] ?? [];
    $survivingCounterparts = $preview['surviving_counterparts'] ?? [];
    $blockers = $preview['blockers'] ?? [];
@endphp

<style>
    .pr-del-wrap {
        display: flex;
        flex-direction: column;
        gap: 14px;
        font-size: 13px;
        line-height: 1.6;
        color: #1f2937;
    }
    .dark .pr-del-wrap {
        color: #e5e7eb;
    }
    .pr-del-alert {
        border-radius: 10px;
        padding: 12px 14px;
        border: 1px solid #fca5a5;
        background: #fef2f2;
        color: #991b1b;
    }
    .dark .pr-del-alert {
        border-color: rgba(239, 68, 68, 0.45);
        background: rgba(127, 29, 29, 0.25);
        color: #fecaca;
    }
    .pr-del-alert-title {
        font-weight: 700;
        font-size: 13.5px;
        margin-bottom: 4px;
    }
    .pr-del-note {
        margin-top: 6px;
        font-size: 12px;
        opacity: 0.92;
    }
    .pr-del-blocker-box {
        border-radius: 10px;
        padding: 12px 14px;
        border: 1px solid #ef4444;
        background: #fee2e2;
        color: #7f1d1d;
    }
    .dark .pr-del-blocker-box {
        border-color: rgba(248, 113, 113, 0.6);
        background: rgba(153, 27, 27, 0.35);
        color: #fecaca;
    }
    .pr-del-blocker-list {
        margin: 6px 0 0;
        padding-inline-start: 18px;
        list-style: disc;
    }
    .pr-del-blocker-list li {
        margin-bottom: 4px;
    }
    .pr-del-stats {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 8px;
    }
    @media (max-width: 640px) {
        .pr-del-stats {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }
    .pr-del-stat-card {
        border-radius: 8px;
        border: 1px solid #e5e7eb;
        background: #f9fafb;
        padding: 8px 10px;
        text-align: center;
    }
    .dark .pr-del-stat-card {
        border-color: #374151;
        background: rgba(31, 41, 55, 0.7);
    }
    .pr-del-stat-label {
        font-size: 11.5px;
        color: #6b7280;
    }
    .dark .pr-del-stat-label {
        color: #9ca3af;
    }
    .pr-del-stat-value {
        margin-top: 2px;
        font-size: 16px;
        font-weight: 700;
        color: #111827;
    }
    .dark .pr-del-stat-value {
        color: #f9fafb;
    }
    .pr-del-section-title {
        font-weight: 700;
        font-size: 12.5px;
        color: #374151;
        margin-bottom: 6px;
    }
    .dark .pr-del-section-title {
        color: #d1d5db;
    }
    .pr-del-table-box {
        border-radius: 10px;
        border: 1px solid #e5e7eb;
        overflow: hidden;
    }
    .dark .pr-del-table-box {
        border-color: #374151;
    }
    .pr-del-table-scroll {
        max-height: 210px;
        overflow-y: auto;
        overflow-x: auto;
    }
    .pr-del-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 12.5px;
    }
    .pr-del-table thead th {
        background: #f3f4f6;
        color: #374151;
        font-weight: 700;
        padding: 8px 12px;
        text-align: start;
        border-bottom: 1px solid #e5e7eb;
        white-space: nowrap;
    }
    .dark .pr-del-table thead th {
        background: #1f2937;
        color: #d1d5db;
        border-bottom-color: #374151;
    }
    .pr-del-table tbody td {
        padding: 8px 12px;
        border-bottom: 1px solid #f3f4f6;
        vertical-align: top;
    }
    .dark .pr-del-table tbody td {
        border-bottom-color: #374151;
    }
    .pr-del-table tbody tr:last-child td {
        border-bottom: none;
    }
    .pr-del-mono {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        direction: ltr;
        unicode-bidi: isolate;
        white-space: nowrap;
    }
    .pr-del-badge-ok {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 9999px;
        font-size: 11.5px;
        font-weight: 600;
        background: #dcfce7;
        color: #166534;
    }
    .dark .pr-del-badge-ok {
        background: rgba(22, 101, 52, 0.35);
        color: #86efac;
    }
    .pr-del-badge-err {
        display: inline-block;
        padding: 3px 8px;
        border-radius: 6px;
        font-size: 11.5px;
        font-weight: 600;
        background: #fee2e2;
        color: #991b1b;
    }
    .dark .pr-del-badge-err {
        background: rgba(153, 27, 27, 0.4);
        color: #fca5a5;
    }
    .pr-del-badge-warn {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 9999px;
        font-size: 11.5px;
        font-weight: 600;
        background: #fef3c7;
        color: #92400e;
    }
    .dark .pr-del-badge-warn {
        background: rgba(146, 64, 14, 0.35);
        color: #fde68a;
    }
    .pr-del-num-neg {
        color: #dc2626;
        font-weight: 700;
    }
    .pr-del-num-pos {
        color: #16a34a;
        font-weight: 700;
    }
</style>

<div class="pr-del-wrap">
    <div class="pr-del-alert">
        <div class="pr-del-alert-title">{{ __('finance.payroll_records.permanent_deletion.warning_lead') }}</div>
        <div>{{ __('finance.payroll_records.permanent_deletion.warning_body') }}</div>
        <div class="pr-del-note">{{ __('finance.payroll_records.permanent_deletion.ledger_only_note') }}</div>
    </div>

    @if (! empty($blockers))
        <div class="pr-del-blocker-box">
            <div class="pr-del-alert-title">{{ __('finance.payroll_records.permanent_deletion.blockers_title') }}</div>
            <ul class="pr-del-blocker-list">
                @foreach ($blockers as $blocker)
                    <li>
                        @if (! empty($blocker['record_number']))
                            <strong>{{ $blocker['record_number'] }}:</strong>
                        @endif
                        {{ $blocker['message'] }}
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="pr-del-stats">
        <div class="pr-del-stat-card">
            <div class="pr-del-stat-label">{{ __('finance.payroll_records.permanent_deletion.count_records') }}</div>
            <div class="pr-del-stat-value">{{ $counts['records'] ?? ($preview['record_count'] ?? 0) }}</div>
        </div>
        <div class="pr-del-stat-card">
            <div class="pr-del-stat-label">{{ __('finance.payroll_records.permanent_deletion.count_payments') }}</div>
            <div class="pr-del-stat-value">{{ $counts['payments'] ?? 0 }}</div>
        </div>
        <div class="pr-del-stat-card">
            <div class="pr-del-stat-label">{{ __('finance.payroll_records.permanent_deletion.count_receipts') }}</div>
            <div class="pr-del-stat-value">{{ $counts['receipts'] ?? 0 }}</div>
        </div>
        <div class="pr-del-stat-card">
            <div class="pr-del-stat-label">{{ __('finance.payroll_records.permanent_deletion.count_handovers') }}</div>
            <div class="pr-del-stat-value">{{ $counts['handovers'] ?? 0 }}</div>
        </div>
        <div class="pr-del-stat-card">
            <div class="pr-del-stat-label">{{ __('finance.payroll_records.permanent_deletion.count_approval_items') }}</div>
            <div class="pr-del-stat-value">{{ $counts['approval_items'] ?? 0 }}</div>
        </div>
        <div class="pr-del-stat-card">
            <div class="pr-del-stat-label">{{ __('finance.payroll_records.permanent_deletion.count_deductions_reversed') }}</div>
            <div class="pr-del-stat-value">{{ $counts['deductions_to_reverse'] ?? 0 }}</div>
        </div>
        <div class="pr-del-stat-card">
            <div class="pr-del-stat-label">{{ __('finance.payroll_records.permanent_deletion.count_deductions_cancelled') }}</div>
            <div class="pr-del-stat-value">{{ $counts['deductions_to_cancel'] ?? 0 }}</div>
        </div>
        <div class="pr-del-stat-card">
            <div class="pr-del-stat-label">{{ __('finance.payroll_records.permanent_deletion.count_suspense') }}</div>
            <div class="pr-del-stat-value">{{ $counts['suspense_amounts'] ?? 0 }}</div>
        </div>
    </div>

    @if (! empty($companyImpacts))
        <div>
            <div class="pr-del-section-title">{{ __('finance.payroll_records.permanent_deletion.treasury_section_title') }}</div>
            <div class="pr-del-table-box">
                <div class="pr-del-table-scroll">
                    <table class="pr-del-table">
                        <thead>
                            <tr>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_company') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_balance_before') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_incoming') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_outgoing') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_balance_after') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($companyImpacts as $impact)
                                @php
                                    $incoming = (float) ($impact['incoming'] ?? 0);
                                    $outgoing = (float) ($impact['outgoing'] ?? 0);
                                    $after = (float) ($impact['balance_after'] ?? 0);
                                @endphp
                                <tr>
                                    <td><strong>{{ $impact['company_name'] }}</strong></td>
                                    <td class="pr-del-mono">{{ number_format((float) ($impact['balance_before'] ?? 0), 2) }}</td>
                                    <td class="pr-del-mono {{ $incoming > 0 ? 'pr-del-num-pos' : '' }}">
                                        {{ $incoming > 0 ? '+' : '' }}{{ number_format($incoming, 2) }}
                                    </td>
                                    <td class="pr-del-mono {{ $outgoing > 0 ? 'pr-del-num-neg' : '' }}">
                                        {{ $outgoing > 0 ? '-' : '' }}{{ number_format($outgoing, 2) }}
                                    </td>
                                    <td class="pr-del-mono {{ $after < 0 ? 'pr-del-num-neg' : '' }}">
                                        <strong>{{ number_format($after, 2) }}</strong>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif

    @if (! empty($survivingCounterparts))
        <div>
            <div class="pr-del-section-title">{{ __('finance.payroll_records.permanent_deletion.counterparts_section_title') }}</div>
            <div class="pr-del-table-box">
                <div class="pr-del-table-scroll">
                    <table class="pr-del-table">
                        <thead>
                            <tr>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_record_number') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_type') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_employee') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_effective_net_change') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_remaining_change') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($survivingCounterparts as $cp)
                                <tr>
                                    <td class="pr-del-mono"><strong>{{ $cp['record_number'] }}</strong></td>
                                    <td>
                                        <span class="pr-del-badge-warn">
                                            {{ __('finance.payroll_records.fields.operation_types.' . $cp['operation_type']) }}
                                        </span>
                                    </td>
                                    <td>{{ $cp['employee_name'] }}</td>
                                    <td class="pr-del-mono">
                                        {{ number_format((float) $cp['effective_net_before'], 2) }} → <strong>{{ number_format((float) $cp['effective_net_after'], 2) }}</strong>
                                    </td>
                                    <td class="pr-del-mono">
                                        {{ number_format((float) $cp['remaining_before'], 2) }} → <strong>{{ number_format((float) $cp['remaining_after'], 2) }}</strong>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif

    @if (! empty($records))
        <div>
            <div class="pr-del-section-title">{{ __('finance.payroll_records.permanent_deletion.records_section_title') }}</div>
            <div class="pr-del-table-box">
                <div class="pr-del-table-scroll">
                    <table class="pr-del-table">
                        <thead>
                            <tr>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_record_number') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_type') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_employee') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_month') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_net_amount') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_paid_amount') }}</th>
                                <th>{{ __('finance.payroll_records.permanent_deletion.col_status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($records as $rec)
                                <tr>
                                    <td class="pr-del-mono"><strong>{{ $rec['record_number'] }}</strong></td>
                                    <td>{{ __('finance.payroll_records.fields.operation_types.' . $rec['operation_type']) }}</td>
                                    <td>{{ $rec['employee_name'] }}</td>
                                    <td class="pr-del-mono">{{ $rec['payroll_month'] }}</td>
                                    <td class="pr-del-mono">{{ number_format((float) ($rec['net_amount'] ?? 0), 2) }}</td>
                                    <td class="pr-del-mono">{{ number_format((float) ($rec['paid_amount'] ?? 0), 2) }}</td>
                                    <td>
                                        @if (! empty($rec['blockers']))
                                            <span class="pr-del-badge-err">{{ implode(' | ', $rec['blockers']) }}</span>
                                        @else
                                            <span class="pr-del-badge-ok">{{ __('finance.payroll_records.permanent_deletion.status_ready') }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif
</div>
