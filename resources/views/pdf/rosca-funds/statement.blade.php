<!DOCTYPE html>
<html dir="rtl" lang="{{ app()->getLocale() }}">
<head>
<meta charset="UTF-8">
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: 'dejavusans', sans-serif; direction: rtl; color: #0f172a; font-size: 8pt; }
    .header { text-align: center; margin-bottom: 10px; padding-bottom: 6px; border-bottom: 2px solid #082c50; }
    .header h1 { font-size: 13pt; font-weight: bold; color: #082c50; margin-bottom: 3px; }
    .meta-box { background: #f8fafc; border: 1px solid #cbd5e1; padding: 6px 8px; margin-bottom: 10px; }
    .meta-box table { width: 100%; border-collapse: collapse; }
    .meta-box td { padding: 2px 5px; font-size: 7.8pt; }
    .meta-box td.label { font-weight: bold; color: #082c50; width: 110px; }
    .cards-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    .cards-table td { border: 1px solid #cbd5e1; padding: 5px; text-align: center; font-size: 7.6pt; }
    .cards-table td.label { background: #f1f5f9; font-weight: bold; color: #082c50; }
    .section-title { font-size: 9.5pt; font-weight: bold; color: #082c50; margin: 10px 0 5px; padding-bottom: 3px; border-bottom: 1px solid #cbd5e1; }
    table.data-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    table.data-table th { background: #f1f5f9; border: 1px solid #94a3b8; padding: 4px 3px; font-size: 7pt; font-weight: bold; text-align: center; }
    table.data-table td { border: 1px solid #94a3b8; padding: 3.5px 3px; font-size: 7.2pt; text-align: center; }
    .info-box { background: #eff6ff; border: 1px solid #93c5fd; padding: 5px 8px; margin-bottom: 8px; font-size: 7.4pt; color: #1e3a8a; }
    .diag-box { background: #fffbeb; border: 1px solid #f59e0b; padding: 5px 8px; margin-bottom: 8px; font-size: 7.4pt; color: #92400e; }
    .footer { margin-top: 12px; text-align: center; font-size: 7pt; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 4px; }
</style>
</head>
<body>
@php
    $fund = $data['fund'];
    $summary = $data['summary'];
    $filters = $data['filters'];
    $allCards = \App\Services\Financial\Funds\RoscaFundStatementService::summaryCards();
    $membersDefs = \App\Services\Financial\Funds\RoscaFundStatementService::membersColumns();
    $paymentsDefs = \App\Services\Financial\Funds\RoscaFundStatementService::paymentsColumns();
    $filterType = $filters['filter_type'];
@endphp

<div class="header">
    <h1>{{ __('funds.rosca_statement.title') }}</h1>
    <p>{{ $fund->fund_name }} ({{ $fund->fund_number }})</p>
</div>

<div class="meta-box">
    <table>
        <tr>
            <td class="label">{{ __('funds.rosca_funds.fields.fund_name') }}:</td>
            <td>{{ $fund->fund_name }}</td>
            <td class="label">{{ __('funds.rosca_funds.fields.start_date') }}:</td>
            <td>{{ $summary['start_date'] }}</td>
            <td class="label">{{ __('funds.rosca_funds.fields.end_date') }}:</td>
            <td>{{ $summary['end_date'] }}</td>
        </tr>
        <tr>
            <td class="label">{{ __('funds.rosca_statement.fields.member') }}:</td>
            <td>{{ $data['selected_member']?->full_name ?? __('funds.print.all_members') }}</td>
            <td class="label">{{ __('funds.print.period') }}:</td>
            <td>
                {{ $filters['date_from'] ? __('funds.print.from').' '.$filters['date_from'] : __('funds.print.from_beginning') }}
                {{ $filters['date_to'] ? ' '.__('funds.print.to').' '.$filters['date_to'] : ' '.__('funds.print.until_now') }}
            </td>
            <td class="label">{{ __('funds.print.generated_at') }}:</td>
            <td>{{ now()->format('Y-m-d H:i') }}</td>
        </tr>
    </table>
</div>

<div class="info-box">
    <strong>{{ __('funds.rosca_statement.sections.payout_notice_title') }}:</strong>
    {{ __('funds.rosca_statement.sections.payout_notice_body') }}
</div>

@if (! empty($data['diagnostics']))
    <div class="diag-box">
        <strong>{{ __('funds.rosca_statement.sections.diagnostics') }}:</strong>
        @foreach ($data['diagnostics'] as $msg)
            <div>• {{ $msg }}</div>
        @endforeach
    </div>
@endif

@if (! empty($cards))
    <table class="cards-table">
        @foreach (array_chunk($cards, 4) as $chunk)
            <tr>
                @foreach ($chunk as $cKey)
                    @if (isset($allCards[$cKey]))<td class="label">{{ $allCards[$cKey]['label'] }}</td>@endif
                @endforeach
            </tr>
            <tr>
                @foreach ($chunk as $cKey)
                    @if (isset($allCards[$cKey]))
                        @php $val = $summary[$cKey] ?? 0; @endphp
                        <td>
                            @if ($allCards[$cKey]['format'] === 'money')
                                {{ number_format((float) $val, 2).' '.__('funds.print.sar') }}
                            @elseif ($allCards[$cKey]['format'] === 'int')
                                {{ number_format((int) $val) }}
                            @else
                                {{ $val }}
                            @endif
                        </td>
                    @endif
                @endforeach
            </tr>
        @endforeach
    </table>
@endif

@if (in_array($filterType, ['all', 'members'], true) && ! empty($membersCols))
    <div class="section-title">{{ __('funds.rosca_statement.sections.members') }} ({{ $data['members']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.rosca_statement.cols.index') }}</th>
                @foreach ($membersCols as $col)
                    @if (isset($membersDefs[$col]))<th>{{ $membersDefs[$col]['label'] }}</th>@endif
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['members'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    @foreach ($membersCols as $col)
                        @if (isset($membersDefs[$col]))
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
                <tr><td colspan="{{ count($membersCols) + 1 }}">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

@if (in_array($filterType, ['all', 'payments'], true) && ! empty($paymentsCols))
    <div class="section-title">{{ __('funds.rosca_statement.sections.payments') }} ({{ $data['payments']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.rosca_statement.cols.index') }}</th>
                @foreach ($paymentsCols as $col)
                    @if (isset($paymentsDefs[$col]))<th>{{ $paymentsDefs[$col]['label'] }}</th>@endif
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['payments'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    @foreach ($paymentsCols as $col)
                        @if (isset($paymentsDefs[$col]))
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
                <tr><td colspan="{{ count($paymentsCols) + 1 }}">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

<div class="footer">{{ __('funds.print.system_footer') }}</div>
</body>
</html>
