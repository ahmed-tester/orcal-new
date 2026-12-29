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
    table.cards-row td.card-val { font-size: 8.6pt; font-weight: bold; color: #0f172a; padding: 5px 5px; }
    table.cards-row td.card-val.c-navy { color: #082c50; }
    table.cards-row td.card-val.c-emerald { color: #15803d; }
    table.cards-row td.card-val.c-teal, table.cards-row td.card-val.c-blue { color: #0369a1; }
    table.cards-row td.card-val.c-indigo { color: #3730a3; }
    table.cards-row td.card-val.c-amber { color: #b45309; }
    table.cards-row td.card-val.c-slate { color: #334155; }
    table.cards-row td.card-label.top-navy { border-top: 2.5px solid #082c50; }
    table.cards-row td.card-label.top-emerald { border-top: 2.5px solid #15803d; }
    table.cards-row td.card-label.top-teal, table.cards-row td.card-label.top-blue { border-top: 2.5px solid #0284c7; }
    table.cards-row td.card-label.top-indigo { border-top: 2.5px solid #4338ca; }
    table.cards-row td.card-label.top-amber { border-top: 2.5px solid #d97706; }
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
    table.members-table th.grp-installments { background: #0f4c5c; color: #ffffff; border-color: #0f4c5c; }
    table.members-table th.grp-payout { background: #334155; color: #ffffff; border-color: #334155; }
    table.members-table th.group-sep-head { border-right: 2px solid #ffffff; }

    table.members-table tr.sub-header-row th { padding: 4px 3px; font-size: 6.8pt; font-weight: bold; border: 1px solid #cbd5e1; border-bottom: 1.5px solid #64748b; }
    table.members-table th.sub-member { background: #e2e8f0; color: #082c50; }
    table.members-table th.sub-installments { background: #e0f2fe; color: #0c4a6e; }
    table.members-table th.sub-payout { background: #eef2ff; color: #1e293b; }
    table.members-table th.th-name { text-align: right; padding-right: 6px; }

    table.data-table th.group-sep,
    table.data-table td.group-sep { border-right: 1.5px solid #64748b; }

    table.data-table td.col-idx,
    table.data-table th.col-idx { width: 22px; color: #64748b; font-weight: bold; }
    table.data-table td.col-turn { font-weight: bold; color: #082c50; background: #f1f5f9; }
    table.data-table td.col-name { text-align: right; font-weight: bold; color: #0f172a; padding-right: 6px; padding-left: 6px; white-space: nowrap; }
    table.data-table td.col-nowrap { white-space: nowrap; color: #334155; }
    table.data-table td.col-num { white-space: nowrap; }
    table.data-table td.val-zero { color: #94a3b8; font-weight: normal; }
    table.data-table td.val-strong { color: #0f172a; font-weight: bold; }
    table.data-table td.val-paid { color: #15803d; font-weight: bold; }
    table.data-table td.val-remaining { color: #b45309; font-weight: bold; }
    table.data-table td.val-pending { color: #64748b; }
    table.data-table td.empty-cell { padding: 10px; color: #64748b; font-style: italic; }

    table.data-table tr.total-row td { background: #e2e8f0; font-weight: bold; color: #082c50; border-top: 2px solid #082c50; border-bottom: 1.5px solid #082c50; padding: 4.5px 3px; font-size: 7.4pt; }
    table.data-table tr.total-row td.val-paid { color: #166534; }
    table.data-table tr.total-row td.val-remaining { color: #92400e; }
    table.data-table tr.total-row td.val-zero { color: #64748b; }

    .info-box { background: #eff6ff; border: 1px solid #93c5fd; border-right: 3.5px solid #2563eb; padding: 5px 8px; margin-bottom: 8px; font-size: 7.4pt; color: #1e3a8a; }
    .diag-box { background: #fffbeb; border: 1px solid #f59e0b; border-right: 3.5px solid #d97706; padding: 5px 8px; margin-bottom: 8px; font-size: 7.4pt; color: #92400e; }
    .footer { margin-top: 12px; text-align: center; font-size: 7pt; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 4px; }
</style>
</head>
<body>
@php
    $fund = $data['fund'];
    $summary = $data['summary'];
    $filters = $data['filters'];
    $memberMode = ! empty($data['selected_member']);
    $allCards = $memberMode ? \App\Services\Financial\Funds\RoscaFundStatementService::memberSummaryCards() : \App\Services\Financial\Funds\RoscaFundStatementService::summaryCards();
    $membersDefs = \App\Services\Financial\Funds\RoscaFundStatementService::membersColumns();
    $paymentsDefs = \App\Services\Financial\Funds\RoscaFundStatementService::paymentsColumns();
    $filterType = $filters['filter_type'];

    $cardColors = [
        'installment_type' => 'indigo',
        'total_pool_amount' => 'navy',
        'total_obligations' => 'indigo',
        'installments_count' => 'indigo',
        'monthly_installment' => 'blue',
        'members_count' => 'indigo',
        'start_date' => 'slate',
        'end_date' => 'slate',
        'total_collected' => 'emerald',
        'total_disbursed' => 'navy',
        'available_balance' => ($summary['available_balance'] ?? 0) < 0 ? 'amber' : 'teal',
        'total_remaining' => 'amber',
        'period_collected' => 'teal',
        'payouts_received' => 'navy',
        'member_installments_count' => 'slate',
        'member_paid_installments' => 'emerald',
        'member_remaining_installments' => 'amber',
        'member_monthly_installment' => 'blue',
        'member_total_obligation' => 'indigo',
        'member_total_paid' => 'emerald',
        'member_remaining' => 'amber',
        'member_overpayment' => 'teal',
        'member_payout_status' => 'navy',
        'member_payout_amount' => 'navy',
    ];

    $validCards = array_values(array_filter($cards ?? [], fn ($k) => isset($allCards[$k])));
    if ($memberMode) {
        $validCards = \App\Services\Financial\Funds\RoscaFundStatementService::visibleMemberCards($validCards, $filters['date_from'], $filters['date_to']);
    }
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
                @php
                    $formattedPeriodMonth = \App\Services\Financial\Funds\FundFilterOptions::formatExactMonthRange($filters['date_from'], $filters['date_to']);
                @endphp
                @if ($formattedPeriodMonth)
                    {{ $formattedPeriodMonth }}
                @else
                    {{ $filters['date_from'] ? __('funds.print.from').' '.$filters['date_from'] : __('funds.print.from_beginning') }}
                    {{ $filters['date_to'] ? ' '.__('funds.print.to').' '.$filters['date_to'] : ' '.__('funds.print.until_now') }}
                @endif
            </td>
            <td class="label">{{ __('funds.print.generated_at') }}:</td>
            <td>{{ now()->format('Y-m-d H:i') }}</td>
        </tr>
    </table>
</div>

@unless ($memberMode)
<div class="info-box">
    <strong>{{ __('funds.rosca_statement.sections.payout_notice_title') }}:</strong>
    @if (! ($summary['is_balance_reliable'] ?? true))
        {{ __('funds.rosca_statement.sections.payout_notice_unsettled', ['count' => $summary['unsettled_legacy_payouts_count'] ?? 0]) }}
    @else
        {{ __('funds.rosca_statement.sections.payout_notice_settled') }}
    @endif
</div>
@endunless

@if (! empty($data['diagnostics']))
    <div class="diag-box">
        <strong>{{ __('funds.rosca_statement.sections.diagnostics') }}:</strong>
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
                        @php $color = $cardColors[$cKey] ?? 'navy'; @endphp
                        <td class="card-label top-{{ $color }}">{{ $allCards[$cKey]['label'] }}</td>
                    @endforeach
                </tr>
                <tr>
                    @foreach ($chunk as $cKey)
                        @php
                            $color = $cardColors[$cKey] ?? 'navy';
                            $fmt = $allCards[$cKey]['format'] ?? 'text';
                            $val = $summary[$cKey] ?? ($fmt === 'nullable_money' ? null : 0);
                            $isZero = in_array($fmt, ['money', 'int'], true) && (float) $val == 0.0;
                        @endphp
                        <td class="card-val {{ $isZero ? 'val-zero' : 'c-'.$color }}">
                            @if ($fmt === 'nullable_money' && $val === null)
                                —
                            @elseif (in_array($fmt, ['money', 'nullable_money'], true))
                                {{ number_format((float) $val, 2).' '.__('funds.print.sar') }}
                            @elseif ($fmt === 'int')
                                {{ number_format((int) $val) }}
                            @else
                                {{ $val }}
                            @endif
                        </td>
                    @endforeach
                </tr>
            </table>
        @endforeach
        @if ($memberMode && in_array('member_total_paid', $validCards, true))
            <div>{{ __('funds.rosca_statement.cards.member_payment_progress') }}: {{ number_format($summary['member_payment_progress'], 1) }}%</div>
        @endif
    </div>
@endif

@if (in_array($filterType, ['all', 'members'], true) && ! empty($membersCols))
    <div class="section-title">{{ __('funds.rosca_statement.sections.members') }} ({{ $data['members']->count() }})</div>
    @include('pdf.rosca-funds.partials.members-table', [
        'rows' => $data['members'],
        'cols' => $membersCols,
        'defs' => $membersDefs,
    ])
@endif

@if (in_array($filterType, ['all', 'payments'], true) && ! empty($paymentsCols))
    @php
        $visPays = array_values(array_filter($paymentsCols, fn ($c) => isset($paymentsDefs[$c])));
        $payMoneyCols = ['scheduled_amount', 'paid_amount'];
    @endphp
    <div class="section-title">{{ __('funds.rosca_statement.sections.payments') }} ({{ $data['payments']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th class="col-idx">{{ __('funds.rosca_statement.cols.index') }}</th>
                @foreach ($visPays as $col)
                    <th>{{ $paymentsDefs[$col]['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($data['payments'] as $i => $row)
                <tr class="{{ $i % 2 === 1 ? 'alt-row' : '' }}">
                    <td class="col-idx">{{ $i + 1 }}</td>
                    @foreach ($visPays as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ $row[$col] }}</td>
                        @elseif (in_array($col, $payMoneyCols, true))
                            @php $amt = (float) ($row[$col] ?? 0); @endphp
                            <td class="col-num {{ $amt == 0.0 ? 'val-zero' : ($col === 'paid_amount' ? 'val-paid' : '') }}">{{ number_format($amt, 2) }}</td>
                        @elseif ($col === 'payment_status')
                            <td>{{ $row['payment_status_label'] }}</td>
                        @elseif ($col === 'is_bond_closed')
                            <td>{{ $row['is_bond_closed_label'] }}</td>
                        @else
                            <td class="{{ in_array($col, ['record_ref', 'period_month', 'payment_date'], true) ? 'col-nowrap' : '' }}">{{ $row[$col] ?: '—' }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($visPays) + 1 }}" class="empty-cell">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
        @if ($data['payments']->count() > 0 && count(array_intersect($visPays, $payMoneyCols)) > 0)
            <tfoot>
                <tr class="total-row">
                    <td class="col-idx"></td>
                    @foreach ($visPays as $col)
                        @if ($col === 'member_name')
                            <td class="col-name">{{ __('funds.print.totals') }} ({{ $data['payments']->count() }})</td>
                        @elseif (in_array($col, $payMoneyCols, true))
                            <td class="col-num {{ $col === 'paid_amount' ? 'val-paid' : '' }}">{{ number_format((float) $data['payments']->sum($col), 2) }}</td>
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
