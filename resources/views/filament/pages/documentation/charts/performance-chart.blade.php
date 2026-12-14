{{-- مخطط SVG: منظومة الأداء والإشراف والتصعيدات (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لمنظومة الأداء والإشراف</div>
            <div style="font-size: 12.5px; color: #64748b;">لوحة أداء المنشآت والأقسام وأداء الموظفين وتقييم المشرفين والتصعيدات</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe; font-size: 12px; font-weight: 800;">
            تقييم المشرف • 50% أداء الفريق + 50% تكليفاته الشخصية
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 340" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لمنظومة الأداء والإشراف">
        <defs>
            <marker id="perfArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="340" rx="14" fill="#f8fafc" />

        {{-- الخطوة 1 --}}
        <rect x="705" y="22" width="195" height="98" rx="14" fill="#ffffff" stroke="#312e81" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#312e81" />
        <rect x="705" y="38" width="195" height="12" fill="#312e81" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. تجميع البيانات</text>
        <text x="802" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">7 تبويبات حسب الصلاحيات</text>
        <text x="802" y="91" text-anchor="middle" fill="#475569" font-size="11.5">اختر المنشأة والفرع والفترة</text>
        <text x="802" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">«عرض حسب القسم» يبدأ بالأقل درجة</text>

        <line x1="705" y1="70" x2="672" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#perfArrow)" />

        {{-- الخطوة 2 --}}
        <rect x="475" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#4f46e5" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#4f46e5" />
        <rect x="475" y="38" width="192" height="12" fill="#4f46e5" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. مقياس الأداء (0-100)</text>
        <text x="571" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">{{ __('documentation.walkthrough.chart.7') }}</text>
        <text x="571" y="91" text-anchor="middle" fill="#475569" font-size="11.5">{{ __('documentation.walkthrough.chart.8') }}</text>
        <text x="571" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">{{ __('documentation.walkthrough.chart.9') }}</text>

        <line x1="475" y1="70" x2="442" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#perfArrow)" />

        {{-- الخطوة 3 --}}
        <rect x="245" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="38" width="192" height="12" fill="#0d9488" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. الموظفون والمشرفون</text>
        <text x="341" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">«لوحتي» و«الأداء» في ملف الموظف</text>
        <text x="341" y="91" text-anchor="middle" fill="#475569" font-size="11.5">تقرير تقييم المشرفين</text>
        <text x="341" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">أداء الفريق وأداء المشرف الشخصي</text>

        <line x1="245" y1="70" x2="212" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#perfArrow)" />

        {{-- الخطوة 4 --}}
        <rect x="20" y="22" width="188" height="98" rx="14" fill="#ffffff" stroke="#dc2626" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#dc2626" />
        <rect x="20" y="38" width="188" height="12" fill="#dc2626" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. التصعيدات والقرار</text>
        <text x="114" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">رصد التراجع وإغلاقه</text>
        <text x="114" y="91" text-anchor="middle" fill="#475569" font-size="11.5">{{ __('documentation.walkthrough.chart.10') }}</text>
        <text x="114" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">{{ __('documentation.walkthrough.chart.11') }}</text>

        {{-- شريط الإشعارات والتصعيدات --}}
        <rect x="20" y="140" width="880" height="78" rx="14" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="460" y="167" text-anchor="middle" fill="#1e40af" font-size="13.5" font-weight="800">🔔 تنبيهات تراجع الأداء والتصعيدات</text>
        <text x="460" y="191" text-anchor="middle" fill="#1e3a8a" font-size="12">يفتح الفحص المجدول تصعيدًا إذا هبطت درجة قسم مؤهل داخل منشأة دون 65</text>
        <text x="460" y="209" text-anchor="middle" fill="#1d4ed8" font-size="11.5">{{ __('documentation.walkthrough.chart.12') }}</text>

        {{-- شريط الحوكمة والصلاحيات --}}
        <rect x="20" y="232" width="880" height="88" rx="14" fill="#f0fdf4" stroke="#86efac" stroke-width="2" />
        <text x="460" y="259" text-anchor="middle" fill="#166534" font-size="13.5" font-weight="800">🛡️ حوكمة النطاق والخصوصية</text>
        <text x="460" y="283" text-anchor="middle" fill="#14532d" font-size="12" font-weight="700">يرى المشرف نفسه وفريق الإشراف في الفترة المختارة ضمن نطاق المنشأة والفرع</text>
        <text x="460" y="305" text-anchor="middle" fill="#15803d" font-size="11.5">تظهر مؤشرات التكليفات للسعوديين، وتُعرض مؤشرات الخدمات عند توفر نطاقها وصلاحيتها</text>
    </svg>
</div>
