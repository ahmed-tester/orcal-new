@php $c = $cards['on_time']; @endphp
<article class="perf-summary-card">
    <div class="perf-summary-card-head">
        <button type="button" class="perf-summary-card-title-wrap" style="text-align: start;" wire:click="{{ $c['all_action'] }}">
            <span class="perf-summary-icon" style="--ic: #f59e0b;">
                <x-heroicon-o-clock style="width: 20px; height: 20px;" />
            </span>
            <div>
                <h3>{{ __('performance.summary.cards.on_time') }}</h3>
                <span class="perf-summary-tag">{{ __('performance.summary.period_indicator') }}</span>
            </div>
        </button>
        <x-performance.rate-ring
            :rate="$c['rate']"
            :label="__('performance.columns.on_time_rate')"
            :sublabel="$c['rate'] === null ? __('performance.cards.no_data') : null"
            :action="$c['action']"
            no-data-text="—"
        />
    </div>
    <div class="perf-summary-metrics is-stacked">
        <button type="button" class="perf-summary-metric-btn" wire:click="{{ $c['active_action'] }}">
            <span>{{ __('performance.cards.active_services') }}</span>
            <strong><bdi>{{ number_format($c['active_services']) }}</bdi></strong>
        </button>
        <button type="button" class="perf-summary-metric-btn" wire:click="{{ $c['completed_action'] }}">
            <span>{{ __('performance.cards.completed_services') }}</span>
            <strong><bdi>{{ number_format($c['completed_services']) }}</bdi></strong>
        </button>
        <button type="button" class="perf-summary-metric-btn is-danger" wire:click="{{ $c['overdue_action'] }}">
            <span>{{ __('performance.cards.overdue_services') }}</span>
            <strong><bdi>{{ number_format($c['overdue_services']) }}</bdi></strong>
        </button>
    </div>
</article>
