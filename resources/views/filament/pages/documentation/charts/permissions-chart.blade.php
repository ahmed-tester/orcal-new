@php
    $isRtl = app()->getLocale() === 'ar';
    $dir = $isRtl ? 'rtl' : 'ltr';

    $steps = [
        [
            'num' => '1',
            'y' => 20,
            'color' => '#082c50',
            'title' => __('documentation.permissions_guide.chart.step1_title'),
            'line1' => __('documentation.permissions_guide.chart.step1_line1'),
            'line2' => __('documentation.permissions_guide.chart.step1_line2'),
        ],
        [
            'num' => '2',
            'y' => 130,
            'color' => '#b91c1c',
            'title' => __('documentation.permissions_guide.chart.step2_title'),
            'line1' => __('documentation.permissions_guide.chart.step2_line1'),
            'line2' => __('documentation.permissions_guide.chart.step2_line2'),
        ],
        [
            'num' => '3',
            'y' => 240,
            'color' => '#0369a1',
            'title' => __('documentation.permissions_guide.chart.step3_title'),
            'line1' => __('documentation.permissions_guide.chart.step3_line1'),
            'line2' => __('documentation.permissions_guide.chart.step3_line2'),
        ],
        [
            'num' => '4',
            'y' => 350,
            'color' => '#0d9488',
            'title' => __('documentation.permissions_guide.chart.step4_title'),
            'line1' => __('documentation.permissions_guide.chart.step4_line1'),
            'line2' => __('documentation.permissions_guide.chart.step4_line2'),
        ],
        [
            'num' => '5',
            'y' => 460,
            'color' => '#059669',
            'title' => __('documentation.permissions_guide.chart.step5_title'),
            'line1' => __('documentation.permissions_guide.chart.step5_line1'),
            'line2' => __('documentation.permissions_guide.chart.step5_line2'),
        ],
    ];
    $cardHeight = 82;
    $cardX = 90;
    $cardWidth = 580;
    $centerX = $cardX + ($cardWidth / 2);
@endphp

<div class="orcal-svg-chart-shell" dir="{{ $dir }}" style="margin: 0 0 18px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">{{ __('documentation.permissions_guide.chart.title') }}</div>
            <div style="font-size: 12.5px; color: #64748b;">{{ __('documentation.permissions_guide.chart.subtitle') }}</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; font-size: 12px; font-weight: 800;">
            {{ __('documentation.permissions_guide.chart.badge') }}
        </span>
    </div>

    {{-- Vertical Top-to-Bottom Flowchart SVG --}}
    <svg class="orcal-diagram-svg" viewBox="0 0 760 726" width="100%" style="max-width: 760px; width: 100%; height: auto; margin-inline: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="{{ __('documentation.permissions_guide.chart.aria_label') }}" direction="{{ $dir }}">
        <defs>
            <marker id="permDecisionArrowDown" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto">
                <path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" />
            </marker>
        </defs>
        <rect x="0" y="0" width="760" height="726" rx="14" fill="#f8fafc" />

        @foreach($steps as $idx => $step)
            @php
                $y = $step['y'];
            @endphp
            <rect x="{{ $cardX }}" y="{{ $y }}" width="{{ $cardWidth }}" height="{{ $cardHeight }}" rx="14" fill="#ffffff" stroke="{{ $step['color'] }}" stroke-width="2" />
            <rect x="{{ $cardX }}" y="{{ $y }}" width="{{ $cardWidth }}" height="30" rx="12" fill="{{ $step['color'] }}" />
            <rect x="{{ $cardX }}" y="{{ $y + 18 }}" width="{{ $cardWidth }}" height="12" fill="{{ $step['color'] }}" />
            <text x="{{ $centerX }}" y="{{ $y + 20 }}" text-anchor="middle" direction="{{ $dir }}" fill="#ffffff" font-size="13" font-weight="800">{{ $step['num'] }}. {{ $step['title'] }}</text>
            <text x="{{ $centerX }}" y="{{ $y + 52 }}" text-anchor="middle" direction="{{ $dir }}" fill="#0f172a" font-size="12.5" font-weight="700">{{ $step['line1'] }} — {{ $step['line2'] }}</text>

            @if($idx < count($steps) - 1)
                @php
                    $nextY = $steps[$idx + 1]['y'];
                    $lineY1 = $y + $cardHeight;
                    $lineY2 = $nextY - 4;
                @endphp
                <line x1="{{ $centerX }}" y1="{{ $lineY1 }}" x2="{{ $centerX }}" y2="{{ $lineY2 }}" stroke="#64748b" stroke-width="2.5" marker-end="url(#permDecisionArrowDown)" />
            @endif
        @endforeach

        {{-- Bottom Bar 1: Hard-Deny Priority --}}
        <rect x="24" y="568" width="712" height="64" rx="12" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="380" y="593" text-anchor="middle" direction="{{ $dir }}" fill="#991b1b" font-size="13" font-weight="800">{{ __('documentation.permissions_guide.chart.hard_deny_title') }}</text>
        <text x="380" y="616" text-anchor="middle" direction="{{ $dir }}" fill="#7f1d1d" font-size="11.5" font-weight="600">{{ __('documentation.permissions_guide.chart.hard_deny_desc') }}</text>

        {{-- Bottom Bar 2: Company & Branch Boundaries --}}
        <rect x="24" y="644" width="712" height="64" rx="12" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="380" y="669" text-anchor="middle" direction="{{ $dir }}" fill="#1e3a8a" font-size="13" font-weight="800">{{ __('documentation.permissions_guide.chart.scope_bar_title') }}</text>
        <text x="380" y="692" text-anchor="middle" direction="{{ $dir }}" fill="#1e40af" font-size="11.5" font-weight="600">{{ __('documentation.permissions_guide.chart.scope_bar_desc') }}</text>
    </svg>
</div>

{{-- Equivalent textual summary outside SVG for search indexing & screen readers --}}
<div class="perm-decision-summary">
    <ol class="perm-decision-steps">
        <li><strong>{{ __('documentation.permissions_guide.chart.text_step1_label') }}</strong> {{ __('documentation.permissions_guide.chart.text_step1_body') }}</li>
        <li><strong>{{ __('documentation.permissions_guide.chart.text_step2_label') }}</strong> {{ __('documentation.permissions_guide.chart.text_step2_body') }}</li>
        <li><strong>{{ __('documentation.permissions_guide.chart.text_step3_label') }}</strong> {{ __('documentation.permissions_guide.chart.text_step3_body') }}</li>
        <li><strong>{{ __('documentation.permissions_guide.chart.text_step4_label') }}</strong> {{ __('documentation.permissions_guide.chart.text_step4_body') }}</li>
        <li><strong>{{ __('documentation.permissions_guide.chart.text_step5_label') }}</strong> {{ __('documentation.permissions_guide.chart.text_step5_body') }}</li>
    </ol>
    <div class="perm-decision-bars-text">
        <div class="perm-bar-note perm-bar-danger">
            <strong>{{ __('documentation.permissions_guide.chart.hard_deny_title') }}:</strong>
            {{ __('documentation.permissions_guide.chart.hard_deny_desc') }}
        </div>
        <div class="perm-bar-note perm-bar-info">
            <strong>{{ __('documentation.permissions_guide.chart.scope_bar_title') }}:</strong>
            {{ __('documentation.permissions_guide.chart.scope_bar_desc') }}
        </div>
    </div>
</div>
