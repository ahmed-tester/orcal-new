<x-filament-panels::page>
    {{-- Custom Page Styles & Print Rules --}}
    @include('filament.resources.payroll-records.pages.partials.styles')

    <div class="payroll-container">

        {{-- Top Navigation: Sheet View vs Records History Table & Print Triggers --}}
        @include('filament.resources.payroll-records.pages.partials.header-tabs')

        @if($pageViewTab === 'records')
            {{-- Historical Archive View (Folder Files & Table) --}}
            @include('filament.resources.payroll-records.pages.partials.history-archive')
        @else
            {{-- Interactive Sheet View --}}
            <div id="printable-sheet" style="display: flex; flex-direction: column; gap: 1.25rem;">

                {{-- Formal Printable Header (Displays only when printing) --}}
                @include('filament.resources.payroll-records.pages.partials.print-header')

                {{-- 1. Main Scope & Mode Filter Card --}}
                @include('filament.resources.payroll-records.pages.partials.filters')

                {{-- 2. KPI Summary Cards --}}
                @include('filament.resources.payroll-records.pages.partials.kpi-cards')

                {{-- 3. Actions Toolbar --}}
                @include('filament.resources.payroll-records.pages.partials.toolbar')

                {{-- 4. Interactive Data Table --}}
                @include('filament.resources.payroll-records.pages.partials.sheet-table')

                {{-- 5. Pagination Bar (no-print) --}}
                @include('filament.resources.payroll-records.pages.partials.pagination')

            </div>
        @endif

    </div>

    <x-filament::modal id="payroll-treasury-preview" width="7xl">
        <x-slot name="heading">{{ __('financial.payroll_treasury.heading') }}</x-slot>
        <x-slot name="description">{{ __('financial.payroll_treasury.draft_saved_notice') }}</x-slot>
        @include('filament.financial-approvals.partials.payroll-treasury-preview', ['rows' => $treasuryPreviewRows])
        @if($treasuryPreviewRows === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('financial.payroll_treasury.no_cash_required') }}</p>
        @endif
        @if($previewDeductionCount > 0)
            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('financial.payroll_treasury.deduction_notice', ['count' => $previewDeductionCount]) }}</p>
        @endif
        <x-slot name="footerActions">
            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'payroll-treasury-preview' })">
                {{ __('financial.payroll_treasury.close') }}
            </x-filament::button>
            <x-filament::button wire:click="submitPreviewedPayrollSheet" wire:loading.attr="disabled"
                :disabled="$treasuryPreviewFingerprint === null || collect($treasuryPreviewRows)->contains('sufficient', false) || ($treasuryPreviewRows === [] && $previewDeductionCount === 0)">
                {{ __('financial.payroll_treasury.submit_selected') }}
            </x-filament::button>
        </x-slot>
    </x-filament::modal>
</x-filament-panels::page>
