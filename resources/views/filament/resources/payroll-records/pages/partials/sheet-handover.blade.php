<x-filament::modal id="sheet-handover" width="4xl" :close-by-clicking-away="false" :close-by-escaping="false" :close-button="false">
    <x-slot name="heading">{{ __('finance.payroll_records.sheet.custody_title') }}</x-slot>

    @if (isset($sheetHandover['handover_id']))
        @if ($card = $this->sheetHandoverCard)
            @if (($card['status'] ?? null) === 'submitted')
                @include('filament.modals.cash-handover-qr', ['cards' => [$card]])
                <p class="mt-3 text-sm">{{ __('finance.payroll_records.sheet.custody_qr_hint', [
                    'records' => __('finance.payroll_records.sheet.tab_records'),
                    'action' => __('financial.actions.handover_receipts_qr'),
                ]) }}</p>
            @else
                <div class="rounded-xl bg-gray-50 p-4 text-sm dark:bg-gray-800 space-y-2">
                    <p class="font-medium">
                        {{ __('finance.payroll_records.sheet.custody_status_'.$card['status'], ['number' => $card['handover']->handover_number]) }}
                    </p>
                    @if ($card['status'] === 'rejected' && filled($card['handover']->rejection_reason))
                        <p class="text-danger-600 dark:text-danger-400">
                            {{ $card['handover']->rejection_reason }}
                        </p>
                    @endif
                </div>
            @endif
        @endif
    @elseif (isset($sheetHandover['groups']))
        @php($groups = $sheetHandover['groups'])
        <p class="text-sm text-gray-600 dark:text-gray-300">
            {{ __('finance.payroll_records.sheet.custody_scope', ['month' => $payrollMonth]) }}
        </p>
        @if ($groups === [])
            <p class="py-4 text-sm">{{ __('finance.payroll_records.sheet.custody_empty') }}</p>
        @else
            <div class="space-y-4" wire:key="custody-{{ $sheetHandover['key'] }}"
                x-data="{
                    key: @js($sheetHandover['key']),
                    groups: @js($groups),
                    current: @js(array_key_first($groups)),
                    selfLabel: @js(__('finance.payroll_records.sheet.custody_self')),
                    delivererLabel: @js(__('finance.payroll_records.sheet.custody_choose_deliverer')),
                    selected: {}, amounts: {}, deliverer: '', busy: false,
                    get group() { return this.groups[this.current] },
                    init() { this.resetAmounts() },
                    resetAmounts() {
                        this.selected = {}
                        this.deliverer = ''
                        this.amounts = Object.fromEntries(Object.entries(this.group.items).map(([id, item]) => [id, this.money(item.available)]))
                    },
                    money(cents) { return (cents / 100).toFixed(2) },
                    get items() { return Object.entries(this.group.items) },
                    get chosen() { return this.items.filter(([id]) => this.selected[id]) },
                    get total() { return this.chosen.reduce((sum, [id]) => sum + Math.round(Number(this.amounts[id]) * 100), 0) },
                    get invalid() {
                        return this.busy || !this.chosen.length || (!this.group.own && !this.deliverer)
                            || this.chosen.some(([id, item]) => !/^\d{1,12}(?:\.\d{1,2})?$/.test(this.amounts[id])
                                || Number(this.amounts[id]) <= 0 || Math.round(Number(this.amounts[id]) * 100) > item.available)
                    },
                    async send() {
                        if (this.invalid) return
                        this.busy = true
                        const amounts = Object.fromEntries(this.chosen.map(([id]) => [id, String(this.amounts[id])]))
                        try {
                            await $wire.submitSheetHandover(this.key, this.current, amounts, this.deliverer ? Number(this.deliverer) : null)
                        } finally { this.busy = false }
                    }
                }">
                <label class="block space-y-1 text-sm">
                    <span>{{ __('finance.payroll_records.sheet.custody_group') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select x-bind:value="current" x-on:change="current = $event.target.value; resetAmounts()" x-bind:disabled="busy">
                            @foreach ($groups as $key => $group)
                                <option value="{{ $key }}">{{ $group['label'] }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <div class="grid gap-3 sm:grid-cols-2" aria-live="polite">
                    @foreach (['available', 'reserved'] as $field)
                        <div class="rounded-xl bg-gray-50 p-3 text-sm dark:bg-gray-800">
                            {{ __('finance.payroll_records.sheet.custody_'.$field) }}
                            <strong class="ms-2 tabular-nums" x-text="money(group.{{ $field }})"></strong>
                            {{ __('finance.payroll_records.sheet.currency') }}
                        </div>
                    @endforeach
                </div>
                <div class="overflow-auto rounded-xl border border-gray-200 dark:border-gray-700" style="max-height: 35vh">
                    <table class="w-full text-start text-sm">
                        <thead class="sticky top-0 bg-gray-50 dark:bg-gray-800">
                            <tr>
                                <th class="p-3">
                                    <input type="checkbox" aria-label="{{ __('finance.payroll_records.sheet.custody_select_all') }}"
                                        x-bind:disabled="busy || !group.available"
                                        x-bind:checked="chosen.length > 0 && chosen.length === items.filter(([,item]) => item.available > 0).length"
                                        x-on:change="selected = Object.fromEntries(items.map(([id, item]) => [id, item.available > 0 && $event.target.checked]))">
                                </th>
                                <th class="p-3 text-start">{{ __('financial.fields.receipt') }}</th>
                                <th class="p-3 text-start">{{ __('finance.payroll_records.sheet.col_name') }}</th>
                                @foreach (['available', 'reserved', 'amount'] as $field)
                                    <th class="p-3 text-start">{{ __('finance.payroll_records.sheet.custody_'.$field) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            <template x-for="[id, item] in items" :key="id">
                                <tr>
                                    <td class="p-3 text-center">
                                        <input type="checkbox" x-model="selected[id]" :disabled="busy || !item.available" :aria-label="item.number">
                                    </td>
                                    <td class="p-3" dir="ltr" x-text="item.number"></td>
                                    <td class="p-3" x-text="item.name"></td>
                                    <td class="p-3 tabular-nums" x-text="money(item.available)"></td>
                                    <td class="p-3 tabular-nums" x-text="money(item.reserved)"></td>
                                    <td class="p-3" style="min-width: 9rem">
                                        <input type="number" min="0.01" step="0.01" :max="money(item.available)" :aria-label="item.number"
                                            class="w-full rounded-lg border-gray-300 text-sm disabled:opacity-50 dark:bg-gray-900"
                                            :disabled="busy || !selected[id]" x-model="amounts[id]">
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                <p class="text-sm text-warning-600" x-show="!group.available">{{ __('finance.payroll_records.sheet.custody_all_reserved') }}</p>
                @if ($sheetHandover['deliverers'] !== [] || collect($groups)->contains('manager', true))
                    <label class="block space-y-1 text-sm" x-show="group.manager && group.available > 0">
                        <span>{{ __('financial.fields.delivered_by_employee') }}</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select x-model="deliverer" x-bind:disabled="busy">
                                <option value="" x-text="group.own ? selfLabel : delivererLabel"></option>
                                @foreach ($sheetHandover['deliverers'] as $id => $name)
                                    <option value="{{ $id }}">{{ $name }} (#{{ $id }})</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                @endif
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('financial.fields.handover_delegated_hint') }}</p>
                <div class="flex flex-wrap items-center gap-3">
                    <x-filament::button color="success" x-on:click="send()" x-bind:disabled="invalid">
                        {{ __('financial.actions.request_handover') }}
                    </x-filament::button>
                    <strong class="text-sm tabular-nums" aria-live="polite">
                        {{ __('finance.payroll_records.sheet.custody_total') }}
                        <span x-text="money(total)"></span> {{ __('finance.payroll_records.sheet.currency') }}
                    </strong>
                </div>
            </div>
        @endif
    @endif

    <x-slot name="footerActions">
        <x-filament::button color="gray" wire:click="dismissSheetHandover" wire:loading.attr="disabled">
            {{ __('services_tracking.custody.close') }}
        </x-filament::button>
    </x-slot>
</x-filament::modal>
