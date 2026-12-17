<article class="perf-summary-card">
    <div class="perf-summary-card-head">
        <div class="perf-summary-card-title-wrap">
            <span class="perf-summary-icon" style="--ic: #ef4444;">
                <x-heroicon-o-shield-exclamation style="width: 20px; height: 20px;" />
            </span>
            <div>
                <h3>{{ __('performance.summary.cards.violations') }}</h3>
                <span class="perf-summary-tag">{{ __('performance.summary.company_level_period') }}</span>
            </div>
        </div>
        <x-performance.rate-ring
            :rate="$c['rate']"
            :label="__('performance.summary.violations_collection_rate')" precision="2"
            :sublabel="$c['rate'] === null ? __('performance.cards.no_data') : null"
            :action="$c['action']"
            no-data-text="—"
        />
    </div>
    <div class="perf-summary-metrics">
        <button type="button" class="perf-summary-metric-btn" wire:click="{{ $c['action'] }}">
            <span>{{ __('performance.summary.total_count') }}</span>
            <strong><bdi>{{ number_format($c['count']) }}</bdi></strong>
        </button>
        <button type="button" class="perf-summary-metric-btn" wire:click="{{ $c['paid_action'] }}">
            <span>{{ __('performance.summary.paid_count') }}</span>
            <strong><bdi>{{ number_format($c['fully_paid_count']) }}</bdi></strong>
        </button>
        <button type="button" class="perf-summary-metric-btn" wire:click="{{ $c['action'] }}" style="grid-column: 1 / -1;">
            <span>{{ __('performance.summary.violations_amount') }}</span>
            <strong><bdi>{{ number_format($c['amount'], 2) }}</bdi></strong>
        </button>
        @if($c['collected'] !== null)
            <button type="button" class="perf-summary-metric-btn" style="grid-column: 1 / -1;" wire:click="{{ $c['collected_action'] }}">
                <span>{{ __('performance.summary.violations_collected') }}</span>
                <strong style="color: var(--g);"><bdi>{{ number_format($c['collected'], 2) }}</bdi></strong>
            </button>
        @endif
        <button type="button" class="perf-summary-metric-btn is-danger" style="grid-column: 1 / -1;" wire:click="{{ $c['remaining_action'] }}">
            <span>{{ __('performance.summary.violations_unpaid') }}</span>
            <strong><bdi>{{ number_format($c['remaining'], 2) }}</bdi></strong>
        </button>
    </div>
</article>
