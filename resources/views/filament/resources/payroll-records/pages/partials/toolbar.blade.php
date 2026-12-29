{{-- 3. Actions Toolbar --}}
<div class="payroll-toolbar no-print">
    {{-- Segmented View Filter (All / Paid / Unpaid) --}}
    <div class="payroll-toolbar-scopes dark:bg-slate-800 dark:border-slate-700">
        <button
            type="button"
            wire:click="setPaymentScope('all')"
            class="scope-pill-btn {{ $paymentScope === 'all' ? 'scope-pill-btn-active' : 'scope-pill-btn-inactive' }}"
        >
            <span>{{ __('finance.payroll_records.sheet.scope_all') }}</span>
            <span style="font-family: monospace; font-size: 0.7rem; opacity: 0.85; background: rgba(255,255,255,0.2); padding: 0.05rem 0.35rem; border-radius: 9999px;">({{ $countAll }})</span>
        </button>

        <button
            type="button"
            wire:click="setPaymentScope('paid')"
            class="scope-pill-btn {{ $paymentScope === 'paid' ? 'scope-pill-btn-active' : 'scope-pill-btn-inactive' }}"
        >
            <x-heroicon-m-check-circle style="width: 0.95rem; height: 0.95rem; color: #10b981;" />
            <span>{{ $operationType === 'payroll' ? __('finance.payroll_records.sheet.scope_paid_payroll') : __('finance.payroll_records.sheet.scope_paid_collection') }}</span>
            <span style="font-family: monospace; font-size: 0.7rem; opacity: 0.85; background: rgba(255,255,255,0.2); padding: 0.05rem 0.35rem; border-radius: 9999px;">({{ $countPaid }})</span>
        </button>

        <button
            type="button"
            wire:click="setPaymentScope('unpaid')"
            class="scope-pill-btn {{ $paymentScope === 'unpaid' ? 'scope-pill-btn-active' : 'scope-pill-btn-inactive' }}"
        >
            <x-heroicon-m-clock style="width: 0.95rem; height: 0.95rem; color: #f59e0b;" />
            <span>{{ $operationType === 'payroll' ? __('finance.payroll_records.sheet.scope_unpaid_payroll') : __('finance.payroll_records.sheet.scope_unpaid_collection') }}</span>
            <span style="font-family: monospace; font-size: 0.7rem; opacity: 0.85; background: rgba(255,255,255,0.2); padding: 0.05rem 0.35rem; border-radius: 9999px;">({{ $countUnpaid }})</span>
        </button>
    </div>

    <div class="payroll-toolbar-actions">
        {{-- Bulk Amount Input & Tool (Basic Salary for Payroll / Obligation Amount for Collection) --}}
        <div style="display: flex; gap: 0.35rem; align-items: center; background: #f8fafc; padding: 0.2rem 0.5rem; border-radius: 0.7rem; border: 1px solid #cbd5e1; flex-shrink: 0;" class="dark:bg-slate-800 dark:border-slate-700">
            <label style="font-size: 0.725rem; font-weight: 700; color: #475569; white-space: nowrap;" class="dark:text-slate-300">
                {{ $operationType === 'payroll' ? '💵 ' . __('finance.payroll_records.sheet.bulk_salary_title') : '📥 ' . __('finance.payroll_records.sheet.bulk_collection_title') }}:
            </label>
            <input
                type="number"
                step="0.01"
                min="0"
                wire:model.defer="bulkBasicSalary"
                placeholder="{{ $operationType === 'payroll' ? __('finance.payroll_records.sheet.bulk_salary_placeholder') : __('finance.payroll_records.sheet.bulk_collection_placeholder') }}"
                style="width: 110px; padding: 0.3rem 0.45rem; font-size: 0.75rem; font-family: monospace; font-weight: 700; border: 1px solid #cbd5e1; border-radius: 0.5rem; background: #ffffff;"
                class="dark:bg-slate-900 dark:border-slate-600 dark:text-white"
            />
            <button
                type="button"
                wire:click="applyBulkBasicSalary"
                wire:loading.attr="disabled"
                style="padding: 0.32rem 0.6rem; font-size: 0.725rem; font-weight: 700; border-radius: 0.5rem; background: #0284c7; color: #ffffff; border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 0.25rem; white-space: nowrap; transition: background 0.15s ease;"
                onmouseover="this.style.background='#0369a1'"
                onmouseout="this.style.background='#0284c7'"
                title="{{ __('finance.payroll_records.sheet.bulk_salary_apply') }}"
            >
                <x-heroicon-m-sparkles style="width: 0.85rem; height: 0.85rem;" />
                <span>{{ __('finance.payroll_records.sheet.bulk_salary_apply') }}</span>
            </button>
        </div>

        @if($this->canRequestSheetHandover && $hasSheetCustody)
            <x-filament::button size="sm" class="whitespace-nowrap" color="warning" icon="heroicon-o-inbox-arrow-down"
                wire:click="openSheetHandover" wire:loading.attr="disabled">
                {{ __('finance.payroll_records.sheet.custody_title') }}
            </x-filament::button>
        @endif

        {{-- @if($this->canSaveSheetDraft)
        <x-filament::button size="sm" class="whitespace-nowrap" color="gray" icon="heroicon-o-document" wire:click="savePayrollDraft" wire:loading.attr="disabled">
            {{ __('financial.payroll_treasury.save_draft') }}
        </x-filament::button>
        @endif --}}

        @if($operationType === 'payroll')
            @if(auth()->user()?->isSuperAdmin() || auth()->user()?->can('submit_financial_request'))
                <x-filament::button size="sm" class="whitespace-nowrap" color="info" icon="heroicon-o-banknotes" wire:click="previewPayrollTreasury" wire:loading.attr="disabled" :disabled="$selectedForActionCount === 0">
                    {{ __('financial.payroll_treasury.save_and_preview') }}
                </x-filament::button>
            @endif
        @elseif($this->canExecuteCollectionSheet)
            <x-filament::button size="sm" class="whitespace-nowrap" color="success" icon="heroicon-s-check-badge" wire:click="savePayrollSheet" wire:loading.attr="disabled" :disabled="$selectedForActionCount === 0">
                {{ __('finance.payroll_records.sheet.collect_selected_btn') }}
            </x-filament::button>
        @endif

        @if($operationType === 'collection' && ($collectorDisplay = $this->currentCollectorDisplay))
        <div
            style="display: flex; align-items: center; gap: 0.45rem; background: {{ $collectorDisplay['linked'] ? '#f8fafc' : '#fef2f2' }}; border: 1px solid {{ $collectorDisplay['linked'] ? '#cbd5e1' : '#fca5a5' }}; padding: 0.35rem 0.65rem; border-radius: 0.6rem;"
            class="dark:bg-slate-800 dark:border-slate-700"
            title="{{ __('financial.fields.payroll_collection_custody_hint') }}"
        >
            <span style="font-size: 0.75rem; font-weight: 700; color: #334155; white-space: nowrap;" class="dark:text-slate-300">
                {{ __('financial.fields.payroll_collector_readonly') }}:
            </span>
            <span style="font-size: 0.775rem; font-weight: 700; color: {{ $collectorDisplay['linked'] ? '#0f172a' : '#b91c1c' }}; white-space: nowrap;" class="{{ $collectorDisplay['linked'] ? 'dark:text-white' : 'dark:text-red-400' }}">
                {{ $collectorDisplay['name'] }}
            </span>
        </div>
        @endif
    </div>
</div>
