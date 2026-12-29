<style>
    .pcm-wrap { display: flex; flex-direction: column; gap: 1rem; }
    .pcm-banner {
        display: flex; align-items: flex-start; gap: 0.625rem;
        padding: 0.75rem 1rem; border-radius: 0.75rem;
        background: #eff6ff; border: 1px solid #bfdbfe; color: #1e3a8a;
        font-size: 0.875rem; line-height: 1.55;
    }
    .dark .pcm-banner { background: rgba(30, 58, 138, 0.25); border-color: rgba(59, 130, 246, 0.35); color: #bfdbfe; }
    .pcm-apply-bar {
        display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem;
        padding: 0.75rem 1rem; border-radius: 0.75rem;
        background: #f8fafc; border: 1px solid #e2e8f0;
    }
    .dark .pcm-apply-bar { background: rgba(30, 41, 59, 0.65); border-color: #334155; }
    .pcm-apply-label { font-size: 0.875rem; font-weight: 600; color: #334155; }
    .dark .pcm-apply-label { color: #e2e8f0; }
    .pcm-apply-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
    .pcm-table-box {
        overflow: auto; max-height: 42vh; border-radius: 0.75rem;
        border: 1px solid #e2e8f0; background: #ffffff;
    }
    .dark .pcm-table-box { border-color: #334155; background: #0f172a; }
    .pcm-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; text-align: start; }
    .pcm-table thead th {
        position: sticky; top: 0; z-index: 1;
        padding: 0.75rem 1rem; text-align: start; font-size: 0.8rem; font-weight: 700;
        background: #f1f5f9; color: #475569; border-bottom: 1px solid #e2e8f0;
        white-space: nowrap;
    }
    .dark .pcm-table thead th { background: #1e293b; color: #cbd5e1; border-bottom-color: #334155; }
    .pcm-table tbody td {
        padding: 0.75rem 1rem; border-bottom: 1px solid #f1f5f9; vertical-align: middle;
        color: #0f172a;
    }
    .dark .pcm-table tbody td { border-bottom-color: #1e293b; color: #f1f5f9; }
    .pcm-table tbody tr:last-child td { border-bottom: none; }
    .pcm-table tbody tr:hover td { background: #f8fafc; }
    .dark .pcm-table tbody tr:hover td { background: rgba(255, 255, 255, 0.03); }
    .pcm-amount { font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; color: #047857; }
    .dark .pcm-amount { color: #34d399; }
    .pcm-cards { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.75rem; }
    @media (max-width: 640px) { .pcm-cards { grid-template-columns: 1fr; } }
    .pcm-card {
        display: flex; align-items: center; justify-content: space-between; gap: 0.75rem;
        padding: 0.875rem 1rem; border-radius: 0.75rem; border: 1px solid #e2e8f0; background: #f8fafc;
    }
    .dark .pcm-card { background: rgba(30, 41, 59, 0.65); border-color: #334155; }
    .pcm-card--cash { background: #ecfdf5; border-color: #a7f3d0; }
    .dark .pcm-card--cash { background: rgba(6, 78, 59, 0.3); border-color: rgba(16, 185, 129, 0.35); }
    .pcm-card--bank { background: #eff6ff; border-color: #bfdbfe; }
    .dark .pcm-card--bank { background: rgba(30, 58, 138, 0.3); border-color: rgba(59, 130, 246, 0.35); }
    .pcm-card-title { font-size: 0.85rem; font-weight: 600; color: #334155; }
    .dark .pcm-card-title { color: #e2e8f0; }
    .pcm-card-val { font-size: 1rem; font-weight: 800; font-variant-numeric: tabular-nums; color: #0f172a; }
    .dark .pcm-card-val { color: #ffffff; }
    .pcm-warn {
        display: flex; align-items: center; gap: 0.5rem;
        padding: 0.75rem 1rem; border-radius: 0.75rem;
        background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; font-size: 0.85rem; font-weight: 500;
    }
    .dark .pcm-warn { background: rgba(127, 29, 29, 0.3); border-color: rgba(239, 68, 68, 0.35); color: #fca5a5; }
    .pcm-footer {
        display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem;
        padding-top: 0.75rem; border-top: 1px solid #e2e8f0;
    }
    .dark .pcm-footer { border-top-color: #334155; }
    .pcm-footer-btns { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
    .pcm-hint { font-size: 0.825rem; color: #64748b; }
    .dark .pcm-hint { color: #94a3b8; }
</style>

<x-filament::modal
    id="collection-methods"
    width="4xl"
    icon="heroicon-o-banknotes"
    icon-color="success"
    :close-by-clicking-away="false"
    :close-by-escaping="false"
    :close-button="false"
>
    <x-slot name="heading">{{ __('finance.payroll_records.sheet.collection_review') }}</x-slot>

    @if ($collectionPreview !== [])
        @php
            $rows = collect($collectionPreview['rows']);
            // Temporary: payroll collection UI restricted to cash custody only until bank transfer confirmation moves to Treasury.
            $methods = $rows->map(fn ($row) => 'cash');
            // $methods = $rows->map(fn ($row) => $row['retry']['method'] ?? '');
            $amounts = $rows->map(fn ($row) => $row['context']['cents']);
            $labels = [
                'cash' => __('financial.payment_methods.cash'),
                // 'bank_transfer' => __('financial.payment_methods.bank_transfer'),
            ];
        @endphp
        <div wire:key="collection-review-{{ $collectionPreview['id'] }}" class="pcm-wrap"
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
            <div class="pcm-banner">
                <x-filament::icon icon="heroicon-m-information-circle" style="width:1.25rem;height:1.25rem;flex-shrink:0;margin-top:0.125rem;" />
                <span>{{ __('finance.payroll_records.sheet.collection_review_hint', ['month' => $payrollMonth]) }}</span>
            </div>

            <div class="pcm-apply-bar">
                <span class="pcm-apply-label">{{ __('finance.payroll_records.sheet.collection_apply_all') }}</span>
                <div class="pcm-apply-actions">
                    <x-filament::button color="success" outlined size="sm" icon="heroicon-o-banknotes" x-on:click="applyAll('cash')">
                        {{ $labels['cash'] }}
                    </x-filament::button>
                    {{-- Temporarily disabled until bank transfer confirmation is handled directly in Treasury.
                    <x-filament::button color="info" outlined size="sm" icon="heroicon-o-building-library" x-on:click="applyAll('bank_transfer')">
                        {{ $labels['bank_transfer'] }}
                    </x-filament::button>
                    --}}
                </div>
            </div>

            <div class="pcm-table-box">
                <table class="pcm-table">
                    <thead>
                        <tr>
                            @foreach (['col_name', 'col_company', 'collection_available', 'collection_method'] as $key)
                                <th>{{ __('finance.payroll_records.sheet.'.$key) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $id => $row)
                            <tr>
                                <td style="font-weight:600;">{{ $row['name'] }}</td>
                                <td>{{ $row['company_name'] }}</td>
                                <td class="pcm-amount">{{ number_format($row['context']['cents'] / 100, 2) }} {{ __('finance.payroll_records.sheet.currency') }}</td>
                                <td style="min-width: 12rem;">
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

            <div class="pcm-cards" style="grid-template-columns: 1fr;">
                <div class="pcm-card pcm-card--cash">
                    <span class="pcm-card-title">{{ $labels['cash'] }} (<span x-text="totals.cash[0]"></span>)</span>
                    <span class="pcm-card-val">
                        <span x-text="(totals.cash[1] / 100).toFixed(2)"></span>
                        <span style="font-size:0.75rem;font-weight:600;">{{ __('finance.payroll_records.sheet.currency') }}</span>
                    </span>
                </div>
                {{-- Temporarily disabled until bank transfer confirmation is handled directly in Treasury.
                <div class="pcm-card pcm-card--bank">
                    <span class="pcm-card-title">{{ $labels['bank_transfer'] }} (<span x-text="totals.bank_transfer[0]"></span>)</span>
                    <span class="pcm-card-val">
                        <span x-text="(totals.bank_transfer[1] / 100).toFixed(2)"></span>
                        <span style="font-size:0.75rem;font-weight:600;">{{ __('finance.payroll_records.sheet.currency') }}</span>
                    </span>
                </div>
                --}}
            </div>

            @if (! ($this->currentCollectorDisplay['linked'] ?? false))
                <div class="pcm-warn" x-show="totals.cash[0] > 0">
                    <x-filament::icon icon="heroicon-m-exclamation-triangle" style="width:1.25rem;height:1.25rem;flex-shrink:0;" />
                    <span>{{ __('finance.payroll_records.sheet.collection_cash_warning') }}</span>
                </div>
            @endif

            <div class="pcm-footer">
                <span class="pcm-hint" x-show="totals.missing > 0">
                    {{ __('finance.payroll_records.sheet.collection_choose_all') }}
                </span>
                <span x-show="totals.missing === 0"></span>
                <div class="pcm-footer-btns">
                    <x-filament::button color="gray" wire:click="cancelCollectionPreview" wire:loading.attr="disabled">
                        {{ __('finance.payroll_records.sheet.collection_cancel') }}
                    </x-filament::button>
                    <x-filament::button color="success" icon="heroicon-s-check-badge" x-bind:disabled="totals.missing > 0"
                        wire:loading.attr="disabled" x-on:click="$wire.confirmCollectionMethods(previewId, { ...methods })">
                        {{ __('finance.payroll_records.sheet.collection_confirm') }}
                    </x-filament::button>
                </div>
            </div>
        </div>
    @else
        <div style="display:flex;justify-content:flex-end;padding-top:0.5rem;">
            <x-filament::button color="gray" wire:click="cancelCollectionPreview" wire:loading.attr="disabled">
                {{ __('finance.payroll_records.sheet.collection_cancel') }}
            </x-filament::button>
        </div>
    @endif
</x-filament::modal>
