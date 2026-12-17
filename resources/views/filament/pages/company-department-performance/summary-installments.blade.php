<article class="perf-summary-card">
    <div class="perf-summary-card-head">
        <button type="button" class="perf-summary-card-title-wrap" style="text-align: start;" wire:click="openStatement('installments', 'amount')">
            <span class="perf-summary-icon" style="--ic: #0d9488;">
                <x-heroicon-o-banknotes style="width: 20px; height: 20px;" />
            </span>
            <div>
                <h3>{{ __('performance.summary.installments_title') }}</h3>
                <span class="perf-summary-tag">{{ __('performance.summary.company_level_period') }}</span>
            </div>
        </button>
        <x-performance.rate-ring
            action="openStatement('installments', 'collected')"
            :rate="$c['rate']"
            :label="__('performance.summary.installments_rate')" precision="2"
            :sublabel="$c['rate'] === null ? __('performance.cards.no_data') : __('performance.summary.installments_formula')"
            no-data-text="—"
        />
    </div>
    <div class="perf-summary-metrics">
        @foreach(['amount' => '', 'down' => '', 'collected' => '', 'remaining' => 'is-danger', 'overdue' => 'is-warn'] as $key => $tone)
            @continue($key === 'down' && ! $c['down'])
            <button type="button" class="perf-summary-metric-btn {{ $tone }}" style="grid-column: 1 / -1;" wire:click="openStatement('installments', '{{ $key }}')">
                <span>{{ __('performance.summary.installments_'.$key) }}</span>
                <strong @if($key === 'collected') style="color: var(--g);" @endif><bdi>{{ number_format($c[$key], 2) }}</bdi></strong>
            </button>
        @endforeach
    </div>
</article>
