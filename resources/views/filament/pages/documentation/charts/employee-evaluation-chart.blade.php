<div class="orcal-svg-chart-shell" dir="rtl" style="overflow-x: auto; border: 1px solid #94a3b855; border-radius: 14px;">
    <svg class="orcal-diagram-svg" role="img" aria-label="{{ $evaluation['department'] }}"
         viewBox="0 0 820 156" style="width: 100%; min-width: 660px; display: block; background: #f8fafc;">
        <defs>
            <marker id="employeeScoreArrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="6" markerHeight="6" orient="auto">
                <path d="M0 0 L10 5 L0 10Z" fill="#64748b"/>
            </marker>
        </defs>
        <g fill="none" stroke="#64748b" stroke-width="2" marker-end="url(#employeeScoreArrow)">
            <path d="M600 41 H558 Q546 41 546 53 V66 H516"/>
            <path d="M600 115 H558 Q546 115 546 103 V90 H516"/>
            <path d="M304 78 H222"/>
        </g>
        @foreach ([[600, 10, '#1d4ed8'], [600, 84, '#0f766e'], [304, 47, '#6d28d9'], [12, 47, '#0c4a6e']] as $index => [$x, $y, $color])
            <g transform="translate({{ $x }} {{ $y }})" text-anchor="middle">
                <rect width="208" height="62" rx="10" fill="white" stroke="{{ $color }}"/>
                <path d="M0 30 V10 Q0 0 10 0 H198 Q208 0 208 10 V30Z" fill="{{ $color }}"/>
                <text x="104" y="20" font-size="14" font-weight="700" fill="white">{{ $evaluation['chart_labels'][$index * 2] }}</text>
                <text x="104" y="51" font-size="12" fill="#1e293b">{{ $evaluation['chart_labels'][$index * 2 + 1] }}</text>
            </g>
        @endforeach
    </svg>
</div>
