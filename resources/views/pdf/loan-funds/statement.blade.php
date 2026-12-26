<!DOCTYPE html>
<html dir="rtl" lang="{{ app()->getLocale() }}">
<head>
<meta charset="UTF-8">
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: 'dejavusans', sans-serif; direction: rtl; color: #0f172a; font-size: 8pt; }
    .header { text-align: center; margin-bottom: 10px; padding-bottom: 6px; border-bottom: 2px solid #082c50; }
    .header h1 { font-size: 13pt; font-weight: bold; color: #082c50; margin-bottom: 3px; }
    .header p { font-size: 8.5pt; color: #475569; }
    .meta-box { background: #f8fafc; border: 1px solid #cbd5e1; padding: 6px 8px; margin-bottom: 10px; }
    .meta-box table { width: 100%; border-collapse: collapse; }
    .meta-box td { padding: 2px 5px; font-size: 7.8pt; }
    .meta-box td.label { font-weight: bold; color: #082c50; width: 110px; }
    .cards-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    .cards-table td { border: 1px solid #cbd5e1; padding: 5px; text-align: center; font-size: 7.6pt; }
    .cards-table td.label { background: #f1f5f9; font-weight: bold; color: #082c50; }
    .section-title { font-size: 9.5pt; font-weight: bold; color: #082c50; margin: 10px 0 5px; padding-bottom: 3px; border-bottom: 1px solid #cbd5e1; }
    table.data-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    table.data-table th { background: #f1f5f9; color: #0f172a; border: 1px solid #94a3b8; padding: 4px 3px; font-size: 7pt; font-weight: bold; text-align: center; }
    table.data-table td { border: 1px solid #94a3b8; padding: 3.5px 3px; font-size: 7.2pt; text-align: center; }
    .diag-box { background: #fffbeb; border: 1px solid #f59e0b; padding: 6px 8px; margin-bottom: 8px; font-size: 7.5pt; color: #92400e; }
    .footer { margin-top: 12px; text-align: center; font-size: 7pt; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 4px; }
</style>
</head>
<body>
@php
    $fund = $data['fund'];
    $summary = $data['summary'];
    $filters = $data['filters'];
    $allCards = \App\Services\Financial\Funds\LoanFundStatementService::summaryCards();
    $membersDefs = \App\Services\Financial\Funds\LoanFundStatementService::membersColumns();
    $subsDefs = \App\Services\Financial\Funds\LoanFundStatementService::subscriptionsColumns();
    $loansDefs = \App\Services\Financial\Funds\LoanFundStatementService::loansColumns();
    $loanPaysDefs = \App\Services\Financial\Funds\LoanFundStatementService::loanPaymentsColumns();
    $overdueDefs = \App\Services\Financial\Funds\LoanFundStatementService::overdueColumns();
    $filterType = $filters['filter_type'];
@endphp

<div class="header">
    <h1>{{ __('funds.loan_statement.title') }}</h1>
    <p>{{ $fund->fund_name }} ({{ $fund->fund_number }})</p>
</div>

<div class="meta-box">
    <table>
        <tr>
            <td class="label">{{ __('funds.loan_funds.fields.fund_name') }}:</td>
            <td>{{ $fund->fund_name }}</td>
            <td class="label">{{ __('funds.loan_funds.fields.fund_number') }}:</td>
            <td>{{ $fund->fund_number }}</td>
            <td class="label">{{ __('funds.loan_funds.fields.trustee_name') }}:</td>
            <td>{{ $fund->trustee_name ?? '—' }}</td>
        </tr>
        <tr>
            <td class="label">{{ __('funds.loan_statement.fields.member') }}:</td>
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

@if (! empty($data['diagnostics']))
    <div class="diag-box">
        <strong>{{ __('funds.loan_statement.sections.diagnostics') }}:</strong>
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
                    @if (isset($allCards[$cKey]))
                        <td class="label">{{ $allCards[$cKey]['label'] }}</td>
                    @endif
                @endforeach
            </tr>
            <tr>
                @foreach ($chunk as $cKey)
                    @if (isset($allCards[$cKey]))
                        @php $val = $summary[$cKey] ?? 0; @endphp
                        <td>
                            {{ $allCards[$cKey]['format'] === 'money' ? number_format((float) $val, 2).' '.__('funds.print.sar') : number_format((int) $val) }}
                        </td>
                    @endif
                @endforeach
            </tr>
        @endforeach
    </table>
@endif

@if (in_array($filterType, ['all', 'members'], true) && ! empty($membersCols))
    <div class="section-title">{{ __('funds.loan_statement.sections.members') }} ({{ $data['members']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.loan_statement.cols.index') }}</th>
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
                            <td>{{ in_array($col, ['monthly_installment', 'subscriptions_paid', 'subscriptions_remaining', 'loans_total', 'loans_paid', 'loans_remaining', 'overdue_amount'], true) ? number_format((float) $row[$col], 2) : $row[$col] }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($membersCols) + 1 }}">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

@if (in_array($filterType, ['all', 'subscriptions'], true) && ! empty($subsCols))
    <div class="section-title">{{ __('funds.loan_statement.sections.subscriptions') }} ({{ $data['subscriptions']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                @foreach ($subsCols as $col)
                    @if (isset($subsDefs[$col]))<th>{{ $subsDefs[$col]['label'] }}</th>@endif
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['subscriptions'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    @foreach ($subsCols as $col)
                        @if (isset($subsDefs[$col]))
                            <td>{{ $col === 'amount' ? number_format((float) $row[$col], 2) : ($col === 'payment_status' ? $row['payment_status_label'] : $row[$col]) }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($subsCols) + 1 }}">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

@if (in_array($filterType, ['all', 'loans'], true) && ! empty($loansCols))
    <div class="section-title">{{ __('funds.loan_statement.sections.loans') }} ({{ $data['loans']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                @foreach ($loansCols as $col)
                    @if (isset($loansDefs[$col]))<th>{{ $loansDefs[$col]['label'] }}</th>@endif
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['loans'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    @foreach ($loansCols as $col)
                        @if (isset($loansDefs[$col]))
                            <td>{{ in_array($col, ['loan_amount', 'monthly_installment', 'paid_amount', 'remaining_amount'], true) ? number_format((float) $row[$col], 2) : ($col === 'status' ? $row['status_label'] : $row[$col]) }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($loansCols) + 1 }}">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

@if (in_array($filterType, ['all', 'loan_payments'], true) && ! empty($loanPaysCols))
    <div class="section-title">{{ __('funds.loan_statement.sections.loan_payments') }} ({{ $data['loan_payments']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                @foreach ($loanPaysCols as $col)
                    @if (isset($loanPaysDefs[$col]))<th>{{ $loanPaysDefs[$col]['label'] }}</th>@endif
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['loan_payments'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    @foreach ($loanPaysCols as $col)
                        @if (isset($loanPaysDefs[$col]))
                            <td>{{ in_array($col, ['scheduled_amount', 'collected_amount', 'remaining_balance'], true) ? number_format((float) $row[$col], 2) : $row[$col] }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($loanPaysCols) + 1 }}">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

@if (in_array($filterType, ['all', 'overdue'], true) && ! empty($overdueCols))
    <div class="section-title">{{ __('funds.loan_statement.sections.overdue') }} ({{ $data['overdue']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                @foreach ($overdueCols as $col)
                    @if (isset($overdueDefs[$col]))<th>{{ $overdueDefs[$col]['label'] }}</th>@endif
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['overdue'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    @foreach ($overdueCols as $col)
                        @if (isset($overdueDefs[$col]))
                            <td>{{ in_array($col, ['due_amount', 'allocated_paid', 'overdue_balance'], true) ? number_format((float) $row[$col], 2) : ($col === 'obligation_type' ? $row['obligation_type_label'] : $row[$col]) }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($overdueCols) + 1 }}">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

<div class="footer">{{ __('funds.print.system_footer') }}</div>
</body>
</html>
