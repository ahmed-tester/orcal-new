<x-filament-panels::page>

    <div class="company-perf-page">
        <div class="perf-loading-overlay" wire:loading.flex.delay.shortest
            wire:target="showSummaryOverview,showOperationsOverview,showWorkforceOverview,showComplianceOverview,showViolationsOverview,showFinancialOverview,showTicketsOverview,selectSummaryDepartment,backToSummaryOverview,selectFinancialPreview,selectCompliancePreview,selectWorkforcePreview,selectOperationsViewMode,openDepartmentDetails,closeDepartmentDetails,openDepartmentScoreStatement,selectCompany,selectDepartment,backToCompanies,backToDepartments,openStatement,refreshPerformanceData"
            style="display: none;">
            <div class="perf-loading-box">
                <span class="perf-loading-spinner"></span>
                <span>{{ __('performance.loading') }}</span>
            </div>
        </div>

        <div class="perf-header-context">
            <p class="perf-overview-note">{{ __('performance.subtitle') }}</p>
            <div class="perf-context-list">
                <div class="perf-context-chip">
                    <x-heroicon-m-calendar style="width: 15px; height: 15px;" />
                    <span><bdi>{{ $this->dateFrom ?? '—' }}</bdi> &larr; <bdi>{{ $this->dateTo ?? '—' }}</bdi></span>
                </div>
                <div class="perf-context-chip">
                    <x-heroicon-m-building-office-2 style="width: 15px; height: 15px;" />
                    <span>{{ count($this->companyFilterOptions) }} {{ __('performance.columns.company') }}</span>
                </div>
            </div>
        </div>

        <!-- Filter Bar -->
        <div class="perf-filters" wire:key="performance-filters-{{ implode('-', (array) $this->companyId) }}">
            <x-filter-bar
                :title="__('performance.filters.title')"
                :show-company="true"
                :companies="$this->companyFilterOptions"
                :company-label="__('performance.filters.company')"
                :show-branch="true"
                :branches="$this->branchFilterOptions"
                :branch-label="__('performance.filters.branch')"
                :show-dates="true"
                :date-from-label="__('performance.filters.date_from')"
                :date-to-label="__('performance.filters.date_to')"
                :show-search="in_array($this->activeOverviewTab, ['summary', 'operations'], true)"
                :search-placeholder="__('performance.filters.search')"
                :has-active="$this->hasActiveFilterBar()"
            />
        </div>

        @if(config('performance.cache_enabled', false))
        <div class="flex justify-end mb-3">
            <x-filament::button color="gray" size="sm" icon="heroicon-o-arrow-path"
                wire:click="refreshPerformanceData" wire:loading.attr="disabled" wire:target="refreshPerformanceData">
                {{ __('performance.cache.refresh') }}
            </x-filament::button>
        </div>
        @endif
        <nav class="perf-overview-tabs" aria-label="{{ __('performance.overview.navigation') }}">
            <button type="button" wire:click="showSummaryOverview" aria-pressed="{{ $this->activeOverviewTab === 'summary' ? 'true' : 'false' }}">
                {{ __('performance.overview.summary') }}
            </button>
            <button type="button" wire:click="showOperationsOverview" aria-pressed="{{ $this->activeOverviewTab === 'operations' ? 'true' : 'false' }}">
                {{ __('performance.overview.operations') }}
            </button>
            @if($this->canViewWorkforceOverview)
                <button type="button" wire:click="showWorkforceOverview" aria-pressed="{{ $this->activeOverviewTab === 'workforce' ? 'true' : 'false' }}">
                    {{ __('performance.overview.workforce') }}
                </button>
            @endif
            @if($this->canViewComplianceOverview)
                <button type="button" wire:click="showComplianceOverview" aria-pressed="{{ $this->activeOverviewTab === 'compliance' ? 'true' : 'false' }}">
                    {{ __('performance.overview.compliance') }}
                </button>
            @endif
            @if($this->canViewViolationsOverview)
                <button type="button" wire:click="showViolationsOverview" aria-pressed="{{ $this->activeOverviewTab === 'violations' ? 'true' : 'false' }}">
                    {{ __('performance.overview.violations') }}
                </button>
            @endif
            @if($this->canViewFinancialOverview)
                <button type="button" wire:click="showFinancialOverview" aria-pressed="{{ $this->activeOverviewTab === 'financial' ? 'true' : 'false' }}">
                    {{ __('performance.overview.financial') }}
                </button>
            @endif
            @if($this->canViewTicketsOverview)
                <button type="button" wire:click="showTicketsOverview" aria-pressed="{{ $this->activeOverviewTab === 'tickets' ? 'true' : 'false' }}">
                    {{ __('performance.overview.tickets') }}
                </button>
            @endif
        </nav>

        @if($this->activeOverviewTab === 'summary')
            @include('filament.pages.company-department-performance.summary-overview')
        @elseif($this->activeOverviewTab === 'workforce' && $this->canViewWorkforceOverview)
            @include('filament.pages.company-department-performance.workforce-overview')
        @elseif($this->activeOverviewTab === 'compliance' && $this->canViewComplianceOverview)
            @include('filament.pages.company-department-performance.compliance-overview')
        @elseif($this->activeOverviewTab === 'violations' && $this->canViewViolationsOverview)
            @include('filament.pages.company-department-performance.violations-overview')
        @elseif($this->activeOverviewTab === 'financial' && $this->canViewFinancialOverview)
            @include('filament.pages.company-department-performance.financial-overview')
        @elseif($this->activeOverviewTab === 'tickets' && $this->canViewTicketsOverview)
            @include('filament.pages.company-department-performance.tickets-overview')
        @else
            @include('filament.pages.company-department-performance.operations-overview')
        @endif
        <!-- ========================================== -->
        <!-- Kashf Modal -->
        <!-- ========================================== -->
        @include('filament.pages.company-department-performance.statement-modal')
        <div class="flex flex-wrap items-center justify-between gap-3 mt-4 text-sm text-gray-500 dark:text-gray-400">
            <div>
                @if(config('performance.cache_enabled', true))
                    <span>{{ __('performance.cache.hint', ['seconds' => $this->performanceCacheTtlSeconds()]) }}</span>
                @endif
                @if($this->performanceDataTimestamp())
                    <span>{{ __('performance.cache.calculated_at', ['time' => $this->performanceDataTimestamp()]) }}</span>
                @endif
            </div>
        </div>
    </div>
</x-filament-panels::page>
