@if($rows !== [])
    <div class="space-y-3">
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('financial.payroll_treasury.snapshot_notice') }}</p>
        <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-700">
            <table class="w-full text-sm text-start">
                <thead class="bg-gray-50 dark:bg-gray-800">
                    <tr>
                        @foreach(['company', 'count', 'required', 'balance', 'other_pending', 'shortfall', 'after_payment', 'status'] as $column)
                            <th scope="col" class="px-3 py-3 text-start font-semibold whitespace-nowrap">{{ __('financial.payroll_treasury.' . $column) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($rows as $row)
                        <tr>
                            <th scope="row" class="px-3 py-3 text-start font-medium">{{ $row['company_name'] }}</th>
                            <td class="px-3 py-3 tabular-nums">{{ $row['count'] }}</td>
                            <td class="px-3 py-3 tabular-nums font-semibold">{{ number_format($row['required'], 2) }}</td>
                            @foreach(['balance', 'other_pending', 'shortfall', 'after_payment'] as $field)
                                <td class="px-3 py-3 tabular-nums whitespace-nowrap">
                                    {{ $row[$field] !== null ? number_format($row[$field], 2) : '—' }}
                                </td>
                            @endforeach
                            <td class="px-3 py-3 whitespace-nowrap">
                                <x-filament::badge :color="$row['sufficient'] ? 'success' : 'danger'">
                                    {{ __('financial.payroll_treasury.' . ($row['sufficient'] ? 'sufficient' : 'insufficient')) }}
                                </x-filament::badge>
                                @if($row['pending_risk'])
                                    <div class="mt-1">
                                        <x-filament::badge color="warning">{{ __('financial.payroll_treasury.pending_risk') }}</x-filament::badge>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if(collect($rows)->contains(fn ($row) => $row['balance'] === null))
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('financial.payroll_treasury.restricted_notice') }}</p>
        @endif
        @if(collect($rows)->contains('pending_risk', true))
            <p class="text-sm text-warning-600 dark:text-warning-400">{{ __('financial.payroll_treasury.pending_notice') }}</p>
        @endif
    </div>
@endif
