<!DOCTYPE html>
<html dir="rtl" lang="{{ app()->getLocale() }}">
<head>
<meta charset="UTF-8">
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: 'dejavusans', sans-serif; direction: rtl; color: #0f172a; font-size: 8pt; line-height: 1.35; }

    .header { text-align: center; margin-bottom: 10px; padding-bottom: 7px; border-bottom: 2.5px solid #082c50; }
    .header h1 { font-size: 13.5pt; font-weight: bold; color: #082c50; margin-bottom: 3px; }
    .header p { font-size: 8.5pt; color: #475569; }

    .meta-box { background: #f8fafc; border: 1px solid #cbd5e1; border-right: 3.5px solid #082c50; padding: 6px 10px; margin-bottom: 10px; }
    .meta-box table { width: 100%; border-collapse: collapse; }
    .meta-box td { padding: 2.5px 6px; font-size: 7.8pt; color: #1e293b; }
    .meta-box td.label { font-weight: bold; color: #082c50; width: 105px; white-space: nowrap; }

    .cards-wrap { margin-bottom: 10px; }
    table.cards-row { width: 100%; border-collapse: collapse; margin-bottom: 4px; table-layout: fixed; }
    table.cards-row td { border: 1px solid #cbd5e1; padding: 5px 6px; text-align: center; vertical-align: middle; background: #ffffff; }
    table.cards-row td.card-label { background: #f1f5f9; font-weight: bold; color: #334155; font-size: 7pt; padding: 4px 5px; line-height: 1.25; }
    table.cards-row td.card-val { font-size: 8.8pt; font-weight: bold; color: #0f172a; padding: 5px 5px; }
    table.cards-row td.card-val.c-navy { color: #082c50; }
    table.cards-row td.card-val.c-emerald, table.cards-row td.card-val.c-green { color: #15803d; }
    table.cards-row td.card-val.c-teal, table.cards-row td.card-val.c-cyan, table.cards-row td.card-val.c-blue { color: #0369a1; }
    table.cards-row td.card-val.c-indigo { color: #3730a3; }
    table.cards-row td.card-val.c-amber { color: #b45309; }
    table.cards-row td.card-val.c-red, table.cards-row td.card-val.c-rose { color: #b91c1c; }
    table.cards-row td.card-label.top-navy { border-top: 2.5px solid #082c50; }
    table.cards-row td.card-label.top-emerald, table.cards-row td.card-label.top-green { border-top: 2.5px solid #15803d; }
    table.cards-row td.card-label.top-teal, table.cards-row td.card-label.top-cyan, table.cards-row td.card-label.top-blue { border-top: 2.5px solid #0284c7; }
    table.cards-row td.card-label.top-indigo { border-top: 2.5px solid #4338ca; }
    table.cards-row td.card-label.top-amber { border-top: 2.5px solid #d97706; }
    table.cards-row td.card-label.top-red, table.cards-row td.card-label.top-rose { border-top: 2.5px solid #be123c; }
    table.cards-row td.card-label.top-slate { border-top: 2.5px solid #64748b; }

    .section-title { font-size: 9.5pt; font-weight: bold; color: #082c50; margin: 11px 0 5px; padding: 3px 8px; background: #f1f5f9; border-right: 3.5px solid #082c50; }

    table.data-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; border: 1.5px solid #082c50; }
    table.data-table thead { display: table-header-group; }
    table.data-table tr { page-break-inside: avoid; }
    table.data-table th { background: #082c50; color: #ffffff; border: 1px solid #1e3a5f; padding: 4.5px 3px; font-size: 7pt; font-weight: bold; text-align: center; line-height: 1.25; }
    table.data-table td { border: 1px solid #cbd5e1; padding: 4px 3px; font-size: 7.2pt; text-align: center; color: #1e293b; background: #ffffff; }
    table.data-table tr.alt-row td { background: #f8fafc; }

    table.members-table tr.group-header-row th { padding: 4.5px 4px; font-size: 7.6pt; font-weight: bold; border-bottom: 1px solid #ffffff; }
    table.members-table th.grp-member { background: #082c50; color: #ffffff; border-color: #082c50; }
    table.members-table th.grp-subscriptions { background: #0f4c5c; color: #ffffff; border-color: #0f4c5c; }
    table.members-table th.grp-loans { background: #334155; color: #ffffff; border-color: #334155; }
    table.members-table th.grp-overdue { background: #9f1239; color: #ffffff; border-color: #9f1239; }
    table.members-table th.group-sep-head { border-right: 2px solid #ffffff; }

    table.members-table tr.sub-header-row th { padding: 4px 3px; font-size: 6.8pt; font-weight: bold; border: 1px solid #cbd5e1; border-bottom: 1.5px solid #64748b; }
    table.members-table th.sub-member { background: #e2e8f0; color: #082c50; }
    table.members-table th.sub-subscriptions { background: #e0f2fe; color: #0c4a6e; }
    table.members-table th.sub-loans { background: #eef2ff; color: #1e293b; }
    table.members-table th.sub-overdue { background: #ffe4e6; color: #881337; }
    table.members-table th.th-name { text-align: right; padding-right: 6px; }

    table.data-table th.group-sep,
    table.data-table td.group-sep { border-right: 1.5px solid #64748b; }

    table.data-table td.col-idx,
    table.data-table th.col-idx { width: 22px; color: #64748b; font-weight: bold; }
    table.data-table td.col-name { text-align: right; font-weight: bold; color: #0f172a; padding-right: 6px; padding-left: 6px; white-space: nowrap; }
    table.data-table td.col-nowrap { white-space: nowrap; color: #334155; }
    table.data-table td.col-num { white-space: nowrap; }
    table.data-table td.val-zero { color: #94a3b8; font-weight: normal; }
    table.data-table td.val-strong { color: #0f172a; font-weight: bold; }
    table.data-table td.val-paid { color: #15803d; font-weight: bold; }
    table.data-table td.val-overdue { background: #fef2f2; color: #b91c1c; font-weight: bold; }
    table.data-table td.empty-cell { padding: 10px; color: #64748b; font-style: italic; }

    table.data-table tr.total-row td { background: #e2e8f0; font-weight: bold; color: #082c50; border-top: 2px solid #082c50; border-bottom: 1.5px solid #082c50; padding: 4.5px 3px; font-size: 7.4pt; }
    table.data-table tr.total-row td.val-overdue { background: #fee2e2; color: #991b1b; }
    table.data-table tr.total-row td.val-paid { color: #166534; }
    table.data-table tr.total-row td.val-zero { color: #64748b; }

    .diag-box { background: #fffbeb; border: 1px solid #f59e0b; border-right: 3.5px solid #d97706; padding: 6px 8px; margin-bottom: 8px; font-size: 7.5pt; color: #92400e; }
    .footer { margin-top: 12px; text-align: center; font-size: 7pt; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 4px; }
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

    $validCards = array_values(array_filter($cards ?? [], fn ($k) => isset($allCards[$k])));
    $cardCount = count($validCards);
    if ($cardCount <= 5) {
        $cardsPerRow = max(1, $cardCount);
    } elseif ($cardCount % 5 === 0 || $cardCount === 9) {
        $cardsPerRow = 5;
    } elseif ($cardCount === 6) {
        $cardsPerRow = 3;
    } else {
        $cardsPerRow = 4;
    }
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

@if (! empty($validCards))
    <div class="cards-wrap">
        @foreach (array_chunk($validCards, $cardsPerRow) as $chunk)
            <table class="cards-row">
                <tr>
                    @foreach ($chunk as $cKey)
                        @php $color = $allCards[$cKey]['color'] ?? 'navy'; @endphp
                        <td class="card-label top-{{ $color }}">{{ $allCards[$cKey]['label'] }}</td>
                    @endforeach
                </tr>
                <tr>
                    @foreach ($chunk as $cKey)
                        @php
                            $val = $summary[$cKey] ?? 0;
                            $color = $allCards[$cKey]['color'] ?? 'navy';
                            $isZero = (float) $val == 0.0;
                        @endphp
                        <td class="card-val {{ $isZero ? 'val-zero' : 'c-'.$color }}">
                            {{ $allCards[$cKey]['format'] === 'money' ? number_format((float) $val, 2).' '.__('funds.print.sar') : number_format((int) $val) }}
                        </td>
                    @endforeach
                </tr>
            </table>
        @endforeach
    </div>
@endif

@if (in_array($filterType, ['all', 'members'], true) && ! empty($membersCols))
    <div class="section-title">{{ __('funds.loan_statement.sections.members') }} ({{ $data['members']->count() }})</div>
    @include('pdf.loan-funds.partials.members-table', [
        'rows' => $data['members'],
        'cols' => $membersCols,
        'defs' => $membersDefs,
    ])
@endif

@if (in_array($filterType, ['all', 'subscriptions'], true) && ! empty($subsCols))
    @php $visSubs = array_values(array_filter($subsCols, fn ($c) => isset($subsDefs[$c]))); @endphp
    <div class="section-title">{{ __('funds.loan_statement.sections.subscriptions') }} ({{ $data['subscriptions']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th class="col-idx">{{ __('funds.loan_statement.cols.index') }}</th>
                @foreach ($visSubs as $col)
                    <th>{{ $subsDefs[$col]['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['subscriptions'] as $i => $row)
                <tr class="{{ $i % 2 === 1 ? 'alt-row' : '' }}">
                    <td class="col-idx">{{ $i + 1 }}</td>
                    @foreach ($visSubs as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ $row[$col] }}</td>
                        @elseif ($col === 'amount')
                            @php $amt = (float) ($row[$col] ?? 0); @endphp
                            <td class="col-num {{ $amt == 0.0 ? 'val-zero' : 'val-paid' }}">{{ number_format($amt, 2) }}</td>
                        @elseif ($col === 'payment_status')
                            <td>{{ $row['payment_status_label'] }}</td>
                        @else
                            <td class="{{ in_array($col, ['voucher_number', 'payment_date', 'period_month'], true) ? 'col-nowrap' : '' }}">{{ $row[$col] ?: '—' }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($visSubs) + 1 }}" class="empty-cell">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
        @if ($data['subscriptions']->count() > 0 && in_array('amount', $visSubs, true))
            <tfoot>
                <tr class="total-row">
                    <td class="col-idx"></td>
                    @foreach ($visSubs as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ __('funds.print.totals') }} ({{ $data['subscriptions']->count() }})</td>
                        @elseif ($col === 'amount')
                            <td class="col-num val-paid">{{ number_format((float) $data['subscriptions']->sum('amount'), 2) }}</td>
                        @else
                            <td class="val-zero">—</td>
                        @endif
                    @endforeach
                </tr>
            </tfoot>
        @endif
    </table>
@endif

@if (in_array($filterType, ['all', 'loans'], true) && ! empty($loansCols))
    @php
        $visLoans = array_values(array_filter($loansCols, fn ($c) => isset($loansDefs[$c])));
        $loanMoneyCols = ['loan_amount', 'monthly_installment', 'paid_amount', 'remaining_amount'];
    @endphp
    <div class="section-title">{{ __('funds.loan_statement.sections.loans') }} ({{ $data['loans']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th class="col-idx">{{ __('funds.loan_statement.cols.index') }}</th>
                @foreach ($visLoans as $col)
                    <th>{{ $loansDefs[$col]['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['loans'] as $i => $row)
                <tr class="{{ $i % 2 === 1 ? 'alt-row' : '' }}">
                    <td class="col-idx">{{ $i + 1 }}</td>
                    @foreach ($visLoans as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ $row[$col] }}</td>
                        @elseif (in_array($col, $loanMoneyCols, true))
                            @php $amt = (float) ($row[$col] ?? 0); @endphp
                            <td class="col-num {{ $amt == 0.0 ? 'val-zero' : ($col === 'paid_amount' ? 'val-paid' : 'val-strong') }}">{{ number_format($amt, 2) }}</td>
                        @elseif ($col === 'status')
                            <td>{{ $row['status_label'] }}</td>
                        @else
                            <td class="{{ in_array($col, ['loan_number', 'loan_date', 'start_due_date'], true) ? 'col-nowrap' : '' }}">{{ $row[$col] ?: '—' }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($visLoans) + 1 }}" class="empty-cell">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
        @if ($data['loans']->count() > 0 && count(array_intersect($visLoans, ['loan_amount', 'paid_amount', 'remaining_amount'])) > 0)
            <tfoot>
                <tr class="total-row">
                    <td class="col-idx"></td>
                    @foreach ($visLoans as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ __('funds.print.totals') }} ({{ $data['loans']->count() }})</td>
                        @elseif (in_array($col, ['loan_amount', 'paid_amount', 'remaining_amount'], true))
                            <td class="col-num {{ $col === 'paid_amount' ? 'val-paid' : '' }}">{{ number_format((float) $data['loans']->sum($col), 2) }}</td>
                        @else
                            <td class="val-zero">—</td>
                        @endif
                    @endforeach
                </tr>
            </tfoot>
        @endif
    </table>
@endif

@if (in_array($filterType, ['all', 'loan_payments'], true) && ! empty($loanPaysCols))
    @php
        $visLoanPays = array_values(array_filter($loanPaysCols, fn ($c) => isset($loanPaysDefs[$c])));
        $lpMoneyCols = ['scheduled_amount', 'collected_amount', 'remaining_balance'];
    @endphp
    <div class="section-title">{{ __('funds.loan_statement.sections.loan_payments') }} ({{ $data['loan_payments']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th class="col-idx">{{ __('funds.loan_statement.cols.index') }}</th>
                @foreach ($visLoanPays as $col)
                    <th>{{ $loanPaysDefs[$col]['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['loan_payments'] as $i => $row)
                <tr class="{{ $i % 2 === 1 ? 'alt-row' : '' }}">
                    <td class="col-idx">{{ $i + 1 }}</td>
                    @foreach ($visLoanPays as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ $row[$col] }}</td>
                        @elseif (in_array($col, $lpMoneyCols, true))
                            @php $amt = (float) ($row[$col] ?? 0); @endphp
                            <td class="col-num {{ $amt == 0.0 ? 'val-zero' : ($col === 'collected_amount' ? 'val-paid' : '') }}">{{ number_format($amt, 2) }}</td>
                        @else
                            <td class="{{ in_array($col, ['voucher_number', 'loan_number', 'installment_date'], true) ? 'col-nowrap' : '' }}">{{ $row[$col] ?: '—' }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($visLoanPays) + 1 }}" class="empty-cell">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
        @if ($data['loan_payments']->count() > 0 && count(array_intersect($visLoanPays, ['scheduled_amount', 'collected_amount'])) > 0)
            <tfoot>
                <tr class="total-row">
                    <td class="col-idx"></td>
                    @foreach ($visLoanPays as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ __('funds.print.totals') }} ({{ $data['loan_payments']->count() }})</td>
                        @elseif (in_array($col, ['scheduled_amount', 'collected_amount'], true))
                            <td class="col-num {{ $col === 'collected_amount' ? 'val-paid' : '' }}">{{ number_format((float) $data['loan_payments']->sum($col), 2) }}</td>
                        @else
                            <td class="val-zero">—</td>
                        @endif
                    @endforeach
                </tr>
            </tfoot>
        @endif
    </table>
@endif

@if (in_array($filterType, ['all', 'overdue'], true) && ! empty($overdueCols))
    @php
        $visOverdue = array_values(array_filter($overdueCols, fn ($c) => isset($overdueDefs[$c])));
        $ovMoneyCols = ['due_amount', 'allocated_paid', 'overdue_balance'];
    @endphp
    <div class="section-title">{{ __('funds.loan_statement.sections.overdue') }} ({{ $data['overdue']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th class="col-idx">{{ __('funds.loan_statement.cols.index') }}</th>
                @foreach ($visOverdue as $col)
                    <th>{{ $overdueDefs[$col]['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['overdue'] as $i => $row)
                <tr class="{{ $i % 2 === 1 ? 'alt-row' : '' }}">
                    <td class="col-idx">{{ $i + 1 }}</td>
                    @foreach ($visOverdue as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ $row[$col] }}</td>
                        @elseif (in_array($col, $ovMoneyCols, true))
                            @php $amt = (float) ($row[$col] ?? 0); @endphp
                            <td class="col-num {{ $amt == 0.0 ? 'val-zero' : ($col === 'overdue_balance' ? 'val-overdue' : ($col === 'allocated_paid' ? 'val-paid' : '')) }}">{{ number_format($amt, 2) }}</td>
                        @elseif ($col === 'obligation_type')
                            <td>{{ $row['obligation_type_label'] }}</td>
                        @else
                            <td class="{{ in_array($col, ['reference', 'due_date'], true) ? 'col-nowrap' : '' }}">{{ $row[$col] ?: '—' }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($visOverdue) + 1 }}" class="empty-cell">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
        @if ($data['overdue']->count() > 0 && count(array_intersect($visOverdue, $ovMoneyCols)) > 0)
            <tfoot>
                <tr class="total-row">
                    <td class="col-idx"></td>
                    @foreach ($visOverdue as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ __('funds.print.totals') }} ({{ $data['overdue']->count() }})</td>
                        @elseif (in_array($col, $ovMoneyCols, true))
                            <td class="col-num {{ $col === 'overdue_balance' ? 'val-overdue' : ($col === 'allocated_paid' ? 'val-paid' : '') }}">{{ number_format((float) $data['overdue']->sum($col), 2) }}</td>
                        @else
                            <td class="val-zero">—</td>
                        @endif
                    @endforeach
                </tr>
            </tfoot>
        @endif
    </table>
@endif

<div class="footer">{{ __('funds.print.system_footer') }}</div>
</body>
</html>
