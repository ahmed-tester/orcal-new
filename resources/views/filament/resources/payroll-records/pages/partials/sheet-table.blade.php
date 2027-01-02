{{-- 4. Interactive Data Table --}}
<div class="payroll-table-wrap" id="payroll-table-container">
    {{-- Table Top Header Bar --}}
    <div class="payroll-table-header-bar">
        <div style="display: flex; align-items: center; gap: 0.65rem; flex-wrap: wrap;">
            <span style="font-weight: 800; font-size: 0.925rem; color: #0f172a;" class="dark:text-white">
                @if($nationalityScope === 'foreign')
                    {{ $operationType === 'payroll' ? __('finance.payroll_records.sheet.title_payroll_foreign', ['month' => $payrollMonth]) : __('finance.payroll_records.sheet.title_collection_foreign', ['month' => $payrollMonth]) }}
                @elseif($nationalityScope === 'owner')
                    {{ $operationType === 'payroll' ? __('finance.payroll_records.sheet.title_payroll_owner', ['month' => $payrollMonth]) : __('finance.payroll_records.sheet.title_collection_owner', ['month' => $payrollMonth]) }}
                @else
                    {{ $operationType === 'payroll' ? __('finance.payroll_records.sheet.title_payroll_saudi', ['month' => $payrollMonth]) : __('finance.payroll_records.sheet.title_collection_saudi', ['month' => $payrollMonth]) }}
                @endif
            </span>
            <span style="font-size: 0.725rem; font-weight: 700; padding: 0.15rem 0.6rem; border-radius: 9999px; background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd;">
                {{ $payrollMonth }}
            </span>
            @if(!empty($employeeRows))
                <span style="font-size: 0.725rem; font-weight: 600; color: #64748b;">
                    ({{ count($employeeRows) }} {{ __('finance.payroll_records.sheet.employees_unit') }})
                </span>
            @endif
            @if($paymentScope === 'paid')
                <span style="font-size: 0.725rem; font-weight: 700; padding: 0.15rem 0.6rem; border-radius: 9999px; background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0;">
                    ✓ {{ $operationType === 'payroll' ? __('finance.payroll_records.sheet.scope_paid_payroll') : __('finance.payroll_records.sheet.scope_paid_collection') }}
                </span>
            @elseif($paymentScope === 'unpaid')
                <span style="font-size: 0.725rem; font-weight: 700; padding: 0.15rem 0.6rem; border-radius: 9999px; background: #fef3c7; color: #b45309; border: 1px solid #fde68a;">
                    ⏳ {{ $operationType === 'payroll' ? __('finance.payroll_records.sheet.scope_unpaid_payroll') : __('finance.payroll_records.sheet.scope_unpaid_collection') }}
                </span>
            @endif
        </div>

        {{-- Quick Horizontal Scroll Controls --}}
        <div class="no-print" style="display: flex; align-items: center; gap: 0.35rem;">
            <button
                type="button"
                onclick="scrollPayrollTable('right')"
                style="padding: 0.25rem 0.65rem; font-size: 0.75rem; font-weight: 700; border-radius: 0.5rem; background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; cursor: pointer; display: inline-flex; align-items: center; gap: 0.25rem;"
                title="{{ __('finance.payroll_records.sheet.scroll_right') }}"
            >
                <span>{{ __('finance.payroll_records.sheet.scroll_right') }}</span>
            </button>
            <button
                type="button"
                onclick="scrollPayrollTable('left')"
                style="padding: 0.25rem 0.65rem; font-size: 0.75rem; font-weight: 700; border-radius: 0.5rem; background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; cursor: pointer; display: inline-flex; align-items: center; gap: 0.25rem;"
                title="{{ __('finance.payroll_records.sheet.scroll_left') }}"
            >
                <span>{{ __('finance.payroll_records.sheet.scroll_left') }}</span>
            </button>
        </div>
    </div>

    {{-- Top Scrollbar Track (Synchronized with table scroll) --}}
    <div id="payroll-top-scroll" class="no-print" style="overflow-x: auto; overflow-y: hidden; height: 18px; background: #e2e8f0; border-bottom: 2px solid #cbd5e1; border-top: 1px solid #e2e8f0;">
        <div id="payroll-top-scroll-inner" style="height: 1px;"></div>
    </div>

    {{-- Inner scrollable table wrap --}}
    <div id="payroll-table-scroll" style="overflow-x: auto;">
        <table class="payroll-table" id="payroll-main-table">
            <thead>
                @php
                    $selectableRows = collect($employeeRows)->filter(fn (array $row): bool => ! empty($row['can_select_for_action']) && empty($sheetDraftEdits[$row['employee_id']]['conflicted']));
                    $allChecked = $selectableRows->isNotEmpty() && $selectableRows->every(fn (array $row): bool => ! empty($checkedEmployees[$row['employee_id']]));
                @endphp
                <tr>
                    <th style="text-align: center; width: 45px;">{{ __('finance.payroll_records.sheet.serial') }}</th>
                    <th style="text-align: right; min-width: 180px;">
                        <div style="display: flex; align-items: center; gap: 0.5rem;">
                            <input
                                type="checkbox"
                                class="no-print"
                                wire:key="sheet-select-all-{{ $operationType }}-{{ (int) $allChecked }}"
                                wire:click="toggleCheckAll({{ $allChecked ? 'false' : 'true' }})"
                                @checked($allChecked)
                                @disabled($selectableRows->isEmpty())
                                style="width: 1.15rem; height: 1.15rem; border-radius: 0.25rem; accent-color: #16a34a; cursor: pointer; flex-shrink: 0;"
                                title="{{ $allChecked ? __('finance.payroll_records.sheet.btn_deselect_all') : __('finance.payroll_records.sheet.btn_select_all') }}"
                            />
                            <span>{{ __('finance.payroll_records.sheet.col_name') }}</span>
                        </div>
                    </th>
                    <th style="text-align: center; width: 110px;">{{ __('finance.payroll_records.sheet.col_identity') }}</th>
                    <th style="text-align: center; min-width: 110px;">{{ __('finance.payroll_records.sheet.col_company') }}</th>
                    <th style="text-align: center; width: 105px;">
                        {{ $operationType === 'collection' ? __('finance.payroll_records.sheet.col_collection_amount') : __('finance.payroll_records.sheet.col_basic') }}
                    </th>
                    @if($operationType === 'payroll')
                        <th style="text-align: center; width: 80px;">{{ __('finance.payroll_records.sheet.col_additions') }}</th>
                        <th style="text-align: center; width: 80px;">{{ __('finance.payroll_records.sheet.col_deductions') }}</th>
                    @endif
                    <th style="text-align: center; width: 100px;">{{ __('finance.payroll_records.sheet.col_net') }}</th>
                    <th style="text-align: center; width: 95px; color: #86efac;">{{ __('finance.payroll_records.sheet.col_paid') }}</th>
                    <th style="text-align: center; width: 95px; color: #fde047;">{{ __('finance.payroll_records.sheet.col_remaining') }}</th>
                    <th style="text-align: center; width: 100px;">{{ __('finance.payroll_records.sheet.col_phone') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($this->paginatedRows as $index => $row)
                    @php
                        $empId = $row['employee_id'];
                        $serialNumber = ($sheetPerPage === 'all' ? 0 : ($sheetPage - 1) * (int)$sheetPerPage) + $index + 1;
                        $basicAmount = (float) ($row['basic_salary'] ?? 0);
                        $additionAmount = (float) ($row['additional_amount'] ?? 0);
                        $deductionAmount = (float) ($row['deduction_amount'] ?? 0);
                        $netAmount = (float) ($row['net_amount'] ?? 0);
                        $paidAmount = (float) ($row['paid_amount'] ?? 0);
                        $remainingAmount = (float) ($row['remaining_amount'] ?? 0);
                        $underApprovalAmount = (float) ($row['under_approval_amount'] ?? 0);
                        $reservedDeductionAmount = (float) ($row['reserved_deduction_amount'] ?? 0);
                        $availableForAction = (float) ($row['available_for_action'] ?? $remainingAmount);
                        $hasDraftConflict = ! empty($sheetDraftEdits[$empId]['conflicted']);
                        $canSelectForAction = ! empty($row['can_select_for_action']) && ! $hasDraftConflict;
                        $isSelected = $canSelectForAction && ! empty($checkedEmployees[$empId]);
                        $isProtected = ! empty($row['is_protected']);
                        $canEditAmount = ! $isProtected && ! $hasDraftConflict;
                        $isFullyPaid = ! empty($row['is_paid']);
                        $isPartiallyPaid = (! $isFullyPaid && $paidAmount > 0);
                    @endphp
                    <tr style="{{ $isFullyPaid ? 'background: #f0fdf4;' : ($isPartiallyPaid ? 'background: #fffbeb;' : '') }}">
                        {{-- 1. Serial Number --}}
                        <td
                            style="text-align: center; font-weight: 800; font-family: monospace; cursor: pointer; color: #64748b;"
                            wire:click="openEmployeeRecord({{ $empId }})"
                            title="{{ __('finance.payroll_records.sheet.open_title') }}"
                        >
                            {{ $serialNumber }}.
                        </td>

                        {{-- 2. Employee Name with Checkbox --}}
                        <td style="text-align: right;">
                            <div style="display: flex; align-items: center; gap: 0.5rem;">
                                <input
                                    type="checkbox"
                                    class="no-print"
                                    wire:key="sheet-select-{{ $operationType }}-{{ $empId }}-{{ (int) $isSelected }}"
                                    wire:click.stop="toggleEmployeeCheck({{ $empId }})"
                                    @checked($isSelected)
                                    @disabled(! $canSelectForAction)
                                    style="width: 1.15rem; height: 1.15rem; border-radius: 0.25rem; accent-color: #16a34a; cursor: {{ $canSelectForAction ? 'pointer' : 'not-allowed' }}; flex-shrink: 0;"
                                    title="{{ $hasDraftConflict ? __('finance.payroll_records.sheet.row_conflict_warning') : (($checkedEmployees[$empId] ?? false) ? __('finance.payroll_records.sheet.deselect_for_action') : __('finance.payroll_records.sheet.select_for_action')) }}"
                                />
                                @if ($operationType === 'collection' && $isProtected && ! $canSelectForAction && $availableForAction > 0)
                                    <span class="no-print text-xs text-gray-500">{{ __('finance.payroll_records.sheet.collection_from_records') }}</span>
                                @endif
                                {{-- Print checkmark: Only for confirmed paid rows in paid/all scope. Never from checkbox selection. --}}
                                @if($isFullyPaid && $paymentScope !== 'unpaid')
                                    <span class="print-only" style="display: none; font-size: 0.95rem; color: #16a34a; font-weight: 900; margin-left: 0.25rem;">✓</span>
                                @endif
                                <div style="flex: 1; min-width: 0;">
                                    <div
                                        style="font-weight: 800; font-size: 0.85rem; color: #2563eb; display: flex; align-items: center; justify-content: space-between; gap: 0.35rem; cursor: pointer;"
                                        wire:click="openEmployeeRecord({{ $empId }})"
                                        title="{{ __('finance.payroll_records.sheet.open_title') }}"
                                    >
                                        <span style="display: inline-flex; align-items: center; gap: 0.25rem;">
                                            {{ $row['name'] }}
                                            <x-heroicon-m-arrow-top-right-on-square style="width: 0.85rem; height: 0.85rem; color: #3b82f6;" class="no-print" />
                                        </span>
                                    </div>
                                    <div class="no-print" style="font-size: 0.7rem; color: #64748b; margin-top: 0.15rem; display: flex; gap: 0.35rem; align-items: center; flex-wrap: wrap;">
                                        <span style="font-family: monospace; background: #e2e8f0; padding: 0.05rem 0.3rem; border-radius: 0.25rem; font-weight: 600;">🆔 {{ $row['employee_number'] }}</span>
                                        @if(!empty($row['record_number']))
                                            <span style="color: #2563eb; font-weight: 700; direction: ltr; display: inline-block;">{{ $row['record_number'] }}</span>
                                        @endif
                                        @if($underApprovalAmount > 0)
                                            <span style="background: #f3e8ff; color: #7e22ce; padding: 0.05rem 0.35rem; border-radius: 0.25rem; font-weight: 700;">
                                                {{ __('finance.payroll_records.sheet.badge_under_approval', ['amount' => number_format($underApprovalAmount, 2)]) }}
                                            </span>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </td>

                        {{-- 3. National ID / Iqama Number --}}
                        <td
                            style="text-align: center; cursor: pointer;"
                            wire:click="openEmployeeRecord({{ $empId }})"
                            title="{{ __('finance.payroll_records.sheet.open_title') }}"
                        >
                            <div style="font-family: monospace; font-weight: 700; color: #1e293b;" class="dark:text-white">{{ $row['iqama_number'] }}</div>
                            @if(!empty($row['iqama_expiry_gregorian']) && $row['iqama_expiry_gregorian'] !== '—')
                                <div style="font-size: 0.68rem; color: #64748b; font-family: monospace;">
                                    {{ __('finance.payroll_records.sheet.expiry_prefix') }} {{ $row['iqama_expiry_gregorian'] }}
                                </div>
                            @endif
                        </td>

                        {{-- 4. Company --}}
                        <td style="text-align: center; font-size: 0.8rem; font-weight: 600; color: #334155;" class="dark:text-slate-300">
                            {{ $row['company_name'] }}
                        </td>

                        {{-- 5. Basic Salary (Payroll) or Obligation Amount (Collection) --}}
                        @php
                            $editableAmount = $operationType === 'collection' ? $netAmount : $basicAmount;
                        @endphp
                        <td style="text-align: center;">
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                class="no-print"
                                wire:key="sheet-amount-{{ $operationType }}-{{ $empId }}-{{ number_format($editableAmount, 2, '.', '') }}"
                                value="{{ $editableAmount }}"
                                wire:change="updateRowBasicSalary({{ $empId }}, $event.target.value)"
                                @disabled(! $canEditAmount)
                                style="width: 85px; text-align: center; font-family: monospace; font-weight: 700; font-size: 0.825rem; border: 1px solid #cbd5e1; border-radius: 0.35rem; padding: 0.2rem 0.35rem; background: {{ $canEditAmount ? '#ffffff' : '#f1f5f9' }}; cursor: {{ $canEditAmount ? 'text' : 'not-allowed' }};"
                                title="{{ $hasDraftConflict ? __('finance.payroll_records.sheet.row_conflict_warning') : ($isProtected ? __('finance.payroll_records.sheet.row_protected_warning') : __('finance.payroll_records.sheet.tip')) }}"
                            />
                            <span class="print-only" style="display: none; font-family: monospace; font-weight: 700; font-size: 0.825rem; color: #334155;">
                                {{ number_format($editableAmount, 2) }}
                            </span>
                        </td>

                        @if($operationType === 'payroll')
                            {{-- 6. Additions --}}
                            <td style="text-align: center; font-family: monospace; font-weight: 700; font-size: 0.825rem; color: {{ $additionAmount > 0 ? '#15803d' : '#94a3b8' }};">
                                {{ $additionAmount > 0 ? '+' . number_format($additionAmount, 2) : '—' }}
                            </td>

                            {{-- 7. Deductions --}}
                            <td style="text-align: center; font-family: monospace; font-weight: 700; font-size: 0.825rem; color: {{ $deductionAmount > 0 ? '#b91c1c' : '#94a3b8' }};">
                                {{ $deductionAmount > 0 ? '-' . number_format($deductionAmount, 2) : '—' }}
                            </td>
                        @endif

                        {{-- 8. Net Amount --}}
                        <td
                            style="text-align: center; font-family: monospace; font-weight: 900; font-size: 0.875rem; color: #0f172a; background: rgba(241, 245, 249, 0.7); cursor: pointer;"
                            wire:click="openEmployeeRecord({{ $empId }})"
                            title="{{ __('finance.payroll_records.sheet.open_title') }}"
                            class="dark:text-white"
                        >
                            {{ number_format($netAmount, 2) }}
                        </td>

                        {{-- 9. Paid Amount --}}
                        <td style="text-align: center; font-family: monospace; font-weight: 900; font-size: 0.875rem; color: #15803d; background: rgba(240, 253, 244, 0.7);">
                            {{ number_format($paidAmount, 2) }}
                        </td>

                        {{-- 10. Remaining Amount --}}
                        <td style="text-align: center; font-family: monospace; font-weight: 900; font-size: 0.875rem; color: {{ $remainingAmount > 0 ? '#d97706' : '#94a3b8' }}; background: {{ $remainingAmount > 0 ? 'rgba(254, 243, 199, 0.5)' : 'transparent' }};">
                            <div>{{ number_format($remainingAmount, 2) }}</div>
                            @if($reservedDeductionAmount > 0)
                                <div style="margin-top: 0.2rem; display: flex; flex-direction: column; align-items: center; gap: 0.12rem; font-family: inherit; font-weight: 700; font-size: 0.68rem; line-height: 1.25; white-space: nowrap;">
                                    <span style="padding: 0.08rem 0.4rem; border-radius: 9999px; background: #f3e8ff; color: #6d28d9; border: 1px solid #d8b4fe;">
                                        {{ __('finance.payroll_records.sheet.kpi_deduction_reserved_sub', ['amount' => number_format($reservedDeductionAmount, 2)]) }}
                                    </span>
                                    <span style="color: #047857;">
                                        {{ $operationType === 'payroll'
                                            ? __('finance.payroll_records.sheet.kpi_available_to_disburse_sub', ['amount' => number_format($availableForAction, 2)])
                                            : __('finance.payroll_records.sheet.kpi_available_to_collect_sub', ['amount' => number_format($availableForAction, 2)]) }}
                                    </span>
                                </div>
                            @endif
                        </td>

                        {{-- 11. Phone --}}
                        <td style="text-align: center; font-family: monospace; direction: ltr; font-size: 0.775rem; color: #475569;">
                            {{ $row['phone'] }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $operationType === 'collection' ? 9 : 11 }}" style="text-align: center; padding: 3.5rem 1rem; color: #94a3b8;">
                            <div style="font-weight: 800; font-size: 1rem; color: #475569;" class="dark:text-slate-300">
                                {{ __('finance.payroll_records.sheet.empty_heading') }}
                            </div>
                            <div style="font-size: 0.775rem; margin-top: 0.35rem; color: #94a3b8;">
                                {{ __('finance.payroll_records.sheet.empty_subheading') }}
                            </div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
            @if(!empty($employeeRows))
                <tfoot>
                    <tr>
                        <td colspan="4" style="text-align: right; padding: 0.85rem 1rem; font-size: 0.875rem; color: #0f172a;" class="dark:text-white">
                            <span style="display: inline-flex; align-items: center; gap: 0.35rem;">
                                <span>📊</span>
                                <span>{{ __('finance.payroll_records.sheet.total_general', ['count' => count($employeeRows)]) }}</span>
                            </span>
                        </td>
                        <td style="text-align: center; font-family: monospace; font-size: 0.85rem; color: #334155; font-weight: 800;" class="dark:text-slate-200">
                            {{ number_format($operationType === 'collection' ? $this->totals->net : $this->totals->basic, 2) }}
                        </td>
                        @if($operationType === 'payroll')
                            <td style="text-align: center; font-family: monospace; font-size: 0.85rem; color: #15803d; font-weight: 800;">
                                {{ number_format($this->totals->additional, 2) }}
                            </td>
                            <td style="text-align: center; font-family: monospace; font-size: 0.85rem; color: #b91c1c; font-weight: 800;">
                                {{ number_format($this->totals->deduction, 2) }}
                            </td>
                        @endif
                        <td style="text-align: center; font-family: monospace; font-size: 0.9rem; color: #0f172a; font-weight: 900; background: #e2e8f0;" class="dark:bg-slate-700 dark:text-white">
                            {{ number_format($this->totals->net, 2) }}
                        </td>
                        <td style="text-align: center; font-family: monospace; font-size: 0.9rem; color: #15803d; font-weight: 900; background: #dcfce7;" class="dark:bg-emerald-950 dark:text-emerald-300">
                            {{ number_format($this->totals->paid, 2) }}
                        </td>
                        <td style="text-align: center; font-family: monospace; font-size: 0.9rem; color: #b45309; font-weight: 900; background: #fef3c7;" class="dark:bg-amber-950 dark:text-amber-300">
                            {{ number_format($this->totals->pending, 2) }}
                        </td>
                        <td></td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>
</div>

<script>
    let payrollActiveSource = null;
    let payrollRafId = null;

    function syncPayrollScroll(source, target) {
        if (payrollActiveSource && payrollActiveSource !== source) return;
        payrollActiveSource = source;

        if (payrollRafId) {
            cancelAnimationFrame(payrollRafId);
        }

        payrollRafId = requestAnimationFrame(() => {
            target.scrollLeft = source.scrollLeft;
            payrollRafId = requestAnimationFrame(() => {
                payrollActiveSource = null;
            });
        });
    }

    function syncPayrollScrollbars() {
        const topScroll = document.getElementById('payroll-top-scroll');
        const topInner = document.getElementById('payroll-top-scroll-inner');
        const tableScroll = document.getElementById('payroll-table-scroll');
        const mainTable = document.getElementById('payroll-main-table');

        if (!topScroll || !topInner || !tableScroll || !mainTable) return;

        topInner.style.width = mainTable.scrollWidth + 'px';

        topScroll.onscroll = function () {
            syncPayrollScroll(topScroll, tableScroll);
        };

        tableScroll.onscroll = function () {
            syncPayrollScroll(tableScroll, topScroll);
        };

        topScroll.onwheel = function (e) {
            if (e.deltaY && !e.deltaX) {
                e.preventDefault();
                tableScroll.scrollLeft += e.deltaY;
            }
        };
    }

    function scrollPayrollTable(direction) {
        const tableScroll = document.getElementById('payroll-table-scroll');
        if (!tableScroll) return;
        const offset = direction === 'left' ? -350 : 350;
        tableScroll.scrollBy({ left: offset, behavior: 'smooth' });
    }

    document.addEventListener('DOMContentLoaded', syncPayrollScrollbars);
    document.addEventListener('livewire:navigated', syncPayrollScrollbars);
    if (window.Livewire) {
        window.Livewire.hook('morph.updated', () => {
            setTimeout(syncPayrollScrollbars, 60);
        });
    }
</script>
