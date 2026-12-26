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
    table.data-table { width: 100%; border-collapse: collapse; }
    table.data-table th { background: #f1f5f9; border: 1px solid #94a3b8; padding: 4px 3px; font-size: 7.2pt; font-weight: bold; text-align: center; }
    table.data-table td { border: 1px solid #94a3b8; padding: 4px 3px; font-size: 7.4pt; text-align: center; }
    .footer { margin-top: 12px; text-align: center; font-size: 7pt; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 4px; }
</style>
</head>
<body>
@php
    $fund = $data['fund'];
    $summary = $data['summary'];
    $defs = \App\Services\Financial\Funds\RoscaFundStatementService::membersColumns();
@endphp
<div class="header">
    <h1>{{ __('funds.rosca_statement.sections.members') }}</h1>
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
    </table>
</div>
<table class="data-table">
    <thead>
        <tr>
            <th>{{ __('funds.rosca_statement.cols.index') }}</th>
            @foreach ($columns as $col)
                @if (isset($defs[$col]))<th>{{ $defs[$col]['label'] }}</th>@endif
            @endforeach
        </tr>
    </thead>
    <tbody>
        @forelse ($data['members'] as $i => $row)
            <tr>
                <td>{{ $i + 1 }}</td>
                @foreach ($columns as $col)
                    @if (isset($defs[$col]))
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
            <tr><td colspan="{{ count($columns) + 1 }}">{{ __('funds.print.no_records') }}</td></tr>
        @endforelse
    </tbody>
</table>
<div class="footer">{{ __('funds.print.system_footer') }}</div>
</body>
</html>
