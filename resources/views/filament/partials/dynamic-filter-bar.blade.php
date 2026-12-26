@php
    $config = $this->filterBarSchema();
    $selects = $config['selects'] ?? [];
@endphp

<div style="margin-bottom: 1.25rem;">
    <x-filter-bar
        :title="$config['title'] ?? __('reports.filters.title')"
        :show-company="(bool) ($config['show_company'] ?? false)"
        :companies="($config['show_company'] ?? false) ? $this->companies : []"
        :company-label="$config['company_label'] ?? null"
        :multiple-company="(bool) ($config['multiple_company'] ?? true)"
        :show-branch="(bool) ($config['show_branch'] ?? false)"
        :branches="($config['show_branch'] ?? false) ? $this->branches : []"
        :branch-label="$config['branch_label'] ?? null"
        :multiple-branch="(bool) ($config['multiple_branch'] ?? true)"
        :show-dates="(bool) ($config['show_dates'] ?? false)"
        :date-from-label="$config['date_from_label'] ?? __('reports.filters.date_from')"
        :date-to-label="$config['date_to_label'] ?? __('reports.filters.date_to')"
        :show-search="(bool) ($config['show_search'] ?? true)"
        :search-placeholder="$config['search_placeholder'] ?? __('reports.filters.search_placeholder')"
        :has-active="$this->hasActiveFilters()"
        reset-method="resetFilters"
    >
        @if (! empty($selects))
            <x-slot name="append">
                @foreach ($selects as $select)
                    <x-filter-select
                        wire:model.live="{{ $select['model'] }}"
                        :label="$select['label']"
                        :placeholder="$select['placeholder'] ?? __('reports.filters.status_all')"
                        :options="$select['options'] ?? []"
                        :multiple="(bool) ($select['multiple'] ?? true)"
                        :searchable="(bool) ($select['searchable'] ?? true)"
                    />
                @endforeach
            </x-slot>
        @endif
    </x-filter-bar>
</div>
