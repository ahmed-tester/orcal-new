<x-filament::modal id="collection-methods" width="4xl" :close-by-clicking-away="false" :close-by-escaping="false" :close-button="false">
    <x-slot name="heading">{{ __('finance.payroll_records.sheet.collection_review') }}</x-slot>

    @if ($collectionPreview !== [])
        @php
            $rows = collect($collectionPreview['rows']);
            $methods = $rows->map(fn ($row) => $row['retry']['method'] ?? '');
            $amounts = $rows->map(fn ($row) => $row['context']['cents']);
            $labels = ['cash' => __('financial.payment_methods.cash'), 'bank_transfer' => __('financial.payment_methods.bank_transfer')];
        @endphp
        <div wire:key="collection-review-{{ $collectionPreview['id'] }}" class="space-y-4"
            x-data="{
                previewId: @js($collectionPreview['id']),
                methods: @js($methods->all()),
                amounts: @js($amounts->all()),
                applyAll(method) {
                    this.methods = Object.fromEntries(Object.keys(this.amounts).map(id => [id, method]))
                },
                get totals() {
                    const totals = { cash: [0, 0], bank_transfer: [0, 0], missing: 0 }
                    for (const [id, cents] of Object.entries(this.amounts)) {
                        const method = this.methods[id]
                        if (!method) { totals.missing++; continue }
                        totals[method][0]++
                        totals[method][1] += cents
                    }
                    return totals
                }
            }">
            <p class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('finance.payroll_records.sheet.collection_review_hint', ['month' => $payrollMonth]) }}
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm font-medium">{{ __('finance.payroll_records.sheet.collection_apply_all') }}</span>
                @foreach ($labels as $method => $label)
                    <x-filament::button color="gray" size="sm" x-on:click="applyAll('{{ $method }}')">
                        {{ $label }}
                    </x-filament::button>
                @endforeach
            </div>

            <div class="overflow-auto rounded-xl border border-gray-200 dark:border-gray-700" style="max-height: 42vh">
                <table class="w-full text-start text-sm">
                    <thead class="sticky top-0 bg-gray-50 dark:bg-gray-800">
                        <tr>
                            @foreach (['col_name', 'col_company', 'collection_available', 'collection_method'] as $key)
                                <th class="p-3 text-start">{{ __('finance.payroll_records.sheet.'.$key) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach ($rows as $id => $row)
                            <tr>
                                <td class="p-3">{{ $row['name'] }}</td>
                                <td class="p-3">{{ $row['company_name'] }}</td>
                                <td class="p-3 whitespace-nowrap tabular-nums">{{ number_format($row['context']['cents'] / 100, 2) }} {{ __('finance.payroll_records.sheet.currency') }}</td>
                                <td class="p-3" style="min-width: 11rem">
                                    <x-filament::input.wrapper>
                                        <x-filament::input.select x-model="methods[{{ $id }}]" aria-label="{{ __('finance.payroll_records.sheet.collection_method') }} — {{ $row['name'] }}">
                                            <option value="">{{ __('finance.payroll_records.sheet.collection_choose') }}</option>
                                            @foreach ($labels as $method => $label)
                                                <option value="{{ $method }}">{{ $label }}</option>
                                            @endforeach
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
                @foreach ($labels as $method => $label)
                    <div class="rounded-xl bg-gray-50 p-3 text-sm dark:bg-gray-800">
                        {{ $label }} (<span x-text="totals.{{ $method }}[0]"></span>)
                        <strong class="ms-2 tabular-nums" x-text="(totals.{{ $method }}[1] / 100).toFixed(2)"></strong>
                        {{ __('finance.payroll_records.sheet.currency') }}
                    </div>
                @endforeach
            </div>
            @if (! ($this->currentCollectorDisplay['linked'] ?? false))
                <p class="text-sm text-danger-600" x-show="totals.cash[0] > 0">
                    {{ __('finance.payroll_records.sheet.collection_cash_warning') }}
                </p>
            @endif
            <div class="flex flex-wrap items-center gap-3">
                <x-filament::button color="success" x-bind:disabled="totals.missing > 0"
                    wire:loading.attr="disabled" x-on:click="$wire.confirmCollectionMethods(previewId, { ...methods })">
                    {{ __('finance.payroll_records.sheet.collection_confirm') }}
                </x-filament::button>
                <x-filament::button color="gray" wire:click="cancelCollectionPreview" wire:loading.attr="disabled">
                    {{ __('finance.payroll_records.sheet.collection_cancel') }}
                </x-filament::button>
                <span class="text-sm text-gray-500" x-show="totals.missing > 0">
                    {{ __('finance.payroll_records.sheet.collection_choose_all') }}
                </span>
            </div>
        </div>
    @else
        <div class="flex justify-end pt-2">
            <x-filament::button color="gray" wire:click="cancelCollectionPreview" wire:loading.attr="disabled">
                {{ __('finance.payroll_records.sheet.collection_cancel') }}
            </x-filament::button>
        </div>
    @endif
</x-filament::modal>
