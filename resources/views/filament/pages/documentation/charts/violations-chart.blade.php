{{-- مخطط SVG: دورة المخالفات وصندوق التحصيل (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لدورة المخالفات وصندوق التحصيل</div>
            <div style="font-size: 12.5px; color: #64748b;">مسار تسجيل مخالفات المنشآت، متابعة المراحل والمهل النظامية، والسداد عبر صندوق المخالفات</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #fff1f2; color: #be123c; border: 1px solid #fecdd3; font-size: 12px; font-weight: 800;">
            رصد &bull; متابعة &bull; سداد
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 340" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لدورة المخالفات وصندوق التحصيل">
        <defs>
            <marker id="vioArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="340" rx="14" fill="#f8fafc" />

        {{-- الخطوة 1 --}}
        <rect x="705" y="22" width="195" height="98" rx="14" fill="#ffffff" stroke="#881337" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#881337" />
        <rect x="705" y="38" width="195" height="12" fill="#881337" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. تسجيل المخالفة</text>
        <text x="802" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">المنشأة والتصنيف والنوع</text>
        <text x="802" y="91" text-anchor="middle" fill="#475569" font-size="11.5">الجهة المصدرة + الرقم الخارجي</text>
        <text x="802" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">رقم مخالفة تسلسلي تلقائي</text>

        <line x1="705" y1="70" x2="672" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#vioArrow)" />

        {{-- الخطوة 2 --}}
        <rect x="475" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#be123c" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#be123c" />
        <rect x="475" y="38" width="192" height="12" fill="#be123c" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. المراحل والمهل</text>
        <text x="571" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">6 مراحل متتابعة</text>
        <text x="571" y="91" text-anchor="middle" fill="#475569" font-size="11">تصحيح (14ي) • اعتراض (60ي)</text>
        <text x="571" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">مهلة (90ي) • قانوني • تنفيذ • موقوف</text>

        <line x1="475" y1="70" x2="442" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#vioArrow)" />

        {{-- الخطوة 3 --}}
        <rect x="245" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#d97706" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#d97706" />
        <rect x="245" y="38" width="192" height="12" fill="#d97706" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. صندوق المخالفات</text>
        <text x="341" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">حركات وارد ومنصرف</text>
        <text x="341" y="91" text-anchor="middle" fill="#475569" font-size="11.5">رقم سند تسلسلي تلقائي للمنشأة</text>
        <text x="341" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">سداد مخالفة واحدة أو عدة مخالفات</text>

        <line x1="245" y1="70" x2="212" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#vioArrow)" />

        {{-- الخطوة 4 --}}
        <rect x="20" y="22" width="188" height="98" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="38" width="188" height="12" fill="#059669" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. التسوية والرصيد</text>
        <text x="114" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">تحديث المدفوع والمتبقي</text>
        <text x="114" y="91" text-anchor="middle" fill="#475569" font-size="11.5">معلق • غير مسدد • جزئي • مسدد</text>
        <text x="114" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">حساب الرصيد التراكمي لكل منشأة</text>

        {{-- شريط التنبيهات والتكامل --}}
        <rect x="20" y="140" width="880" height="78" rx="14" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="460" y="167" text-anchor="middle" fill="#1e40af" font-size="13.5" font-weight="800">🔔 المتابعة والتنبيهات واللوائح الاسترشادية</text>
        <text x="460" y="191" text-anchor="middle" fill="#1e3a8a" font-size="12">تظهر المخالفات ومواعيد انتهاء مراحلها في شاشة تقرير التنبيهات ولوحة أداء المنشآت والأقسام حسب درجة الإلحاح</text>
        <text x="460" y="209" text-anchor="middle" fill="#1d4ed8" font-size="11.5">توفر شاشة «لوائح وأنظمة المخالفات» المرجع النظامي والحدود المالية الاسترشادية لكل تصنيف</text>

        {{-- شريط الضوابط والحماية --}}
        <rect x="20" y="232" width="880" height="88" rx="14" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="259" text-anchor="middle" fill="#991b1b" font-size="13.5" font-weight="800">🛡️ ضوابط الصندوق ومنع التكرار</text>
        <text x="460" y="283" text-anchor="middle" fill="#7f1d1d" font-size="12" font-weight="700">سندات الصرف الجماعية تقفل سجلات المخالفات ذرياً وتتحقق من مطابقة المبلغ للمتبقي الفعلي</text>
        <text x="460" y="305" text-anchor="middle" fill="#b91c1c" font-size="11.5">لا يتم خصم مخالفات المنشآت من مسيرات رواتب الموظفين؛ وإنما تُسدد من صندوق حركات المخالفات أو تُتابع مستقلاً</text>
    </svg>
</div>
