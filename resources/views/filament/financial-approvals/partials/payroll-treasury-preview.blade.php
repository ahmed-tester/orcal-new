@if($rows !== [])
    @once
        <style>
            .ptp-wrap {
                display: flex;
                flex-direction: column;
                gap: 0.9rem;
                font-size: 0.825rem;
                color: #0f172a;
            }
            .dark .ptp-wrap {
                color: #f1f5f9;
            }

            /* Summary Strip */
            .ptp-summary-grid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
                gap: 0.7rem;
            }
            .ptp-kpi {
                display: flex;
                flex-direction: column;
                gap: 0.25rem;
                padding: 0.7rem 0.9rem;
                border-radius: 0.75rem;
                background: #f8fafc;
                border: 1px solid #e2e8f0;
            }
            .dark .ptp-kpi {
                background: #1e293b;
                border-color: #334155;
            }
            .ptp-kpi-danger {
                background: #fef2f2;
                border-color: #fecaca;
            }
            .dark .ptp-kpi-danger {
                background: rgba(153, 27, 27, 0.2);
                border-color: rgba(248, 113, 113, 0.35);
            }
            .ptp-kpi-success {
                background: #ecfdf5;
                border-color: #a7f3d0;
            }
            .dark .ptp-kpi-success {
                background: rgba(6, 95, 70, 0.2);
                border-color: rgba(52, 211, 153, 0.35);
            }
            .ptp-kpi-label {
                font-size: 0.72rem;
                font-weight: 700;
                color: #64748b;
            }
            .dark .ptp-kpi-label {
                color: #94a3b8;
            }
            .ptp-kpi-val {
                font-size: 1.05rem;
                font-weight: 800;
                color: #0f172a;
                font-variant-numeric: tabular-nums;
            }
            .dark .ptp-kpi-val {
                color: #f8fafc;
            }
            .ptp-kpi-danger .ptp-kpi-val {
                color: #dc2626;
            }
            .dark .ptp-kpi-danger .ptp-kpi-val {
                color: #f87171;
            }
            .ptp-kpi-success .ptp-kpi-val {
                color: #059669;
            }
            .dark .ptp-kpi-success .ptp-kpi-val {
                color: #34d399;
            }

            /* Callout Notices */
            .ptp-notice {
                display: flex;
                align-items: flex-start;
                gap: 0.55rem;
                padding: 0.65rem 0.9rem;
                border-radius: 0.7rem;
                font-size: 0.785rem;
                line-height: 1.55;
                font-weight: 500;
            }
            .ptp-notice svg {
                width: 1.05rem;
                height: 1.05rem;
                flex-shrink: 0;
                margin-top: 0.15rem;
            }
            .ptp-notice-info {
                background: #eff6ff;
                border: 1px solid #bfdbfe;
                color: #1e40af;
            }
            .dark .ptp-notice-info {
                background: rgba(30, 58, 138, 0.25);
                border-color: rgba(59, 130, 246, 0.35);
                color: #93c5fd;
            }
            .ptp-notice-warning {
                background: #fffbeb;
                border: 1px solid #fde68a;
                color: #92400e;
            }
            .dark .ptp-notice-warning {
                background: rgba(146, 64, 14, 0.22);
                border-color: rgba(251, 191, 36, 0.35);
                color: #fcd34d;
            }
            .ptp-notice-muted {
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                color: #475569;
                font-size: 0.75rem;
            }
            .dark .ptp-notice-muted {
                background: #1e293b;
                border-color: #334155;
                color: #94a3b8;
            }

            /* Data Table */
            .ptp-table-wrap {
                overflow-x: auto;
                border-radius: 0.85rem;
                border: 1px solid #cbd5e1;
                background: #ffffff;
                box-shadow: 0 2px 8px -2px rgba(15, 23, 42, 0.06);
            }
            .dark .ptp-table-wrap {
                background: #111827;
                border-color: #334155;
            }
            .ptp-table {
                width: 100%;
                border-collapse: collapse;
                font-size: 0.8rem;
            }
            .ptp-table thead th {
                background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
                color: #ffffff;
                font-weight: 700;
                font-size: 0.75rem;
                padding: 0.72rem 0.75rem;
                text-align: center;
                white-space: nowrap;
                border-bottom: 2px solid #0f172a;
            }
            .ptp-table thead th:first-child {
                text-align: start;
                padding-inline-start: 1rem;
            }
            .ptp-table tbody tr {
                border-bottom: 1px solid #e2e8f0;
                transition: background-color 0.15s ease;
            }
            .dark .ptp-table tbody tr {
                border-bottom-color: #1f2937;
            }
            .ptp-table tbody tr:nth-child(even) {
                background: #f8fafc;
            }
            .dark .ptp-table tbody tr:nth-child(even) {
                background: rgba(30, 41, 59, 0.45);
            }
            .ptp-table tbody tr:hover {
                background: #eff6ff;
            }
            .dark .ptp-table tbody tr:hover {
                background: rgba(37, 99, 235, 0.12);
            }
            .ptp-table tbody tr:last-child {
                border-bottom: none;
            }
            .ptp-table tbody th,
            .ptp-table tbody td {
                padding: 0.68rem 0.75rem;
                vertical-align: middle;
                text-align: center;
            }
            .ptp-table tbody th {
                text-align: start;
                padding-inline-start: 1rem;
                font-weight: 700;
                color: #0f172a;
                min-width: 165px;
            }
            .dark .ptp-table tbody th {
                color: #f8fafc;
            }
            .ptp-table tfoot td,
            .ptp-table tfoot th {
                background: #f1f5f9;
                border-top: 2px solid #cbd5e1;
                padding: 0.72rem 0.75rem;
                font-weight: 800;
                color: #0f172a;
                text-align: center;
            }
            .ptp-table tfoot th {
                text-align: start;
                padding-inline-start: 1rem;
            }
            .dark .ptp-table tfoot td,
            .dark .ptp-table tfoot th {
                background: #1e293b;
                border-top-color: #475569;
                color: #f8fafc;
            }

            /* Numbers & Pills */
            .ptp-num {
                display: inline-block;
                direction: ltr;
                unicode-bidi: isolate;
                font-variant-numeric: tabular-nums;
                font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
                white-space: nowrap;
                font-weight: 600;
            }
            .ptp-num-strong {
                font-weight: 800;
                color: #0f172a;
            }
            .dark .ptp-num-strong {
                color: #f8fafc;
            }
            .ptp-num-danger {
                color: #dc2626;
                font-weight: 800;
            }
            .dark .ptp-num-danger {
                color: #f87171;
            }
            .ptp-num-success {
                color: #059669;
                font-weight: 800;
            }
            .dark .ptp-num-success {
                color: #34d399;
            }
            .ptp-num-warning {
                color: #d97706;
                font-weight: 700;
            }
            .dark .ptp-num-warning {
                color: #fbbf24;
            }
            .ptp-num-muted {
                color: #94a3b8;
                font-weight: 500;
            }

            .ptp-count-pill {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                min-width: 1.75rem;
                padding: 0.15rem 0.5rem;
                border-radius: 9999px;
                background: #e2e8f0;
                color: #1e293b;
                font-size: 0.75rem;
                font-weight: 800;
                font-variant-numeric: tabular-nums;
            }
            .dark .ptp-count-pill {
                background: #334155;
                color: #f8fafc;
            }

            .ptp-status-stack {
                display: inline-flex;
                flex-direction: column;
                align-items: center;
                gap: 0.3rem;
            }
            .ptp-badge {
                display: inline-flex;
                align-items: center;
                gap: 0.3rem;
                padding: 0.22rem 0.65rem;
                border-radius: 9999px;
                font-size: 0.72rem;
                font-weight: 700;
                white-space: nowrap;
                line-height: 1.3;
                border: 1px solid transparent;
            }
            .ptp-badge-success {
                background: #ecfdf5;
                color: #047857;
                border-color: #a7f3d0;
            }
            .dark .ptp-badge-success {
                background: rgba(6, 95, 70, 0.3);
                color: #6ee7b7;
                border-color: rgba(52, 211, 153, 0.4);
            }
            .ptp-badge-danger {
                background: #fef2f2;
                color: #b91c1c;
                border-color: #fecaca;
            }
            .dark .ptp-badge-danger {
                background: rgba(153, 27, 27, 0.3);
                color: #fca5a5;
                border-color: rgba(248, 113, 113, 0.4);
            }
            .ptp-badge-warning {
                background: #fffbeb;
                color: #b45309;
                border-color: #fde68a;
            }
            .dark .ptp-badge-warning {
                background: rgba(146, 64, 14, 0.3);
                color: #fcd34d;
                border-color: rgba(251, 191, 36, 0.4);
            }
        </style>
    @endonce

    @php
        $rowsCollection = collect($rows);
        $totalItems = $rowsCollection->sum('count');
        $totalRequired = (float) $rowsCollection->sum('required');
        $hasVisibleBalance = $rowsCollection->contains(fn ($r) => $r['balance'] !== null);
        $hasRestrictedBalance = $rowsCollection->contains(fn ($r) => $r['balance'] === null);
        $hasPendingRisk = $rowsCollection->contains('pending_risk', true);
        $totalOtherPending = $hasVisibleBalance ? (float) $rowsCollection->sum(fn ($r) => (float) ($r['other_pending'] ?? 0)) : null;
        $totalShortfall = $hasVisibleBalance ? (float) $rowsCollection->sum(fn ($r) => (float) ($r['shortfall'] ?? 0)) : null;
        $insufficientCount = $rowsCollection->where('sufficient', false)->count();
    @endphp

    <div class="ptp-wrap">
        {{-- Top Summary KPI Strip --}}
        <div class="ptp-summary-grid">
            <div class="ptp-kpi">
                <span class="ptp-kpi-label">{{ __('financial.payroll_treasury.count') }}</span>
                <span class="ptp-kpi-val">{{ $totalItems }}</span>
            </div>
            <div class="ptp-kpi">
                <span class="ptp-kpi-label">{{ __('financial.payroll_treasury.required') }}</span>
                <span class="ptp-kpi-val"><span dir="ltr" class="ptp-num">{{ number_format($totalRequired, 2) }}</span></span>
            </div>
            @if($hasVisibleBalance)
                <div class="ptp-kpi {{ $totalShortfall > 0 ? 'ptp-kpi-danger' : 'ptp-kpi-success' }}">
                    <span class="ptp-kpi-label">{{ __('financial.payroll_treasury.shortfall') }}</span>
                    <span class="ptp-kpi-val"><span dir="ltr" class="ptp-num">{{ number_format($totalShortfall, 2) }}</span></span>
                </div>
            @endif
            <div class="ptp-kpi {{ $insufficientCount > 0 ? 'ptp-kpi-danger' : 'ptp-kpi-success' }}">
                <span class="ptp-kpi-label">{{ __('financial.payroll_treasury.status') }}</span>
                <span class="ptp-kpi-val">
                    {{ $insufficientCount > 0 ? __('financial.payroll_treasury.insufficient') . " ({$insufficientCount}/{$rowsCollection->count()})" : __('financial.payroll_treasury.sufficient') }}
                </span>
            </div>
        </div>

        {{-- Snapshot Notice --}}
        <div class="ptp-notice ptp-notice-info">
            <x-heroicon-m-information-circle />
            <span>{{ __('financial.payroll_treasury.snapshot_notice') }}</span>
        </div>

        {{-- Companies Treasury Table --}}
        <div class="ptp-table-wrap">
            <table class="ptp-table">
                <thead>
                    <tr>
                        @foreach(['company', 'count', 'required', 'balance', 'other_pending', 'shortfall', 'after_payment', 'status'] as $column)
                            <th scope="col">{{ __('financial.payroll_treasury.' . $column) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $row)
                        <tr>
                            <th scope="row">{{ $row['company_name'] }}</th>
                            <td>
                                <span class="ptp-count-pill">{{ $row['count'] }}</span>
                            </td>
                            <td>
                                <span class="ptp-num ptp-num-strong">{{ number_format($row['required'], 2) }}</span>
                            </td>
                            <td>
                                @if($row['balance'] !== null)
                                    <span class="ptp-num {{ $row['balance'] < 0 ? 'ptp-num-danger' : ($row['sufficient'] ? 'ptp-num-success' : '') }}">
                                        {{ number_format($row['balance'], 2) }}
                                    </span>
                                @else
                                    <span class="ptp-num ptp-num-muted">—</span>
                                @endif
                            </td>
                            <td>
                                @if($row['other_pending'] !== null)
                                    <span class="ptp-num {{ $row['other_pending'] > 0 ? 'ptp-num-warning' : 'ptp-num-muted' }}">
                                        {{ number_format($row['other_pending'], 2) }}
                                    </span>
                                @else
                                    <span class="ptp-num ptp-num-muted">—</span>
                                @endif
                            </td>
                            <td>
                                @if($row['shortfall'] !== null)
                                    <span class="ptp-num {{ $row['shortfall'] > 0 ? 'ptp-num-danger' : 'ptp-num-muted' }}">
                                        {{ number_format($row['shortfall'], 2) }}
                                    </span>
                                @else
                                    <span class="ptp-num ptp-num-muted">—</span>
                                @endif
                            </td>
                            <td>
                                @if($row['after_payment'] !== null)
                                    <span class="ptp-num {{ $row['after_payment'] < 0 ? 'ptp-num-danger' : 'ptp-num-success' }}">
                                        {{ number_format($row['after_payment'], 2) }}
                                    </span>
                                @else
                                    <span class="ptp-num ptp-num-muted">—</span>
                                @endif
                            </td>
                            <td>
                                <div class="ptp-status-stack">
                                    <span class="ptp-badge {{ $row['sufficient'] ? 'ptp-badge-success' : 'ptp-badge-danger' }}">
                                        {{ __('financial.payroll_treasury.' . ($row['sufficient'] ? 'sufficient' : 'insufficient')) }}
                                    </span>
                                    @if($row['pending_risk'])
                                        <span class="ptp-badge ptp-badge-warning">
                                            {{ __('financial.payroll_treasury.pending_risk') }}
                                        </span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                @if($rowsCollection->count() > 1)
                    <tfoot>
                        <tr>
                            <th scope="row">{{ __('financial.payroll_treasury.total') }}</th>
                            <td><span class="ptp-count-pill">{{ $totalItems }}</span></td>
                            <td><span class="ptp-num ptp-num-strong">{{ number_format($totalRequired, 2) }}</span></td>
                            <td><span class="ptp-num ptp-num-muted">—</span></td>
                            <td>
                                @if($totalOtherPending !== null)
                                    <span class="ptp-num {{ $totalOtherPending > 0 ? 'ptp-num-warning' : 'ptp-num-muted' }}">{{ number_format($totalOtherPending, 2) }}</span>
                                @else
                                    <span class="ptp-num ptp-num-muted">—</span>
                                @endif
                            </td>
                            <td>
                                @if($totalShortfall !== null)
                                    <span class="ptp-num {{ $totalShortfall > 0 ? 'ptp-num-danger' : 'ptp-num-muted' }}">{{ number_format($totalShortfall, 2) }}</span>
                                @else
                                    <span class="ptp-num ptp-num-muted">—</span>
                                @endif
                            </td>
                            <td><span class="ptp-num ptp-num-muted">—</span></td>
                            <td></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        @if($hasRestrictedBalance)
            <div class="ptp-notice ptp-notice-muted">
                <x-heroicon-m-lock-closed />
                <span>{{ __('financial.payroll_treasury.restricted_notice') }}</span>
            </div>
        @endif

        @if($hasPendingRisk)
            <div class="ptp-notice ptp-notice-warning">
                <x-heroicon-m-exclamation-triangle />
                <span>{{ __('financial.payroll_treasury.pending_notice') }}</span>
            </div>
        @endif
    </div>
@endif
