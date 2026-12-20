<div class="orcal-svg-chart-shell" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <svg viewBox="0 0 800 530" width="100%" role="img" aria-label="{{ __('direct_cash.chart') }}" class="orcal-diagram-svg">
        <title>{{ __('direct_cash.chart') }}</title>
        @foreach(['#1d4ed8', '#075985', '#92400e', '#065f46'] as $index => $color)
            <g transform="translate(0, {{ 10 + 110 * $index }})">
                <rect x="85" width="630" height="77" rx="14" fill="{{ $color }}"/>
                <circle cx="670" cy="38" r="19" fill="#fff"/>
                <text x="670" y="45" text-anchor="middle" font-size="19" font-weight="700" fill="{{ $color }}">{{ $index + 1 }}</text>
                <text x="372" y="44" text-anchor="middle" fill="#fff" font-size="16" font-weight="700">{{ __('direct_cash.step'.($index + 1)) }}</text>
                @if(! $loop->last)
                    <path d="M400 80v23m-8-8 8 8 8-8" stroke="#64748b" stroke-width="3" fill="none"/>
                @endif
            </g>
        @endforeach
        <rect x="14" y="444" width="772" height="70" rx="12" fill="#eff6ff" stroke="#93c5fd"/>
        <text x="400" y="486" text-anchor="middle" font-size="14" fill="#1e3a8a">{{ __('direct_cash.rule') }}</text>
    </svg>
</div>
