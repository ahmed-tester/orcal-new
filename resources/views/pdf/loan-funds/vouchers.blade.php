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
    .section-title { font-size: 9.5pt; font-weight: bold; color: #082c50; margin: 10px 0 5px; border-bottom: 1px solid #cbd5e1; padding-bottom: 2px; }
    table.data-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    table.data-table th { background: #f1f5f9; border: 1px solid #94a3b8; padding: 4px 3px; font-size: 7.2pt; font-weight: bold; text-align: center; }
    table.data-table td { border: 1px solid #94a3b8; padding: 4px 3px; font-size: 7.4pt; text-align: center; }
    .footer { margin-top: 12px; text-align: center; font-size: 7pt; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 4px; }
</style>
</head>
<body>
@php
    $fund = $data['fund'];
    $filters = $data['filters'];
@endphp
<div class="header">
    <h1>{{ __('funds.loan_statement.vouchers_titles.'.$type) }}</h1>
    <p>{{ $fund->fund_name }} ({{ $fund->fund_number }})</p>
</div>
<div class="meta-box">
    <table>
        <tr>
            <td class="label">{{ __('funds.loan_funds.fields.fund_name') }}:</td>
            <td>{{ $fund->fund_name }}</td>
            <td class="label">{{ __('funds.loan_statement.fields.member') }}:</td>
            <td>{{ $data['selected_member']?->full_name ?? __('funds.print.all_members') }}</td>
            <td class="label">{{ __('funds.print.generated_at') }}:</td>
            <td>{{ now()->format('Y-m-d H:i') }}</td>
        </tr>
    </table>
</div>

@if (in_array($type, ['all', 'subscriptions'], true))
    <div class="section-title">{{ __('funds.loan_statement.sections.subscriptions') }} ({{ $data['subscriptions']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                <th>{{ __('funds.loan_statement.cols.voucher_number') }}</th>
                <th>{{ __('funds.loan_statement.cols.member_name') }}</th>
                <th>{{ __('funds.loan_statement.cols.payment_date') }}</th>
                <th>{{ __('funds.loan_statement.cols.period_month') }}</th>
                <th>{{ __('funds.loan_statement.cols.installment_order') }}</th>
                <th>{{ __('funds.loan_statement.cols.amount') }}</th>
                <th>{{ __('funds.loan_statement.cols.payment_method') }}</th>
                <th>{{ __('funds.loan_statement.cols.payment_status') }}</th>
                <th>{{ __('funds.loan_statement.cols.notes') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($data['subscriptions'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $row['voucher_number'] }}</td>
                    <td>{{ $row['member_name'] }}</td>
                    <td>{{ $row['payment_date'] }}</td>
                    <td>{{ $row['period_month'] }}</td>
                    <td>{{ $row['installment_order'] }}</td>
                    <td>{{ number_format((float) $row['amount'], 2) }}</td>
                    <td>{{ $row['payment_method'] }}</td>
                    <td>{{ $row['payment_status_label'] }}</td>
                    <td>{{ $row['notes'] }}</td>
                </tr>
            @empty
                <tr><td colspan="10">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

@if (in_array($type, ['all', 'loans'], true))
    <div class="section-title">{{ __('funds.loan_statement.sections.loans') }} ({{ $data['loans']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                <th>{{ __('funds.loan_statement.cols.loan_number') }}</th>
                <th>{{ __('funds.loan_statement.cols.member_name') }}</th>
                <th>{{ __('funds.loan_statement.cols.loan_date') }}</th>
                <th>{{ __('funds.loan_statement.cols.loan_amount') }}</th>
                <th>{{ __('funds.loan_statement.cols.installments_count') }}</th>
                <th>{{ __('funds.loan_statement.cols.monthly_installment') }}</th>
                <th>{{ __('funds.loan_statement.cols.paid_amount') }}</th>
                <th>{{ __('funds.loan_statement.cols.remaining_amount') }}</th>
                <th>{{ __('funds.loan_statement.cols.status') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($data['loans'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $row['loan_number'] }}</td>
                    <td>{{ $row['member_name'] }}</td>
                    <td>{{ $row['loan_date'] }}</td>
                    <td>{{ number_format((float) $row['loan_amount'], 2) }}</td>
                    <td>{{ $row['installments_count'] }}</td>
                    <td>{{ number_format((float) $row['monthly_installment'], 2) }}</td>
                    <td>{{ number_format((float) $row['paid_amount'], 2) }}</td>
                    <td>{{ number_format((float) $row['remaining_amount'], 2) }}</td>
                    <td>{{ $row['status_label'] }}</td>
                </tr>
            @empty
                <tr><td colspan="10">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

@if (in_array($type, ['all', 'loan_payments'], true))
    <div class="section-title">{{ __('funds.loan_statement.sections.loan_payments') }} ({{ $data['loan_payments']->count() }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>{{ __('funds.loan_statement.cols.index') }}</th>
                <th>{{ __('funds.loan_statement.cols.voucher_number') }}</th>
                <th>{{ __('funds.loan_statement.cols.loan_number') }}</th>
                <th>{{ __('funds.loan_statement.cols.member_name') }}</th>
                <th>{{ __('funds.loan_statement.cols.installment_date') }}</th>
                <th>{{ __('funds.loan_statement.cols.installment_order') }}</th>
                <th>{{ __('funds.loan_statement.cols.scheduled_amount') }}</th>
                <th>{{ __('funds.loan_statement.cols.collected_amount') }}</th>
                <th>{{ __('funds.loan_statement.cols.remaining_balance') }}</th>
                <th>{{ __('funds.loan_statement.cols.notes') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($data['loan_payments'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $row['voucher_number'] }}</td>
                    <td>{{ $row['loan_number'] }}</td>
                    <td>{{ $row['member_name'] }}</td>
                    <td>{{ $row['installment_date'] }}</td>
                    <td>{{ $row['installment_order'] }}</td>
                    <td>{{ number_format((float) $row['scheduled_amount'], 2) }}</td>
                    <td>{{ number_format((float) $row['collected_amount'], 2) }}</td>
                    <td>{{ number_format((float) $row['remaining_balance'], 2) }}</td>
                    <td>{{ $row['notes'] }}</td>
                </tr>
            @empty
                <tr><td colspan="10">{{ __('funds.print.no_records') }}</td></tr>
            @endforelse
        </tbody>
    </table>
@endif

<div class="footer">{{ __('funds.print.system_footer') }}</div>
</body>
</html>
