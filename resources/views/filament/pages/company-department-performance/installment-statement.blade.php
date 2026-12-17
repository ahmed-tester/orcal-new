@php
    $payments = $this->statementType === 'collected';
    $overdue = $this->statementType === 'overdue';
@endphp
<div class="perf-table-wrapper">
    <table class="perf-table">
        <thead>
            <tr>
                @if($payments)
                    <th>{{ __('performance.financial.statement_voucher_number') }}</th>
                @endif
                <th>{{ __('performance.summary.installments_number') }}</th>
                <th>{{ __('performance.statement.company') }}</th>
                <th>{{ __('performance.statement.beneficiary') }}</th>
                <th>{{ __('performance.financial.statement_date') }}</th>
                @if($payments)
                    <th>{{ __('performance.financial.statement_amount') }}</th>
                @else
                    <th>{{ __('performance.summary.installments_amount') }}</th>
                    <th>{{ __('performance.summary.installments_down') }}</th>
                    <th>{{ __('performance.statement.paid_amount') }}</th>
                    <th>{{ __('performance.summary.installments_remaining') }}</th>
                    @if($overdue)
                        <th>{{ __('performance.summary.installments_overdue') }}</th>
                    @endif
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($records as $row)
                @php $contract = $payments ? $row->installment : $row; @endphp
                <tr>
                    @if($payments)
                        <td><bdi>{{ $row->voucher_number ?: "#{$row->id}" }}</bdi></td>
                    @endif
                    <td><bdi>{{ $contract?->installment_number ?: '#'.$contract?->id }}</bdi></td>
                    <td>{{ $row->company?->trade_name ?? '—' }}</td>
                    <td>{{ $contract?->external_name ?: ($contract?->employee?->user?->name ?? '—') }}</td>
                    <td><bdi>{{ ($payments ? $row->payment_date : $row->installment_date)?->format('Y-m-d') }}</bdi></td>
                    @if($payments)
                        <td><bdi>{{ number_format($row->amount, 2) }}</bdi></td>
                    @else
                        <td><bdi>{{ number_format($row->total_amount, 2) }}</bdi></td>
                        <td><bdi>{{ number_format($row->down_payment ?? 0, 2) }}</bdi></td>
                        <td><bdi>{{ number_format($row->paid_amount ?? 0, 2) }}</bdi></td>
                        <td><bdi>{{ number_format($row->remaining_amount, 2) }}</bdi></td>
                        @if($overdue)
                            <td><bdi>{{ number_format($row->overdue_balance, 2) }}</bdi></td>
                        @endif
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $payments ? 6 : ($overdue ? 9 : 8) }}">{{ __('performance.statement.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
