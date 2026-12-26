@php
    $normalizedOptions = [];
    foreach ($options as $optValue => $optLabel) {
        $normalizedOptions[] = [
            'value' => (string) $optValue,
            'label' => (string) $optLabel,
        ];
    }
    $castInt = $isInt ?? false;
@endphp

<div
    class="af-searchable"
    x-data="{
        open: false,
        search: '',
        selected: @entangle($model).live,
        options: @js($normalizedOptions),
        castInt: @js($castInt),
        normalize(text) {
            return String(text ?? '')
                .toLowerCase()
                .replace(/[\u064B-\u065F\u0670]/g, '')
                .replace(/[أإآ]/g, 'ا')
                .replace(/ة/g, 'ه')
                .replace(/ى/g, 'ي')
                .trim();
        },
        get filteredOptions() {
            const q = this.normalize(this.search);
            if (!q) return this.options;
            return this.options.filter(o => this.normalize(o.label).includes(q));
        },
        get selectedLabel() {
            if (this.selected === null || this.selected === '' || this.selected === undefined) {
                return @js($placeholder);
            }
            const key = String(this.selected);
            const found = this.options.find(o => o.value === key);
            return found ? found.label : @js($placeholder);
        },
        get hasSelection() {
            return this.selected !== null && this.selected !== '' && this.selected !== undefined;
        },
        toggle() {
            this.open = !this.open;
            if (this.open) {
                this.search = '';
                this.$nextTick(() => this.$refs.searchInput?.focus());
            }
        },
        select(val) {
            if (val === null || val === '') {
                this.selected = null;
            } else {
                this.selected = this.castInt ? Number(val) : String(val);
            }
            this.open = false;
            this.search = '';
        },
        clear() {
            this.selected = null;
            this.search = '';
            this.open = false;
        }
    }"
    @click.outside="open = false"
    @keydown.escape.window="open = false"
>
    <button
        type="button"
        class="af-filter-input af-searchable-trigger"
        :class="{ 'is-open': open, 'is-placeholder': !hasSelection }"
        @click="toggle()"
        :aria-expanded="open"
    >
        <span class="af-searchable-text" x-text="selectedLabel"></span>
        <span class="af-searchable-icons">
            <span
                x-show="hasSelection"
                x-cloak
                role="button"
                tabindex="0"
                class="af-searchable-clear"
                title="{{ __('asset_funds.statement.clear_selection') }}"
                @click.stop="clear()"
                @keydown.enter.stop.prevent="clear()"
            >&times;</span>
            <svg class="af-searchable-chevron" :class="{ 'is-open': open }" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
            </svg>
        </span>
    </button>

    <div
        x-show="open"
        x-cloak
        x-transition.opacity.duration.120ms
        class="af-searchable-menu"
    >
        <div class="af-searchable-search-wrap">
            <input
                type="text"
                x-ref="searchInput"
                x-model="search"
                class="af-searchable-search"
                placeholder="{{ $searchPlaceholder }}"
                autocomplete="off"
                @keydown.enter.prevent="if (filteredOptions.length === 1) select(filteredOptions[0].value)"
            >
        </div>

        <div class="af-searchable-list">
            <button
                type="button"
                class="af-searchable-option af-searchable-option-reset"
                :class="{ 'is-selected': !hasSelection }"
                @click="select(null)"
            >
                {{ $placeholder }}
            </button>

            <template x-for="opt in filteredOptions" :key="opt.value">
                <button
                    type="button"
                    class="af-searchable-option"
                    :class="{ 'is-selected': hasSelection && String(selected) === opt.value }"
                    @click="select(opt.value)"
                    x-text="opt.label"
                ></button>
            </template>

            <div x-show="filteredOptions.length === 0" class="af-searchable-empty">
                {{ $emptyLabel }}
            </div>
        </div>
    </div>
</div>
