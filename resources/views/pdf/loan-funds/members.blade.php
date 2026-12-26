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

    .footer { margin-top: 12px; text-align: center; font-size: 7pt; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 4px; }
</style>
</head>
<body>
@php
    $fund = $data['fund'];
    $defs = \App\Services\Financial\Funds\LoanFundStatementService::membersColumns();
@endphp
<div class="header">
    <h1>{{ __('funds.loan_statement.sections.members') }}</h1>
    <p>{{ $fund->fund_name }} ({{ $fund->fund_number }})</p>
</div>
<div class="meta-box">
    <table>
        <tr>
            <td class="label">{{ __('funds.loan_funds.fields.fund_name') }}:</td>
            <td>{{ $fund->fund_name }}</td>
            <td class="label">{{ __('funds.loan_statement.cards.members_count') }}:</td>
            <td>{{ $data['members']->count() }}</td>
            <td class="label">{{ __('funds.print.generated_at') }}:</td>
            <td>{{ now()->format('Y-m-d H:i') }}</td>
        </tr>
    </table>
</div>

@include('pdf.loan-funds.partials.members-table', [
    'rows' => $data['members'],
    'cols' => $columns,
    'defs' => $defs,
])

<div class="footer">{{ __('funds.print.system_footer') }}</div>
</body>
</html>
