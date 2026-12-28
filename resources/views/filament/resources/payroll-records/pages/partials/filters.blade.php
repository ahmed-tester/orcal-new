{{-- 1. Main Scope & Mode Filter Card --}}
<div class="payroll-card no-print">

    {{-- Header with Mode Title and Operation Type Pill --}}
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem;">
        <div>
            <div style="font-size: 1rem; font-weight: 800; color: #1e293b;">{{ __('finance.payroll_records.sheet.filter_heading') }}</div>
            <div style="font-size: 0.75rem; color: #64748b; margin-top: 0.15rem;">{{ __('finance.payroll_records.sheet.filter_subheading') }}</div>
        </div>

        <div style="display: flex; gap: 0.65rem; align-items: center; flex-wrap: wrap;">
            {{-- Beneficiary Category Switch (موظفون سعوديون / ملاك / أجانب) --}}
            <div class="op-switch">
                <span style="font-size: 0.75rem; font-weight: 700; color: #64748b; padding: 0 0.4rem;">{{ __('finance.payroll_records.sheet.nationality_label') }}</span>
                <button
                    type="button"
                    wire:click="setNationalityScope('saudi')"
                    class="op-btn {{ $nationalityScope === 'saudi' ? 'op-btn-saudi' : 'op-btn-inactive' }}"
                >
                    <x-heroicon-s-user-group style="width: 1rem; height: 1rem;" />
                    <span>{{ __('finance.payroll_records.sheet.badge_saudi') }}</span>
                </button>
                <button
                    type="button"
                    wire:click="setNationalityScope('owner')"
                    class="op-btn {{ $nationalityScope === 'owner' ? 'op-btn-owner' : 'op-btn-inactive' }}"
                >
                    <x-heroicon-s-star style="width: 1rem; height: 1rem;" />
                    <span>{{ __('finance.payroll_records.sheet.badge_owner') }}</span>
                </button>
                <button
                    type="button"
                    wire:click="setNationalityScope('foreign')"
                    class="op-btn {{ $nationalityScope === 'foreign' ? 'op-btn-foreign' : 'op-btn-inactive' }}"
                >
                    <x-heroicon-s-globe-alt style="width: 1rem; height: 1rem;" />
                    <span>{{ __('finance.payroll_records.sheet.badge_foreign') }}</span>
                </button>
            </div>

            {{-- Operation Type Switch (رواتب / تحصيل) --}}
            <div class="op-switch">
                <span style="font-size: 0.75rem; font-weight: 700; color: #64748b; padding: 0 0.4rem;">{{ __('finance.payroll_records.sheet.operation_label') }}</span>
                <button
                    type="button"
                    wire:click="setOperationType('payroll')"
                    class="op-btn {{ $operationType === 'payroll' ? 'op-btn-payroll' : 'op-btn-inactive' }}"
                >
                    <x-heroicon-s-banknotes style="width: 1rem; height: 1rem;" />
                    <span>{{ __('finance.payroll_records.sheet.badge_payroll') }}</span>
                </button>
                <button
                    type="button"
                    wire:click="setOperationType('collection')"
                    class="op-btn {{ $operationType === 'collection' ? 'op-btn-collection' : 'op-btn-inactive' }}"
                >
                    <x-heroicon-s-arrow-down-tray style="width: 1rem; height: 1rem;" />
                    <span>{{ __('finance.payroll_records.sheet.badge_collection') }}</span>
                </button>
            </div>
        </div>
    </div>

    {{-- The 4 Mode Options --}}
    <div class="modes-grid">
        {{-- Mode 1 --}}
        <div
            wire:click="$set('filterMode', 'single_company')"
            class="mode-box {{ $filterMode === 'single_company' ? 'mode-box-active' : 'mode-box-inactive' }}"
        >
            <x-heroicon-o-building-office-2 style="width: 1.4rem; height: 1.4rem;" />
            <div>
                <div style="font-size: 0.85rem; font-weight: 800;">{{ __('finance.payroll_records.sheet.mode_single_company_option') }}</div>
                <div style="font-size: 0.725rem; opacity: 0.85;">{{ __('finance.payroll_records.sheet.mode_single_company') }}</div>
            </div>
        </div>

        {{-- Mode 2 --}}
        <div
            wire:click="$set('filterMode', 'multiple_companies')"
            class="mode-box {{ $filterMode === 'multiple_companies' ? 'mode-box-active' : 'mode-box-inactive' }}"
        >
            <x-heroicon-o-building-office style="width: 1.4rem; height: 1.4rem;" />
            <div>
                <div style="font-size: 0.85rem; font-weight: 800;">{{ __('finance.payroll_records.sheet.mode_multiple_companies_option') }}</div>
                <div style="font-size: 0.725rem; opacity: 0.85;">{{ __('finance.payroll_records.sheet.mode_multiple_companies') }}</div>
            </div>
        </div>

        {{-- Mode 3 (اختيار الكل - كافة المنشآت) --}}
        @if(auth()->user()?->canAccessAllCompanies())
        <div
            wire:click="$set('filterMode', 'all_companies')"
            class="mode-box {{ $filterMode === 'all_companies' ? 'mode-box-active' : 'mode-box-inactive' }}"
        >
            <x-heroicon-o-globe-alt style="width: 1.4rem; height: 1.4rem;" />
            <div>
                <div style="font-size: 0.85rem; font-weight: 800;">{{ __('finance.payroll_records.sheet.mode_all_companies_option') }}</div>
                <div style="font-size: 0.725rem; opacity: 0.85;">{{ __('finance.payroll_records.sheet.mode_all_companies') }}</div>
            </div>
        </div>
        @endif

        {{-- Mode 4 --}}
        <div
            wire:click="$set('filterMode', 'by_guarantor')"
            class="mode-box {{ $filterMode === 'by_guarantor' ? 'mode-box-active' : 'mode-box-inactive' }}"
        >
            <x-heroicon-o-shield-check style="width: 1.4rem; height: 1.4rem;" />
            <div>
                <div style="font-size: 0.85rem; font-weight: 800;">{{ __('finance.payroll_records.sheet.mode_by_guarantor_option') }}</div>
                <div style="font-size: 0.725rem; opacity: 0.85;">{{ __('finance.payroll_records.sheet.mode_by_guarantor') }}</div>
            </div>
        </div>
    </div>

    {{-- Dynamic Sub-controls Based on Active Mode --}}
    <div style="padding-top: 0.75rem; border-top: 1px solid #f1f5f9;">
        @if($filterMode === 'single_company')
            @php
                $singleCompanyOptions = $this->companies
                    ->map(fn ($comp): array => [
                        'value' => (string) $comp->id,
                        'label' => (string) $comp->trade_name,
                    ])
                    ->values()
                    ->all();
            @endphp
            <div class="form-row">
                <div>
                    <label class="form-control-label">{{ __('finance.payroll_records.sheet.lbl_company_name') }}</label>
                    <div
                        wire:key="single-company-searchable-select"
                        class="payroll-search-select"
                        x-data="{
                            open: false,
                            search: '',
                            highlightedIndex: 0,
                            value: @entangle('selectedCompanyId').live,
                            options: @js($singleCompanyOptions),
                            placeholder: @js(__('finance.payroll_records.sheet.select_company_placeholder')),
                            normalize(str) {
                                return (str || '')
                                    .toLowerCase()
                                    .replace(/[\u064B-\u065F\u0670]/g, '')
                                    .replace(/[إأآا]/g, 'ا')
                                    .replace(/ة/g, 'ه')
                                    .replace(/ى/g, 'ي')
                                    .trim();
                            },
                            get selectedLabel() {
                                const found = this.options.find(o => String(o.value) === String(this.value ?? ''));
                                return found ? found.label : this.placeholder;
                            },
                            get filteredOptions() {
                                const q = this.normalize(this.search);
                                if (!q) return this.options;
                                return this.options.filter(o => this.normalize(o.label).includes(q));
                            },
                            toggleOpen() {
                                this.open = !this.open;
                                if (this.open) {
                                    const currentIdx = this.filteredOptions.findIndex(o => String(o.value) === String(this.value ?? ''));
                                    this.highlightedIndex = currentIdx >= 0 ? currentIdx : 0;
                                    this.$nextTick(() => this.$refs.companySearchInput?.focus());
                                } else {
                                    this.search = '';
                                }
                            },
                            selectOption(val) {
                                if (String(this.value ?? '') !== String(val)) {
                                    this.value = val;
                                }
                                this.open = false;
                                this.search = '';
                            },
                            moveHighlight(delta) {
                                const len = this.filteredOptions.length;
                                if (len === 0) return;
                                this.highlightedIndex = (this.highlightedIndex + delta + len) % len;
                            },
                            selectHighlighted() {
                                const item = this.filteredOptions[this.highlightedIndex];
                                if (item) {
                                    this.selectOption(item.value);
                                }
                            }
                        }"
                        @click.outside="open = false; search = ''"
                    >
                        <button
                            type="button"
                            @click="toggleOpen()"
                            class="payroll-ss-trigger"
                            :class="{ 'is-open': open }"
                            :aria-expanded="open"
                        >
                            <span class="payroll-ss-label" x-text="selectedLabel"></span>
                            <x-heroicon-m-chevron-down class="payroll-ss-icon payroll-ss-arrow" x-bind:class="{ 'is-rotated': open }" />
                        </button>

                        <div
                            x-show="open"
                            x-transition
                            x-cloak
                            class="payroll-ss-dropdown"
                        >
                            <div class="payroll-ss-search-box">
                                <x-heroicon-m-magnifying-glass class="payroll-ss-icon payroll-ss-search-icon" />
                                <input
                                    type="text"
                                    x-ref="companySearchInput"
                                    x-model="search"
                                    @input="highlightedIndex = 0"
                                    @keydown.arrow-down.prevent="moveHighlight(1)"
                                    @keydown.arrow-up.prevent="moveHighlight(-1)"
                                    @keydown.enter.prevent="selectHighlighted()"
                                    @keydown.escape.prevent="open = false; search = ''"
                                    placeholder="{{ __('finance.payroll_records.sheet.search_company_placeholder') }}"
                                    class="payroll-ss-search-input"
                                />
                                <button
                                    type="button"
                                    x-show="search.length > 0"
                                    @click="search = ''; highlightedIndex = 0; $refs.companySearchInput?.focus()"
                                    class="payroll-ss-clear-btn"
                                >
                                    <x-heroicon-m-x-mark class="payroll-ss-icon" />
                                </button>
                            </div>

                            <ul class="payroll-ss-list" role="listbox">
                                <template x-for="(opt, idx) in filteredOptions" :key="opt.value">
                                    <li
                                        role="option"
                                        :aria-selected="String(opt.value) === String(value ?? '')"
                                        @click="selectOption(opt.value)"
                                        @mouseenter="highlightedIndex = idx"
                                        class="payroll-ss-option"
                                        :class="{
                                            'is-selected': String(opt.value) === String(value ?? ''),
                                            'is-highlighted': highlightedIndex === idx
                                        }"
                                    >
                                        <span x-text="opt.label"></span>
                                        <template x-if="String(opt.value) === String(value ?? '')">
                                            <x-heroicon-m-check class="payroll-ss-icon payroll-ss-check" />
                                        </template>
                                    </li>
                                </template>
                                <li x-show="filteredOptions.length === 0" class="payroll-ss-empty">
                                    {{ __('finance.payroll_records.sheet.no_matching_companies') }}
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="form-control-label">{{ __('finance.payroll_records.sheet.lbl_employee_scope') }}</label>
                    <div style="display: flex; gap: 0.4rem;">
                        <button
                            type="button"
                            wire:click="$set('employeeScope', 'all')"
                            class="btn-action {{ $employeeScope === 'all' ? 'btn-primary' : 'btn-secondary' }}"
                            style="flex: 1; justify-content: center;"
                        >
                            {{ __('finance.payroll_records.sheet.btn_scope_all') }}
                        </button>
                        <button
                            type="button"
                            wire:click="$set('employeeScope', 'specific')"
                            class="btn-action {{ $employeeScope === 'specific' ? 'btn-primary' : 'btn-secondary' }}"
                            style="flex: 1; justify-content: center;"
                        >
                            {{ __('finance.payroll_records.sheet.btn_scope_specific') }}
                        </button>
                    </div>
                </div>

                @if($employeeScope === 'specific')
                    <div>
                        <label class="form-control-label">{{ __('finance.payroll_records.sheet.lbl_select_employee') }}</label>
                        <select wire:model.live="selectedEmployeeId" class="form-select">
                            <option value="">{{ __('finance.payroll_records.sheet.select_employee_placeholder') }}</option>
                            @foreach($this->companyEmployees as $cEmp)
                                <option value="{{ $cEmp->id }}">{{ $cEmp->user?->name ?? ('#' . $cEmp->id) }} ({{ $cEmp->employee_number }})</option>
                            @endforeach
                        </select>
                    </div>
                @else
                    <div style="font-size: 0.75rem; color: #64748b; padding: 0.6rem 0;">
                        {{ __('finance.payroll_records.sheet.tip_scope_all') }}
                    </div>
                @endif
            </div>

        @elseif($filterMode === 'multiple_companies')
            <div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem; flex-wrap: wrap; gap: 0.5rem;">
                    <label class="form-control-label" style="margin-bottom: 0;">
                        {{ __('finance.payroll_records.sheet.lbl_multiple_companies') }}
                    </label>
                    <div style="display: flex; gap: 0.4rem; align-items: center;">
                        <button
                            type="button"
                            wire:click="selectAllCompanies"
                            class="btn-action btn-secondary"
                            style="padding: 0.25rem 0.65rem; font-size: 0.75rem;"
                        >
                            {{ __('finance.payroll_records.sheet.btn_select_all') }}
                        </button>
                        <button
                            type="button"
                            wire:click="deselectAllCompanies"
                            class="btn-action btn-secondary"
                            style="padding: 0.25rem 0.65rem; font-size: 0.75rem;"
                        >
                            {{ __('finance.payroll_records.sheet.btn_deselect_all') }}
                        </button>
                    </div>
                </div>

                <div class="payroll-companies-select-wrap">
                    <style>
                        .payroll-companies-select-wrap [role="option"][aria-selected="true"] {
                            display: none !important;
                        }
                    </style>
                    {{ $this->form }}
                </div>
            </div>

        @elseif($filterMode === 'all_companies')
            <div style="background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; padding: 0.65rem 1rem; border-radius: 0.65rem; font-size: 0.8rem; font-weight: 600;">
                {{ __('finance.payroll_records.sheet.all_companies_alert') }}
            </div>

        @elseif($filterMode === 'by_guarantor')
            <div class="form-row">
                <div style="flex: 1;">
                    <label class="form-control-label">{{ __('finance.payroll_records.sheet.lbl_guarantor') }}</label>
                    <div style="display: flex; gap: 0.5rem; align-items: center;">
                        <select wire:model.live="selectedGuarantorId" class="form-select" style="flex: 1;">
                            <option value="">{{ __('finance.payroll_records.sheet.select_guarantor_placeholder') }}</option>
                            @foreach($this->guarantors as $guar)
                                <option value="{{ $guar->id }}">{{ $guar->name }}</option>
                            @endforeach
                        </select>
                        @if(!empty($selectedGuarantorId))
                            <button
                                type="button"
                                wire:click="clearGuarantor"
                                class="btn-action btn-secondary"
                                title="{{ __('finance.payroll_records.sheet.btn_clear_guarantor') }}"
                                style="padding: 0.45rem 0.75rem; white-space: nowrap;"
                            >
                                {{ __('finance.payroll_records.sheet.btn_clear_guarantor') }}
                            </button>
                        @endif
                    </div>
                </div>
                <div style="font-size: 0.75rem; color: #64748b; padding: 0.6rem 0; flex: 1;">
                    @if($this->guarantors->isEmpty())
                        <span style="color: #ea580c; font-weight: 700;">{{ __('finance.payroll_records.sheet.no_guarantors_warning') }}</span>
                    @else
                        <span>{{ __('finance.payroll_records.sheet.guarantor_count_info', ['count' => $this->guarantors->count()]) }}</span>
                    @endif
                </div>
            </div>
        @endif
    </div>

    {{-- Month, Date Range & Instant Search --}}
    <div class="form-row" style="padding-top: 0.75rem; border-top: 1px solid #f1f5f9;">
        <div>
            <label class="form-control-label">{{ __('finance.payroll_records.sheet.lbl_payroll_month') }}</label>
            <input type="month" wire:model.live="payrollMonth" class="form-input" />
        </div>

        <div>
            <label class="form-control-label">{{ __('finance.payroll_records.sheet.lbl_date_range') }}</label>
            <div style="display: flex; gap: 0.4rem; align-items: center;">
                <input type="date" wire:model.live="dateFrom" class="form-input" style="flex: 1;" />
                <span style="font-size: 0.75rem; color: #94a3b8;">{{ __('finance.payroll_records.sheet.date_to') }}</span>
                <input type="date" wire:model.live="dateTo" class="form-input" style="flex: 1;" />
            </div>
        </div>

        <div>
            <label class="form-control-label">{{ __('finance.payroll_records.sheet.lbl_instant_search') }}</label>
            <input
                type="text"
                wire:model.live.debounce.300ms="searchQuery"
                placeholder="{{ __('finance.payroll_records.sheet.search_placeholder') }}"
                class="form-input"
            />
        </div>
    </div>
</div>
