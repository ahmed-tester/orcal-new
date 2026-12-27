@php
    $sar = __('funds.print.sar');
    $summary = $preview['summary'] ?? [];
    $rows = $preview['rows'] ?? [];
    $conflicts = $preview['conflicts'] ?? [];
@endphp

<div class="space-y-4 text-sm" dir="rtl">
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_funds.preview.affected_members') }}</div>
            <div class="mt-1 font-bold text-gray-900 dark:text-white">{{ $preview['affected_count'] ?? 0 }} / {{ $preview['members_count'] ?? 0 }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_funds.preview.monthly_sum_change') }}</div>
            <div class="mt-1 font-bold text-gray-900 dark:text-white">
                {{ number_format((float) ($summary['old_monthly_sum'] ?? 0), 2) }} → {{ number_format((float) ($summary['new_monthly_sum'] ?? 0), 2) }} {{ $sar }}
            </div>
        </div>
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_funds.preview.obligations_change') }}</div>
            <div class="mt-1 font-bold text-gray-900 dark:text-white">
                {{ number_format((float) ($summary['old_obligations'] ?? 0), 2) }} → {{ number_format((float) ($summary['new_obligations'] ?? 0), 2) }} {{ $sar }}
            </div>
        </div>
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800">
            <div class="text-xs text-gray-500">{{ __('funds.rosca_funds.preview.collected_and_disbursed') }}</div>
            <div class="mt-1 font-bold text-gray-900 dark:text-white">
                {{ number_format((float) ($summary['total_collected'] ?? 0), 2) }} / {{ number_format((float) ($summary['total_disbursed'] ?? 0), 2) }} {{ $sar }}
            </div>
        </div>
    </div>

    @if (! empty($conflicts))
        <div class="rounded-lg border border-red-300 bg-red-50 p-3 text-red-800 dark:border-red-700 dark:bg-red-950/40 dark:text-red-200">
            <div class="font-bold">{{ __('funds.rosca_funds.preview.conflicts_heading') }}</div>
            <ul class="mt-1 list-disc space-y-1 ps-5">
                @foreach ($conflicts as $conflict)
                    <li>{{ $conflict }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! empty($rows))
        <div class="max-h-64 overflow-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="w-full text-right text-xs">
                <thead class="bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                    <tr>
                        <th class="px-2 py-2">{{ __('funds.rosca_statement.cols.member_name') }}</th>
                        <th class="px-2 py-2">{{ __('funds.rosca_statement.cols.installments_count') }}</th>
                        <th class="px-2 py-2">{{ __('funds.rosca_funds.preview.old_monthly') }}</th>
                        <th class="px-2 py-2">{{ __('funds.rosca_funds.preview.new_monthly') }}</th>
                        <th class="px-2 py-2">{{ __('funds.rosca_funds.preview.old_total') }}</th>
                        <th class="px-2 py-2">{{ __('funds.rosca_funds.preview.new_total') }}</th>
                        <th class="px-2 py-2">{{ __('funds.rosca_statement.cols.paid_amount') }}</th>
                        <th class="px-2 py-2">{{ __('funds.rosca_statement.cols.payout_amount') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach ($rows as $row)
                        <tr class="{{ $row['has_conflict'] ? 'bg-red-50 dark:bg-red-950/30' : '' }}">
                            <td class="px-2 py-1.5 font-medium">{{ $row['full_name'] }}</td>
                            <td class="px-2 py-1.5">{{ $row['installments_count'] }}</td>
                            <td class="px-2 py-1.5">{{ number_format((float) $row['old_monthly'], 2) }}</td>
                            <td class="px-2 py-1.5 font-semibold">{{ number_format((float) $row['new_monthly'], 2) }}</td>
                            <td class="px-2 py-1.5">{{ number_format((float) $row['old_total'], 2) }}</td>
                            <td class="px-2 py-1.5 font-semibold">{{ number_format((float) $row['new_total'], 2) }}</td>
                            <td class="px-2 py-1.5">{{ number_format((float) $row['actual_paid'], 2) }}</td>
                            <td class="px-2 py-1.5">
                                @if ($row['payout_amount'] !== null)
                                    {{ number_format((float) $row['payout_amount'], 2) }}
                                @elseif ($row['has_received_payout'])
                                    <span class="text-amber-600">{{ __('funds.rosca_statement.labels.unsettled_legacy') }}</span>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 text-center text-gray-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300">
            {{ __('funds.rosca_funds.preview.no_members') }}
        </div>
    @endif

    <p class="text-xs text-gray-500">{{ __('funds.rosca_funds.preview.payments_and_payouts_preserved') }}</p>
</div>
