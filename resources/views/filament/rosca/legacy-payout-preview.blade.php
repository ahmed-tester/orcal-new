@php
    $sar = __('funds.print.sar');
    $rows = $preview['rows'] ?? [];
@endphp

<div class="space-y-4 text-sm" dir="rtl">
    <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-200">
        {{ __('funds.rosca_funds.settlement.disclaimer') }}
    </div>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_funds.settlement.unsettled_count') }}</div>
            <div class="mt-1 font-bold text-gray-900 dark:text-white">{{ $preview['unsettled_count'] ?? 0 }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_funds.settlement.total_proposed') }}</div>
            <div class="mt-1 font-bold text-gray-900 dark:text-white">{{ number_format((float) ($preview['total_proposed'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_funds.settlement.total_collected') }}</div>
            <div class="mt-1 font-bold text-emerald-700 dark:text-emerald-400">{{ number_format((float) ($preview['total_collected'] ?? 0), 2) }} {{ $sar }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_funds.settlement.projected_balance') }}</div>
            @php $proj = (float) ($preview['projected_available_balance'] ?? 0); @endphp
            <div class="mt-1 font-bold {{ $proj < 0 ? 'text-red-600 dark:text-red-400' : 'text-gray-900 dark:text-white' }}">
                {{ number_format($proj, 2) }} {{ $sar }}
            </div>
        </div>
    </div>

    <div class="max-h-64 overflow-auto rounded-lg border border-gray-200 dark:border-gray-700">
        <table class="w-full text-right text-xs">
            <thead class="bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                <tr>
                    <th class="px-2 py-2">{{ __('funds.rosca_statement.cols.turn_order') }}</th>
                    <th class="px-2 py-2">{{ __('funds.rosca_statement.cols.member_name') }}</th>
                    <th class="px-2 py-2">{{ __('funds.rosca_statement.cols.monthly_installment') }}</th>
                    <th class="px-2 py-2">{{ __('funds.rosca_statement.cols.installments_count') }}</th>
                    <th class="px-2 py-2">{{ __('funds.rosca_funds.settlement.proposed_amount') }}</th>
                    <th class="px-2 py-2">{{ __('funds.rosca_statement.cols.payout_date') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach ($rows as $row)
                    <tr>
                        <td class="px-2 py-1.5">#{{ $row['turn_order'] }}</td>
                        <td class="px-2 py-1.5 font-medium">{{ $row['full_name'] }}</td>
                        <td class="px-2 py-1.5">{{ number_format((float) $row['monthly_installment'], 2) }}</td>
                        <td class="px-2 py-1.5">{{ $row['installments_count'] }}</td>
                        <td class="px-2 py-1.5 font-bold">{{ number_format((float) $row['proposed_payout_amount'], 2) }} {{ $sar }}</td>
                        <td class="px-2 py-1.5">
                            @if ($row['payout_date'])
                                {{ $row['payout_date'] }}
                            @else
                                <span class="text-amber-600">{{ __('funds.rosca_funds.settlement.missing_date') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
