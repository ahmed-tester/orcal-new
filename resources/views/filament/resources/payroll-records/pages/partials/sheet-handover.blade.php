<style>
    .psh-wrap { display: flex; flex-direction: column; gap: 1rem; }
    .psh-banner {
        display: flex; align-items: flex-start; gap: 0.625rem;
        padding: 0.75rem 1rem; border-radius: 0.75rem;
        background: #eff6ff; border: 1px solid #bfdbfe; color: #1e3a8a;
        font-size: 0.875rem; line-height: 1.55;
    }
    .dark .psh-banner { background: rgba(30, 58, 138, 0.25); border-color: rgba(59, 130, 246, 0.35); color: #bfdbfe; }
    .psh-empty {
        display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.75rem;
        padding: 2.25rem 1.5rem; border-radius: 0.875rem;
        border: 1.5px dashed #cbd5e1; background: #f8fafc; text-align: center;
    }
    .dark .psh-empty { border-color: #334155; background: rgba(30, 41, 59, 0.45); }
    .psh-empty-icon {
        display: flex; align-items: center; justify-content: center;
        width: 3rem; height: 3rem; border-radius: 9999px;
        background: #e2e8f0; color: #475569;
    }
    .dark .psh-empty-icon { background: #334155; color: #cbd5e1; }
    .psh-cards { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.75rem; }
    @media (max-width: 640px) { .psh-cards { grid-template-columns: 1fr; } }
    .psh-card {
        display: flex; align-items: center; justify-content: space-between; gap: 0.75rem;
        padding: 0.875rem 1rem; border-radius: 0.75rem; border: 1px solid #e2e8f0;
    }
    .psh-card--avail { background: #ecfdf5; border-color: #a7f3d0; }
    .dark .psh-card--avail { background: rgba(6, 78, 59, 0.3); border-color: rgba(16, 185, 129, 0.35); }
    .psh-card--resv { background: #fffbeb; border-color: #fde68a; }
    .dark .psh-card--resv { background: rgba(120, 53, 15, 0.3); border-color: rgba(245, 158, 11, 0.35); }
    .psh-card-label { font-size: 0.85rem; font-weight: 600; color: #334155; }
    .dark .psh-card-label { color: #e2e8f0; }
    .psh-card-val { font-size: 1rem; font-weight: 800; font-variant-numeric: tabular-nums; }
    .psh-table-box {
        overflow: auto; max-height: 36vh; border-radius: 0.75rem;
        border: 1px solid #e2e8f0; background: #ffffff;
    }
    .dark .psh-table-box { border-color: #334155; background: #0f172a; }
    .psh-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; text-align: start; }
    .psh-table thead th {
        position: sticky; top: 0; z-index: 1;
        padding: 0.75rem 0.875rem; text-align: start; font-size: 0.8rem; font-weight: 700;
        background: #f1f5f9; color: #475569; border-bottom: 1px solid #e2e8f0; white-space: nowrap;
    }
    .dark .psh-table thead th { background: #1e293b; color: #cbd5e1; border-bottom-color: #334155; }
    .psh-table tbody td {
        padding: 0.7rem 0.875rem; border-bottom: 1px solid #f1f5f9; vertical-align: middle; color: #0f172a;
    }
    .dark .psh-table tbody td { border-bottom-color: #1e293b; color: #f1f5f9; }
    .psh-table tbody tr:last-child td { border-bottom: none; }
    .psh-table tbody tr:hover td { background: #f8fafc; }
    .dark .psh-table tbody tr:hover td { background: rgba(255, 255, 255, 0.03); }
    .psh-badge {
        display: inline-block; padding: 0.15rem 0.5rem; border-radius: 0.375rem;
        background: #f1f5f9; color: #1e293b; font-family: monospace; font-size: 0.78rem; font-weight: 600;
    }
    .dark .psh-badge { background: #1e293b; color: #e2e8f0; }
    .psh-input {
        width: 100%; padding: 0.45rem 0.65rem; border-radius: 0.5rem;
        border: 1px solid #cbd5e1; background: #ffffff; color: #0f172a;
        font-size: 0.875rem; font-variant-numeric: tabular-nums;
    }
    .dark .psh-input { border-color: #475569; background: #0f172a; color: #f8fafc; }
    .psh-input:disabled { opacity: 0.5; cursor: not-allowed; }
    .psh-box {
        padding: 0.875rem 1rem; border-radius: 0.75rem;
        border: 1px solid #e2e8f0; background: #f8fafc;
    }
    .dark .psh-box { border-color: #334155; background: rgba(30, 41, 59, 0.55); }
    .psh-warn {
        display: flex; align-items: center; gap: 0.5rem;
        padding: 0.75rem 1rem; border-radius: 0.75rem;
        background: #fffbeb; border: 1px solid #fde68a; color: #92400e; font-size: 0.85rem;
    }
    .dark .psh-warn { background: rgba(120, 53, 15, 0.3); border-color: rgba(245, 158, 11, 0.35); color: #fde68a; }
    .psh-action-bar {
        display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem;
        padding: 0.875rem 1rem; border-radius: 0.75rem;
        border: 1px solid #e2e8f0; background: #f8fafc;
    }
    .dark .psh-action-bar { border-color: #334155; background: rgba(30, 41, 59, 0.65); }
    .psh-status {
        display: flex; align-items: flex-start; gap: 0.75rem;
        padding: 1rem; border-radius: 0.75rem;
        border: 1px solid #e2e8f0; background: #f8fafc; font-size: 0.9rem;
    }
    .dark .psh-status { border-color: #334155; background: rgba(30, 41, 59, 0.65); }
</style>

<x-filament::modal
    id="sheet-handover"
    width="4xl"
    icon="heroicon-o-inbox-arrow-down"
    icon-color="warning"
    :close-by-clicking-away="false"
    :close-by-escaping="false"
    :close-button="false"
>
    <x-slot name="heading">{{ __('finance.payroll_records.sheet.custody_title') }}</x-slot>

    @if (isset($sheetHandover['handover_id']))
        @if ($card = $this->sheetHandoverCard)
            @if (($card['status'] ?? null) === 'submitted')
                <div class="psh-wrap">
                    @include('filament.modals.cash-handover-qr', ['cards' => [$card]])
                    <div class="psh-banner">
                        <x-filament::icon icon="heroicon-m-information-circle" style="width:1.25rem;height:1.25rem;flex-shrink:0;margin-top:0.125rem;" />
                        <span>{{ __('finance.payroll_records.sheet.custody_qr_hint', [
                            'records' => __('finance.payroll_records.sheet.tab_records'),
                            'action' => __('financial.actions.handover_receipts_qr'),
                        ]) }}</span>
                    </div>
                </div>
            @else
                <div class="psh-status">
                    <x-filament::icon
                        :icon="$card['status'] === 'confirmed' ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-circle'"
                        style="width:1.5rem;height:1.5rem;flex-shrink:0;color:{{ $card['status'] === 'confirmed' ? '#16a34a' : ($card['status'] === 'rejected' ? '#dc2626' : '#64748b') }};"
                    />
                    <div style="display:flex;flex-direction:column;gap:0.25rem;">
                        <strong style="font-weight:700;">
                            {{ __('finance.payroll_records.sheet.custody_status_'.$card['status'], ['number' => $card['handover']->handover_number]) }}
                        </strong>
                        @if ($card['status'] === 'rejected' && filled($card['handover']->rejection_reason))
                            <span style="color:#dc2626;font-size:0.85rem;">{{ $card['handover']->rejection_reason }}</span>
                        @endif
                    </div>
                </div>
            @endif
        @endif
    @elseif (isset($sheetHandover['groups']))
        @php($groups = $sheetHandover['groups'])
        <div class="psh-wrap">
            <div class="psh-banner">
                <x-filament::icon icon="heroicon-m-information-circle" style="width:1.25rem;height:1.25rem;flex-shrink:0;margin-top:0.125rem;" />
                <span>{{ __('finance.payroll_records.sheet.custody_scope', ['month' => $payrollMonth]) }}</span>
            </div>

            @if ($groups === [])
                <div class="psh-empty">
                    <div class="psh-empty-icon">
                        <x-filament::icon icon="heroicon-o-banknotes" style="width:1.5rem;height:1.5rem;" />
                    </div>
                    <p style="font-size:0.9rem;font-weight:600;color:#475569;margin:0;">
                        {{ __('finance.payroll_records.sheet.custody_empty') }}
                    </p>
                </div>
            @else
                <div class="psh-wrap" wire:key="custody-{{ $sheetHandover['key'] }}"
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
                    <label style="display:flex;flex-direction:column;gap:0.4rem;font-size:0.875rem;">
                        <span style="font-weight:600;">{{ __('finance.payroll_records.sheet.custody_group') }}</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select x-bind:value="current" x-on:change="current = $event.target.value; resetAmounts()" x-bind:disabled="busy">
                                @foreach ($groups as $key => $group)
                                    <option value="{{ $key }}">{{ $group['label'] }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>

                    <div class="psh-cards" aria-live="polite">
                        <div class="psh-card psh-card--avail">
                            <span class="psh-card-label">{{ __('finance.payroll_records.sheet.custody_available') }}</span>
                            <strong class="psh-card-val" style="color:#047857;">
                                <span x-text="money(group.available)"></span>
                                <span style="font-size:0.75rem;font-weight:600;">{{ __('finance.payroll_records.sheet.currency') }}</span>
                            </strong>
                        </div>
                        <div class="psh-card psh-card--resv">
                            <span class="psh-card-label">{{ __('finance.payroll_records.sheet.custody_reserved') }}</span>
                            <strong class="psh-card-val" style="color:#b45309;">
                                <span x-text="money(group.reserved)"></span>
                                <span style="font-size:0.75rem;font-weight:600;">{{ __('finance.payroll_records.sheet.currency') }}</span>
                            </strong>
                        </div>
                    </div>

                    <div class="psh-table-box">
                        <table class="psh-table">
                            <thead>
                                <tr>
                                    <th style="text-align:center;width:2.75rem;">
                                        <input type="checkbox" style="width:1rem;height:1rem;cursor:pointer;"
                                            aria-label="{{ __('finance.payroll_records.sheet.custody_select_all') }}"
                                            x-bind:disabled="busy || !group.available"
                                            x-bind:checked="chosen.length > 0 && chosen.length === items.filter(([,item]) => item.available > 0).length"
                                            x-on:change="selected = Object.fromEntries(items.map(([id, item]) => [id, item.available > 0 && $event.target.checked]))">
                                    </th>
                                    <th>{{ __('financial.fields.receipt') }}</th>
                                    <th>{{ __('finance.payroll_records.sheet.col_name') }}</th>
                                    @foreach (['available', 'reserved', 'amount'] as $field)
                                        <th>{{ __('finance.payroll_records.sheet.custody_'.$field) }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="[id, item] in items" :key="id">
                                    <tr>
                                        <td style="text-align:center;">
                                            <input type="checkbox" style="width:1rem;height:1rem;cursor:pointer;"
                                                x-model="selected[id]" :disabled="busy || !item.available" :aria-label="item.number">
                                        </td>
                                        <td dir="ltr"><span class="psh-badge" x-text="item.number"></span></td>
                                        <td style="font-weight:600;" x-text="item.name"></td>
                                        <td style="font-weight:700;font-variant-numeric:tabular-nums;color:#047857;" x-text="money(item.available)"></td>
                                        <td style="font-variant-numeric:tabular-nums;color:#b45309;" x-text="money(item.reserved)"></td>
                                        <td style="min-width: 9rem;">
                                            <input type="text" inputmode="decimal" autocomplete="off" :aria-label="item.number"
                                                class="psh-input" :disabled="busy || !selected[id]" x-model="amounts[id]">
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                    <div class="psh-warn" x-show="!group.available">
                        <x-filament::icon icon="heroicon-m-clock" style="width:1.25rem;height:1.25rem;flex-shrink:0;" />
                        <span>{{ __('finance.payroll_records.sheet.custody_all_reserved') }}</span>
                    </div>

                    <div class="psh-box" x-show="group.pending_handovers && group.pending_handovers.length > 0" style="display:flex;flex-direction:column;gap:0.5rem;">
                        <span style="font-size:0.85rem;font-weight:700;color:#b45309;">
                            {{ __('finance.payroll_records.sheet.custody_pending_handovers') }}
                        </span>
                        <div style="display:flex;flex-direction:column;gap:0.4rem;">
                            <template x-for="ph in (group.pending_handovers || [])" :key="ph.id">
                                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0.5rem;padding:0.5rem 0.75rem;border-radius:0.5rem;background:#ffffff;border:1px solid #e2e8f0;">
                                    <div style="display:flex;align-items:center;gap:0.65rem;">
                                        <span class="psh-badge" dir="ltr" x-text="ph.number"></span>
                                        <strong style="font-size:0.875rem;font-variant-numeric:tabular-nums;color:#0f172a;">
                                            <span x-text="money(ph.amount)"></span>
                                            <span style="font-size:0.75rem;font-weight:600;">{{ __('finance.payroll_records.sheet.currency') }}</span>
                                        </strong>
                                    </div>
                                    <x-filament::button size="xs" color="warning" outlined icon="heroicon-o-qr-code"
                                        x-on:click="$wire.showSheetHandoverQr(ph.id)">
                                        {{ __('finance.payroll_records.sheet.custody_show_qr') }}
                                    </x-filament::button>
                                </div>
                            </template>
                        </div>
                    </div>

                    @if ($sheetHandover['deliverers'] !== [] || collect($groups)->contains('manager', true))
                        <div class="psh-box" x-show="group.manager && group.available > 0" style="display:flex;flex-direction:column;gap:0.5rem;">
                            <label style="display:flex;flex-direction:column;gap:0.4rem;font-size:0.875rem;">
                                <span style="font-weight:600;">{{ __('financial.fields.delivered_by_employee') }}</span>
                                <x-filament::input.wrapper>
                                    <x-filament::input.select x-model="deliverer" x-bind:disabled="busy">
                                        <option value="" x-text="group.own ? selfLabel : delivererLabel"></option>
                                        @foreach ($sheetHandover['deliverers'] as $id => $name)
                                            <option value="{{ $id }}">{{ $name }} (#{{ $id }})</option>
                                        @endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                            </label>
                            <p style="font-size:0.78rem;color:#64748b;margin:0;">{{ __('financial.fields.handover_delegated_hint') }}</p>
                        </div>
                    @endif

                    <div class="psh-action-bar">
                        <div style="font-size:0.9rem;">
                            <span style="color:#475569;">{{ __('finance.payroll_records.sheet.custody_total') }}:</span>
                            <strong style="margin-inline-start:0.4rem;font-size:1.05rem;font-weight:800;font-variant-numeric:tabular-nums;">
                                <span x-text="money(total)"></span>
                                <span style="font-size:0.75rem;font-weight:600;">{{ __('finance.payroll_records.sheet.currency') }}</span>
                            </strong>
                        </div>
                        <x-filament::button color="success" icon="heroicon-o-paper-airplane" x-on:click="send()" x-bind:disabled="invalid">
                            {{ __('financial.actions.request_handover') }}
                        </x-filament::button>
                    </div>
                </div>
            @endif
        </div>
    @endif

    <x-slot name="footerActions">
        @if (isset($sheetHandover['handover_id']) && isset($sheetHandover['groups']))
            <x-filament::button color="gray" outlined wire:click="backToSheetHandoverList" wire:loading.attr="disabled">
                {{ __('finance.payroll_records.sheet.custody_back') }}
            </x-filament::button>
        @endif
        <x-filament::button color="gray" wire:click="dismissSheetHandover" wire:loading.attr="disabled">
            {{ __('services_tracking.custody.close') }}
        </x-filament::button>
    </x-slot>
</x-filament::modal>
