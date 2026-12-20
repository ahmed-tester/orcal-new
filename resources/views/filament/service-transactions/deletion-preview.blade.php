@php
    $preview = $preview ?? [];
    $transactions = $preview['transactions'] ?? [];
    $counts = $preview['counts'] ?? [];
    $companyImpacts = $preview['company_impacts'] ?? [];
    $blockers = $preview['blockers'] ?? [];
@endphp

<div class="space-y-4 text-sm">
    <div class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-danger-800 dark:border-danger-700 dark:bg-danger-950/40 dark:text-danger-200">
        <p class="font-semibold">{{ __('services_tracking.permanent_deletion.warning_lead') }}</p>
        <p class="mt-1">{{ __('services_tracking.permanent_deletion.warning_body') }}</p>
    </div>

    @if (! empty($blockers))
        <div class="rounded-lg border border-danger-400 bg-danger-100/70 p-3 dark:border-danger-700 dark:bg-danger-950/60">
            <div class="font-semibold text-danger-800 dark:text-danger-200">
                {{ __('services_tracking.permanent_deletion.blockers_title') }}
            </div>
            <ul class="mt-2 list-disc space-y-1 ps-5 text-danger-700 dark:text-danger-300">
                @foreach ($blockers as $blocker)
                    <li>
                        @if (! empty($blocker['transaction_number']))
                            <span class="font-semibold">{{ $blocker['transaction_number'] }}:</span>
                        @endif
                        {{ $blocker['message'] }}
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
        <div class="rounded-lg border border-gray-200 p-2.5 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('services_tracking.permanent_deletion.count_transactions') }}</div>
            <div class="mt-0.5 text-base font-bold">{{ $counts['transactions'] ?? 0 }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 p-2.5 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('services_tracking.permanent_deletion.count_receipts') }}</div>
            <div class="mt-0.5 text-base font-bold">{{ $counts['receipts'] ?? 0 }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 p-2.5 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('services_tracking.permanent_deletion.count_handovers') }}</div>
            <div class="mt-0.5 text-base font-bold">{{ $counts['handovers'] ?? 0 }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 p-2.5 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('services_tracking.permanent_deletion.count_disbursements') }}</div>
            <div class="mt-0.5 text-base font-bold">{{ $counts['disbursements'] ?? 0 }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 p-2.5 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('services_tracking.permanent_deletion.count_invoices') }}</div>
            <div class="mt-0.5 text-base font-bold">{{ $counts['invoices'] ?? 0 }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 p-2.5 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('services_tracking.permanent_deletion.count_debts') }}</div>
            <div class="mt-0.5 text-base font-bold">{{ $counts['debts'] ?? 0 }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 p-2.5 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('services_tracking.permanent_deletion.count_suspense') }}</div>
            <div class="mt-0.5 text-base font-bold">{{ $counts['suspense_amounts'] ?? 0 }}</div>
        </div>
        <div class="rounded-lg border border-gray-200 p-2.5 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('services_tracking.permanent_deletion.count_tasks') }}</div>
            <div class="mt-0.5 text-base font-bold">{{ $counts['open_tasks'] ?? 0 }}</div>
        </div>
    </div>

    @if (! empty($companyImpacts))
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="w-full text-start text-xs">
                <thead class="bg-gray-50 dark:bg-gray-800">
                    <tr>
                        <th class="px-3 py-2 text-start font-semibold">{{ __('services_tracking.permanent_deletion.col_company') }}</th>
                        <th class="px-3 py-2 text-start font-semibold">{{ __('services_tracking.permanent_deletion.col_treasury_delta') }}</th>
                        <th class="px-3 py-2 text-start font-semibold">{{ __('services_tracking.permanent_deletion.col_custody_delta') }}</th>
                        <th class="px-3 py-2 text-start font-semibold">{{ __('services_tracking.permanent_deletion.col_receivables_delta') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach ($companyImpacts as $impact)
                        <tr>
                            <td class="px-3 py-2 font-medium">{{ $impact['company_name'] }}</td>
                            <td class="px-3 py-2 font-mono">{{ number_format((float) ($impact['treasury_delta'] ?? 0), 2) }}</td>
                            <td class="px-3 py-2 font-mono">{{ number_format((float) ($impact['custody_delta'] ?? 0), 2) }}</td>
                            <td class="px-3 py-2 font-mono">{{ number_format((float) ($impact['receivables_delta'] ?? 0), 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if (! empty($transactions))
        <div class="max-h-48 overflow-y-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="w-full text-start text-xs">
                <thead class="bg-gray-50 dark:bg-gray-800">
                    <tr>
                        <th class="px-3 py-2 text-start font-semibold">{{ __('services_tracking.permanent_deletion.col_tx_number') }}</th>
                        <th class="px-3 py-2 text-start font-semibold">{{ __('services_tracking.permanent_deletion.col_company') }}</th>
                        <th class="px-3 py-2 text-start font-semibold">{{ __('services_tracking.permanent_deletion.col_amount') }}</th>
                        <th class="px-3 py-2 text-start font-semibold">{{ __('services_tracking.permanent_deletion.col_status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach ($transactions as $tx)
                        <tr>
                            <td class="px-3 py-2 font-mono font-medium">{{ $tx['transaction_number'] }}</td>
                            <td class="px-3 py-2">{{ $tx['company_name'] }}</td>
                            <td class="px-3 py-2 font-mono">{{ number_format((float) ($tx['total_amount'] ?? 0), 2) }}</td>
                            <td class="px-3 py-2">
                                @if (! empty($tx['blockers']))
                                    <span class="text-danger-600 dark:text-danger-400">{{ implode(' | ', $tx['blockers']) }}</span>
                                @else
                                    <span class="text-success-600 dark:text-success-400">{{ __('services_tracking.permanent_deletion.status_ready') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
