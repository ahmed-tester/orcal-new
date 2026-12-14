{{-- مخطط SVG: دورة توزيع المهام والمراجعة الإلزامية وقرار المراجع (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لدورة توزيع المهام والمراجعة والاعتماد</div>
            <div style="font-size: 12.5px; color: #64748b;">{{ __('documentation.walkthrough.chart.0') }}</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; font-size: 12px; font-weight: 800;">
            مراجعة واعتماد إلزامي
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 285" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="مخطط دورة توزيع ومراجعة المهام">
        <defs>
            <marker id="distArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="285" rx="14" fill="#f8fafc" />

        {{-- Step 1 --}}
        <rect x="735" y="74" width="165" height="82" rx="12" fill="#082c50" />
        <text x="817" y="102" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">{{ __('documentation.walkthrough.chart.1') }}</text>
        <text x="817" y="122" text-anchor="middle" fill="#bfdbfe" font-size="11.5">{{ __('documentation.walkthrough.chart.2') }}</text>
        <text x="817" y="140" text-anchor="middle" fill="#fde68a" font-size="11">{{ __('documentation.walkthrough.chart.3') }}</text>

        <line x1="735" y1="115" x2="692" y2="115" stroke="#64748b" stroke-width="2.5" marker-end="url(#distArrow)" />

        {{-- Step 2 --}}
        <rect x="520" y="74" width="168" height="82" rx="12" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <text x="604" y="102" text-anchor="middle" fill="#0369a1" font-size="13" font-weight="800">{{ __('documentation.walkthrough.chart.4') }}</text>
        <text x="604" y="122" text-anchor="middle" fill="#0f172a" font-size="11.5">{{ __('documentation.walkthrough.chart.5') }}</text>
        <text x="604" y="140" text-anchor="middle" fill="#64748b" font-size="11">أو يصعّد عند وجود عائق</text>

        <line x1="520" y1="115" x2="478" y2="115" stroke="#64748b" stroke-width="2.5" marker-end="url(#distArrow)" />

        {{-- Decision Diamond: Reviewer --}}
        <polygon points="392,54 474,115 392,176 310,115" fill="#fffbeb" stroke="#d97706" stroke-width="2.5" />
        <text x="392" y="110" text-anchor="middle" fill="#92400e" font-size="12.5" font-weight="800">قرار المراجع</text>
        <text x="392" y="128" text-anchor="middle" fill="#92400e" font-size="11.5">المستقل</text>

        {{-- Branch 1: Approve --}}
        <polyline points="392,54 392,34 274,34" fill="none" stroke="#059669" stroke-width="2.5" marker-end="url(#distArrow)" />
        <rect x="20" y="12" width="250" height="54" rx="12" fill="#ecfdf5" stroke="#10b981" stroke-width="2" />
        <text x="145" y="35" text-anchor="middle" fill="#065f46" font-size="13" font-weight="800">✅ اعتماد وتحديد الدرجة</text>
        <text x="145" y="54" text-anchor="middle" fill="#047857" font-size="11.5">تُحسب النسبة وتكتمل المهمة</text>

        {{-- Branch 2: Return --}}
        <line x1="310" y1="115" x2="274" y2="115" stroke="#d97706" stroke-width="2.5" marker-end="url(#distArrow)" />
        <rect x="20" y="86" width="250" height="58" rx="12" fill="#fffbeb" stroke="#f59e0b" stroke-width="2" />
        <text x="145" y="110" text-anchor="middle" fill="#92400e" font-size="13" font-weight="800">↩️ إرجاع للتعديل</text>
        <text x="145" y="130" text-anchor="middle" fill="#b45309" font-size="11.5">بسبب إلزامي + تصنيف الإرجاع</text>

        {{-- Branch 3: Transfer / Extend --}}
        <polyline points="392,176 392,196 274,196" fill="none" stroke="#2563eb" stroke-width="2.5" marker-end="url(#distArrow)" />
        <rect x="20" y="164" width="250" height="58" rx="12" fill="#eff6ff" stroke="#3b82f6" stroke-width="2" />
        <text x="145" y="188" text-anchor="middle" fill="#1e3a8a" font-size="13" font-weight="800">{{ __('documentation.walkthrough.chart.6') }}</text>
        <text x="145" y="208" text-anchor="middle" fill="#1d4ed8" font-size="11.5">تكليف جديد لموظف سعودي أو تمديد بسبب</text>

        {{-- Footer Note --}}
        <rect x="20" y="236" width="880" height="36" rx="10" fill="#f1f5f9" stroke="#cbd5e1" stroke-width="1.5" />
        <text x="460" y="259" text-anchor="middle" fill="#334155" font-size="12" font-weight="700">{{ __('documentation.tasks_guide.notify') }}</text>
    </svg>
</div>
