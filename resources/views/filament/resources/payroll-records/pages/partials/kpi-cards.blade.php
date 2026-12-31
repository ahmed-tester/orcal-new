{{-- 2. KPI Summary Cards --}}
<div class="stats-grid no-print">
    {{-- Card 1: Total Employees --}}
    <div class="stat-card stat-card-blue">
        <div class="stat-info">
            <span class="stat-title">{{ __('finance.payroll_records.sheet.kpi_employees_count') }}</span>
            <div class="stat-num stat-num-blue">
                {{ $this->totals->employees }}
                <span class="stat-unit">{{ __('finance.payroll_records.sheet.employees_unit') }}</span>
            </div>
        </div>
        <div class="stat-icon-wrap stat-icon-blue">
            <x-heroicon-o-users style="width: 1.5rem; height: 1.5rem;" />
        </div>
    </div>

    {{-- Card 2: Total Net --}}
    <div class="stat-card stat-card-indigo">
        <div class="stat-info">
            <span class="stat-title">{{ __('finance.payroll_records.sheet.kpi_total_net') }}</span>
            <div class="stat-num stat-num-indigo">
                {{ number_format($this->totals->net, 2) }}
                <span class="stat-unit">{{ __('finance.payroll_records.sheet.currency') }}</span>
            </div>
        </div>
        <div class="stat-icon-wrap stat-icon-indigo">
            <x-heroicon-o-calculator style="width: 1.5rem; height: 1.5rem;" />
        </div>
    </div>

    {{-- Card 3: Total Paid / Collected --}}
    <div class="stat-card stat-card-emerald">
        <div class="stat-info">
            <span class="stat-title">{{ $operationType === 'payroll' ? __('finance.payroll_records.sheet.kpi_total_paid') : __('finance.payroll_records.sheet.kpi_total_collected') }}</span>
            <div class="stat-num stat-num-emerald">
                {{ number_format($this->totals->paid, 2) }}
                <span class="stat-unit">{{ __('finance.payroll_records.sheet.currency') }}</span>
            </div>
            @if ($operationType === 'collection' && ($this->totals->deductionSettled > 0 || $this->totals->cashCollected > 0))
                <div style="font-size: 0.7rem; color: #047857; margin-top: 0.2rem; display: flex; flex-wrap: wrap; gap: 0.4rem;">
                    <span>{{ __('finance.payroll_records.sheet.kpi_cash_collected_sub', ['amount' => number_format($this->totals->cashCollected, 2)]) }}</span>
                    @if ($this->totals->deductionSettled > 0)
                        <span>• {{ __('finance.payroll_records.sheet.kpi_deduction_settled_sub', ['amount' => number_format($this->totals->deductionSettled, 2)]) }}</span>
                    @endif
                </div>
            @endif
        </div>
        <div class="stat-icon-wrap stat-icon-emerald">
            <x-heroicon-o-check-badge style="width: 1.5rem; height: 1.5rem;" />
        </div>
    </div>

    {{-- Card 4: Total Remaining / Pending --}}
    <div class="stat-card stat-card-amber">
        <div class="stat-info">
            <span class="stat-title">{{ __('finance.payroll_records.sheet.kpi_total_pending') }}</span>
            <div class="stat-num stat-num-amber">
                {{ number_format($this->totals->pending, 2) }}
                <span class="stat-unit">{{ __('finance.payroll_records.sheet.currency') }}</span>
            </div>
            @if ($operationType === 'collection' && $this->totals->deductionReserved > 0)
                <div style="font-size: 0.7rem; color: #b45309; margin-top: 0.2rem;">
                    {{ __('finance.payroll_records.sheet.kpi_available_to_collect_sub', ['amount' => number_format($this->totals->availableForAction, 2)]) }}
                </div>
            @endif
        </div>
        <div class="stat-icon-wrap stat-icon-amber">
            <x-heroicon-o-clock style="width: 1.5rem; height: 1.5rem;" />
        </div>
    </div>

    {{-- Card 5: Under Approval / Pending Confirmation / Reserved Deduction --}}
    <div class="stat-card stat-card-purple">
        <div class="stat-info">
            <span class="stat-title">{{ __('finance.payroll_records.sheet.kpi_under_approval') }}</span>
            <div class="stat-num stat-num-purple">
                {{ number_format($this->totals->underApproval, 2) }}
                <span class="stat-unit">{{ __('finance.payroll_records.sheet.currency') }}</span>
            </div>
            @if ($operationType === 'collection' && $this->totals->deductionReserved > 0)
                <div style="font-size: 0.7rem; color: #6d28d9; margin-top: 0.2rem;">
                    {{ __('finance.payroll_records.sheet.kpi_deduction_reserved_sub', ['amount' => number_format($this->totals->deductionReserved, 2)]) }}
                </div>
            @endif
        </div>
        <div class="stat-icon-wrap stat-icon-purple">
            <x-heroicon-o-document-check style="width: 1.5rem; height: 1.5rem;" />
        </div>
    </div>

    {{-- Card 6: Selected For Action Now --}}
    <div class="stat-card stat-card-sky">
        <div class="stat-info">
            <span class="stat-title">{{ __('finance.payroll_records.sheet.kpi_selected_for_action', ['count' => $selectedForActionCount ?? $this->selectedForActionCount ?? 0]) }}</span>
            <div class="stat-num stat-num-sky">
                {{ number_format($selectedForActionAmount ?? $this->selectedForActionAmount ?? 0, 2) }}
                <span class="stat-unit">{{ __('finance.payroll_records.sheet.currency') }}</span>
            </div>
        </div>
        <div class="stat-icon-wrap stat-icon-sky">
            <x-heroicon-o-cursor-arrow-rays style="width: 1.5rem; height: 1.5rem;" />
        </div>
    </div>
</div>
