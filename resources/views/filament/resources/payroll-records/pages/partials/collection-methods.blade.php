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
        overflow: auto; max-height: 46vh; border-radius: 0.75rem;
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
        padding: 0.75rem 1rem; border-bottom: 1px solid #f1f5f9; vertical-align: top;
        color: #0f172a;
    }
    .dark .pcm-table tbody td { border-bottom-color: #1e293b; color: #f1f5f9; }
    .pcm-table tbody tr:last-child td { border-bottom: none; }
    .pcm-table tbody tr:hover td { background: #f8fafc; }
    .dark .pcm-table tbody tr:hover td { background: rgba(255, 255, 255, 0.03); }
    .pcm-amount { font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; color: #047857; }
    .dark .pcm-amount { color: #34d399; }
    .pcm-deduction-box {
        margin-top: 0.5rem; padding: 0.625rem 0.75rem; border-radius: 0.625rem;
        background: #f8fafc; border: 1px solid #e2e8f0; display: flex; flex-direction: column; gap: 0.5rem;
    }
    .dark .pcm-deduction-box { background: rgba(30, 41, 59, 0.55); border-color: #334155; }
    .pcm-meta-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.4rem 0.75rem; font-size: 0.775rem; }
    @media (max-width: 640px) { .pcm-meta-grid { grid-template-columns: 1fr; } }
    .pcm-meta-item { display: flex; justify-content: space-between; gap: 0.4rem; color: #475569; }
    .dark .pcm-meta-item { color: #cbd5e1; }
    .pcm-meta-val { font-weight: 700; font-variant-numeric: tabular-nums; color: #0f172a; }
    .dark .pcm-meta-val { color: #f8fafc; }
    .pcm-note { font-size: 0.775rem; line-height: 1.45; padding: 0.4rem 0.6rem; border-radius: 0.5rem; }
    .pcm-note--info { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
    .dark .pcm-note--info { background: rgba(30, 58, 138, 0.25); color: #93c5fd; border-color: rgba(59, 130, 246, 0.35); }
    .pcm-note--warn { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
    .dark .pcm-note--warn { background: rgba(120, 53, 15, 0.25); color: #fcd34d; border-color: rgba(245, 158, 11, 0.35); }
    .pcm-note--err { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
    .dark .pcm-note--err { background: rgba(127, 29, 29, 0.25); color: #fca5a5; border-color: rgba(239, 68, 68, 0.35); }
    .pcm-cards { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.75rem; }
    @media (max-width: 640px) { .pcm-cards { grid-template-columns: 1fr; } }
    .pcm-card {
        display: flex; align-items: center; justify-content: space-between; gap: 0.75rem;
        padding: 0.875rem 1rem; border-radius: 0.75rem; border: 1px solid #e2e8f0; background: #f8fafc;
    }
    .dark .pcm-card { background: rgba(30, 41, 59, 0.65); border-color: #334155; }
    .pcm-card--cash { background: #ecfdf5; border-color: #a7f3d0; }
    .dark .pcm-card--cash { background: rgba(6, 78, 59, 0.3); border-color: rgba(16, 185, 129, 0.35); }
    .pcm-card--deduction { background: #f5f3ff; border-color: #ddd6fe; }
    .dark .pcm-card--deduction { background: rgba(76, 29, 149, 0.3); border-color: rgba(139, 92, 246, 0.35); }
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
    width="5xl"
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
            $payrollOptionsMap = $collectionPreview['payroll_options'] ?? [];
            $capabilities = $collectionPreview['capabilities'] ?? [
                'cash' => true,
                'salary_deduction' => false,
                'collector_linked' => (bool) ($this->currentCollectorDisplay['linked'] ?? false),
            ];
            $canCash = (bool) ($capabilities['cash'] ?? false);
            $canDeduction = (bool) ($capabilities['salary_deduction'] ?? false);
            $collectorLinked = (bool) ($capabilities['collector_linked'] ?? false);

            $initialState = [];
            $rowMeta = [];
            foreach ($rows as $empId => $row) {
                $pairKey = $empId.':'.$row['context']['company'];
                $options = $payrollOptionsMap[$pairKey] ?? [];
                $retry = is_array($row['retry'] ?? null) ? $row['retry'] : null;

                $defaultKind = '';
                $defaultPayrollId = '';
                $defaultAmount = '';

                $retryKind = $retry['kind'] ?? $retry['method'] ?? null;
                if ($retry !== null && $retryKind !== null) {
                    if ($retryKind === 'cash' && $canCash) {
                        $defaultKind = 'cash';
                    } elseif ($retryKind === 'salary_deduction' && $canDeduction) {
                        $defaultKind = 'salary_deduction';
                        $defaultPayrollId = (string) ($retry['payroll_record_id'] ?? '');
                        $defaultAmount = isset($retry['amount_halalas'])
                            ? number_format(((int) $retry['amount_halalas']) / 100, 2, '.', '')
                            : '';
                    }
                } elseif ($canCash && ! $canDeduction) {
                    $defaultKind = 'cash';
                } elseif (! $canCash && $canDeduction) {
                    $defaultKind = 'salary_deduction';
                }

                $initialState[(string) $empId] = [
                    'kind' => $defaultKind,
                    'payroll_record_id' => $defaultPayrollId,
                    'amount' => $defaultAmount,
                    'review_notice' => false,
                ];
                $rowMeta[(string) $empId] = [
                    'cents' => (int) $row['context']['cents'],
                    'options' => $options,
                ];
            }
        @endphp

        <div wire:key="collection-review-{{ $collectionPreview['id'] }}" class="pcm-wrap"
            x-data="{
                previewId: @js($collectionPreview['id']),
                submitting: false,
                canCash: @js($canCash),
                canDeduction: @js($canDeduction),
                collectorLinked: @js($collectorLinked),
                confirmCashOverwriteText: @js(__('finance.payroll_records.sheet.collection_apply_cash_confirm')),
                rows: @js($rowMeta),
                selections: @js($initialState),
                parseHalalas(val) {
                    const str = String(val ?? '').trim()
                    if (!/^\d+(?:\.(\d{1,2}))?$/.test(str)) return null
                    const [whole, frac = ''] = str.split('.')
                    const h = (parseInt(whole, 10) * 100) + parseInt(frac.padEnd(2, '0'), 10)
                    return h > 0 ? h : null
                },
                formatSar(halalas) {
                    return (Math.max(0, halalas) / 100).toFixed(2)
                },
                selectedOption(id) {
                    const sel = this.selections[id]
                    if (!sel || !sel.payroll_record_id) return null
                    const opts = this.rows[id]?.options || []
                    return opts.find(o => String(o.id) === String(sel.payroll_record_id)) || null
                },
                maxHalalas(id) {
                    const opt = this.selectedOption(id)
                    if (!opt) return 0
                    return Math.min(this.rows[id].cents, opt.available_halalas)
                },
                onKindChange(id) {
                    const sel = this.selections[id]
                    sel.review_notice = false
                    if (sel.kind !== 'salary_deduction') {
                        sel.payroll_record_id = ''
                        sel.amount = ''
                    }
                },
                onPayrollChange(id) {
                    const sel = this.selections[id]
                    const max = this.maxHalalas(id)
                    if (max > 0) {
                        sel.amount = this.formatSar(max)
                        sel.review_notice = true
                    } else {
                        sel.amount = ''
                        sel.review_notice = false
                    }
                },
                applyCashAll() {
                    if (!this.canCash || !this.collectorLinked) return
                    const hasDeduction = Object.values(this.selections).some(s => s.kind === 'salary_deduction')
                    if (hasDeduction && !window.confirm(this.confirmCashOverwriteText)) return
                    for (const id of Object.keys(this.selections)) {
                        this.selections[id].kind = 'cash'
                        this.selections[id].payroll_record_id = ''
                        this.selections[id].amount = ''
                        this.selections[id].review_notice = false
                    }
                },
                rowValid(id) {
                    const sel = this.selections[id]
                    if (!sel || !sel.kind) return false
                    if (sel.kind === 'cash') {
                        return this.canCash && this.collectorLinked
                    }
                    if (sel.kind === 'salary_deduction') {
                        if (!this.canDeduction) return false
                        const opt = this.selectedOption(id)
                        if (!opt) return false
                        const h = this.parseHalalas(sel.amount)
                        return h !== null && h <= this.maxHalalas(id)
                    }
                    return false
                },
                get totals() {
                    const totals = { cash: [0, 0], deduction: [0, 0], missing: 0 }
                    for (const [id, meta] of Object.entries(this.rows)) {
                        const sel = this.selections[id]
                        if (!this.rowValid(id)) {
                            totals.missing++
                            continue
                        }
                        if (sel.kind === 'cash') {
                            totals.cash[0]++
                            totals.cash[1] += meta.cents
                        } else if (sel.kind === 'salary_deduction') {
                            totals.deduction[0]++
                            totals.deduction[1] += this.parseHalalas(sel.amount) || 0
                        }
                    }
                    return totals
                },
                buildPayload() {
                    const payload = {}
                    for (const [id, sel] of Object.entries(this.selections)) {
                        if (sel.kind === 'cash') {
                            payload[id] = { kind: 'cash' }
                        } else if (sel.kind === 'salary_deduction') {
                            payload[id] = {
                                kind: 'salary_deduction',
                                payroll_record_id: parseInt(sel.payroll_record_id, 10),
                                amount: String(sel.amount ?? '').trim(),
                            }
                        }
                    }
                    return payload
                }
            }">
            <div class="pcm-banner">
                <x-filament::icon icon="heroicon-m-information-circle" style="width:1.25rem;height:1.25rem;flex-shrink:0;margin-top:0.125rem;" />
                <span>{{ __('finance.payroll_records.sheet.collection_review_hint', ['month' => $payrollMonth]) }}</span>
            </div>

            @if ($canCash)
                <div class="pcm-apply-bar">
                    <span class="pcm-apply-label">{{ __('finance.payroll_records.sheet.collection_apply_all') }}</span>
                    <div class="pcm-apply-actions">
                        <x-filament::button
                            color="success"
                            outlined
                            size="sm"
                            icon="heroicon-o-banknotes"
                            x-bind:disabled="!collectorLinked"
                            x-on:click="applyCashAll()"
                        >
                            {{ __('financial.payment_methods.cash') }}
                        </x-filament::button>
                    </div>
                </div>
            @endif

            <div class="pcm-table-box">
                <table class="pcm-table">
                    <thead>
                        <tr>
                            <th>{{ __('finance.payroll_records.sheet.col_name') }}</th>
                            <th>{{ __('finance.payroll_records.sheet.col_company') }}</th>
                            <th>{{ __('finance.payroll_records.sheet.collection_available') }}</th>
                            <th>{{ __('finance.payroll_records.sheet.collection_method') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $id => $row)
                            @php $idKey = (string) $id; @endphp
                            <tr>
                                <td style="font-weight:600;">{{ $row['name'] }}</td>
                                <td>{{ $row['company_name'] }}</td>
                                <td class="pcm-amount">
                                    {{ number_format($row['context']['cents'] / 100, 2) }}
                                    {{ __('finance.payroll_records.sheet.currency') }}
                                </td>
                                <td style="min-width: 19rem;">
                                    <x-filament::input.wrapper>
                                        <x-filament::input.select
                                            x-model="selections['{{ $idKey }}'].kind"
                                            x-on:change="onKindChange('{{ $idKey }}')"
                                            aria-label="{{ __('finance.payroll_records.sheet.collection_method') }} — {{ $row['name'] }}"
                                        >
                                            <option value="">{{ __('finance.payroll_records.sheet.collection_choose') }}</option>
                                            @if ($canCash)
                                                <option value="cash">{{ __('financial.payment_methods.cash') }}</option>
                                            @endif
                                            @if ($canDeduction)
                                                <option value="salary_deduction">{{ __('finance.payroll_records.sheet.collection_method_deduction') }}</option>
                                            @endif
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>

                                    @if ($canDeduction)
                                        <div class="pcm-deduction-box" x-show="selections['{{ $idKey }}'].kind === 'salary_deduction'" x-cloak>
                                            <template x-if="(rows['{{ $idKey }}'].options || []).length === 0">
                                                <div class="pcm-note pcm-note--err">
                                                    {{ __('finance.payroll_records.sheet.collection_no_eligible_payroll') }}
                                                </div>
                                            </template>

                                            <template x-if="(rows['{{ $idKey }}'].options || []).length > 0">
                                                <div style="display:flex;flex-direction:column;gap:0.5rem;">
                                                    <x-filament::input.wrapper>
                                                        <x-filament::input.select
                                                            x-model="selections['{{ $idKey }}'].payroll_record_id"
                                                            x-on:change="onPayrollChange('{{ $idKey }}')"
                                                            aria-label="{{ __('finance.payroll_records.sheet.collection_payroll_select') }} — {{ $row['name'] }}"
                                                        >
                                                            <option value="">{{ __('finance.payroll_records.sheet.collection_payroll_select') }}</option>
                                                            <template x-for="opt in rows['{{ $idKey }}'].options" :key="opt.id">
                                                                <option :value="String(opt.id)" x-text="opt.label"></option>
                                                            </template>
                                                        </x-filament::input.select>
                                                    </x-filament::input.wrapper>

                                                    <template x-if="selectedOption('{{ $idKey }}')">
                                                        <div style="display:flex;flex-direction:column;gap:0.45rem;">
                                                            <div class="pcm-meta-grid">
                                                                <div class="pcm-meta-item">
                                                                    <span>{{ __('finance.payroll_records.sheet.collection_payroll_available') }}:</span>
                                                                    <span class="pcm-meta-val" x-text="formatSar(selectedOption('{{ $idKey }}').available_halalas) + ' {{ __('finance.payroll_records.sheet.currency') }}'"></span>
                                                                </div>
                                                                <div class="pcm-meta-item">
                                                                    <span>{{ __('finance.payroll_records.sheet.collection_deduction_max') }}:</span>
                                                                    <span class="pcm-meta-val" x-text="formatSar(maxHalalas('{{ $idKey }}')) + ' {{ __('finance.payroll_records.sheet.currency') }}'"></span>
                                                                </div>
                                                            </div>

                                                            <div style="display:flex;align-items:center;gap:0.5rem;">
                                                                <label style="font-size:0.775rem;font-weight:600;white-space:nowrap;">
                                                                    {{ __('finance.payroll_records.sheet.collection_deduction_amount') }}:
                                                                </label>
                                                                <x-filament::input.wrapper style="flex:1;">
                                                                    <x-filament::input
                                                                        type="text"
                                                                        inputmode="decimal"
                                                                        x-model="selections['{{ $idKey }}'].amount"
                                                                        x-on:input="selections['{{ $idKey }}'].review_notice = false"
                                                                    />
                                                                </x-filament::input.wrapper>
                                                            </div>

                                                            <template x-if="selections['{{ $idKey }}'].review_notice">
                                                                <div class="pcm-note pcm-note--info">
                                                                    {{ __('finance.payroll_records.sheet.collection_deduction_review_amount') }}
                                                                </div>
                                                            </template>

                                                            <template x-if="parseHalalas(selections['{{ $idKey }}'].amount) === null">
                                                                <div class="pcm-note pcm-note--err">
                                                                    {{ __('financial.errors.invalid_amount_precision') }}
                                                                </div>
                                                            </template>

                                                            <template x-if="parseHalalas(selections['{{ $idKey }}'].amount) !== null && parseHalalas(selections['{{ $idKey }}'].amount) > maxHalalas('{{ $idKey }}')">
                                                                <div class="pcm-note pcm-note--err">
                                                                    {{ __('finance.payroll_records.sheet.collection_deduction_exceeds_max') }}
                                                                </div>
                                                            </template>

                                                            <template x-if="parseHalalas(selections['{{ $idKey }}'].amount) !== null && parseHalalas(selections['{{ $idKey }}'].amount) <= maxHalalas('{{ $idKey }}')">
                                                                <div style="display:flex;flex-direction:column;gap:0.35rem;">
                                                                    <div class="pcm-meta-grid">
                                                                        <div class="pcm-meta-item">
                                                                            <span>{{ __('finance.payroll_records.sheet.collection_after_reserve_collection') }}:</span>
                                                                            <span class="pcm-meta-val" x-text="formatSar(rows['{{ $idKey }}'].cents - parseHalalas(selections['{{ $idKey }}'].amount)) + ' {{ __('finance.payroll_records.sheet.currency') }}'"></span>
                                                                        </div>
                                                                        <div class="pcm-meta-item">
                                                                            <span>{{ __('finance.payroll_records.sheet.collection_after_reserve_payroll') }}:</span>
                                                                            <span class="pcm-meta-val" x-text="formatSar(selectedOption('{{ $idKey }}').available_halalas - parseHalalas(selections['{{ $idKey }}'].amount)) + ' {{ __('finance.payroll_records.sheet.currency') }}'"></span>
                                                                        </div>
                                                                    </div>

                                                                    <template x-if="(selectedOption('{{ $idKey }}').available_halalas - parseHalalas(selections['{{ $idKey }}'].amount)) === 0">
                                                                        <div class="pcm-note pcm-note--warn">
                                                                            {{ __('finance.payroll_records.sheet.collection_zero_cash_notice') }}
                                                                            <template x-if="selectedOption('{{ $idKey }}').existing_reserved_count > 0">
                                                                                <div style="margin-top:0.25rem;" x-text="@js(__('finance.payroll_records.sheet.collection_prior_reservations_notice', ['count' => '__COUNT__', 'amount' => '__AMOUNT__'])).replace('__COUNT__', selectedOption('{{ $idKey }}').existing_reserved_count).replace('__AMOUNT__', formatSar(selectedOption('{{ $idKey }}').existing_reserved_halalas))"></div>
                                                                            </template>
                                                                        </div>
                                                                    </template>

                                                                    <template x-if="(rows['{{ $idKey }}'].cents - parseHalalas(selections['{{ $idKey }}'].amount)) > 0">
                                                                        <div class="pcm-note pcm-note--info">
                                                                            {{ __('finance.payroll_records.sheet.collection_partial_archive_hint') }}
                                                                        </div>
                                                                    </template>
                                                                </div>
                                                            </template>
                                                        </div>
                                                    </template>
                                                </div>
                                            </template>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="pcm-cards" style="grid-template-columns: repeat({{ ($canCash && $canDeduction) ? 2 : 1 }}, minmax(0, 1fr));">
                @if ($canCash)
                    <div class="pcm-card pcm-card--cash">
                        <span class="pcm-card-title">{{ __('financial.payment_methods.cash') }} (<span x-text="totals.cash[0]"></span>)</span>
                        <span class="pcm-card-val">
                            <span x-text="formatSar(totals.cash[1])"></span>
                            <span style="font-size:0.75rem;font-weight:600;">{{ __('finance.payroll_records.sheet.currency') }}</span>
                        </span>
                    </div>
                @endif

                @if ($canDeduction)
                    <div class="pcm-card pcm-card--deduction">
                        <span class="pcm-card-title">{{ __('finance.payroll_records.sheet.collection_deduction_card_title') }} (<span x-text="totals.deduction[0]"></span>)</span>
                        <span class="pcm-card-val">
                            <span x-text="formatSar(totals.deduction[1])"></span>
                            <span style="font-size:0.75rem;font-weight:600;">{{ __('finance.payroll_records.sheet.currency') }}</span>
                        </span>
                    </div>
                @endif
            </div>

            @if ($canCash && ! $collectorLinked)
                <div class="pcm-warn" x-show="Object.values(selections).some(s => s.kind === 'cash')">
                    <x-filament::icon icon="heroicon-m-exclamation-triangle" style="width:1.25rem;height:1.25rem;flex-shrink:0;" />
                    <span>{{ __('finance.payroll_records.sheet.collection_cash_warning') }}</span>
                </div>
            @endif

            <div class="pcm-footer">
                <span class="pcm-hint" x-show="totals.missing > 0">
                    {{ __('finance.payroll_records.sheet.collection_choose_all') }}
                    (<span x-text="totals.missing"></span>)
                </span>
                <span x-show="totals.missing === 0"></span>
                <div class="pcm-footer-btns">
                    <x-filament::button color="gray" wire:click="cancelCollectionPreview" wire:loading.attr="disabled">
                        {{ __('finance.payroll_records.sheet.collection_cancel') }}
                    </x-filament::button>
                    <x-filament::button
                        color="success"
                        icon="heroicon-s-check-badge"
                        x-bind:disabled="submitting || totals.missing > 0"
                        wire:loading.attr="disabled"
                        x-on:click="if (submitting || totals.missing > 0) return; submitting = true; $wire.confirmCollectionMethods(previewId, buildPayload()).finally(() => { submitting = false })"
                    >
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
