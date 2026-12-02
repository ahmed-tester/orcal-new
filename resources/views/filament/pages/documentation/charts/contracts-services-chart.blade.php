{{-- مخطط SVG: دليل الخدمات والتسعير (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لدليل الخدمات والتسعير</div>
            <div style="font-size: 12.5px; color: #64748b;">تعريف الخدمة وتحديد نطاقها (عامة أم تابعة لمنشأة) والمستفيد منها وسعرها المعتمد</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #ecfeff; color: #0e7490; border: 1px solid #a5f3fc; font-size: 12px; font-weight: 800;">
            خدمات وتسعير
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 330" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لدليل الخدمات والتسعير">
        <defs>
            <marker id="servArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="330" rx="14" fill="#f8fafc" />

        {{-- الخطوة 1 --}}
        <rect x="705" y="22" width="195" height="96" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#082c50" />
        <rect x="705" y="38" width="195" height="12" fill="#082c50" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. نطاق الخدمة</text>
        <text x="802" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">خدمة عامة أو لمنشأة</text>
        <text x="802" y="92" text-anchor="middle" fill="#475569" font-size="11.5">عامة: يظهر اسم المستفيد</text>

        <line x1="705" y1="70" x2="672" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#servArrow)" />

        {{-- الخطوة 2 --}}
        <rect x="475" y="22" width="192" height="96" rx="14" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#0369a1" />
        <rect x="475" y="38" width="192" height="12" fill="#0369a1" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. اسم الخدمة والتصنيف</text>
        <text x="571" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الاسم + الفئة والحالة</text>
        <text x="571" y="92" text-anchor="middle" fill="#475569" font-size="11.5">حالة الخدمة (نشط / غير نشط)</text>

        <line x1="475" y1="70" x2="442" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#servArrow)" />

        {{-- الخطوة 3 --}}
        <rect x="245" y="22" width="192" height="96" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="38" width="192" height="12" fill="#0d9488" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. الجهة المستهدفة</text>
        <text x="341" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">خدمة لموظف أو لمنشأة</text>
        <text x="341" y="92" text-anchor="middle" fill="#475569" font-size="11.5">للموظف يظهر حقل اختياره</text>

        <line x1="245" y1="70" x2="212" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#servArrow)" />

        {{-- الخطوة 4 --}}
        <rect x="20" y="22" width="188" height="96" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="38" width="188" height="12" fill="#059669" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. السعر والملاحظات</text>
        <text x="114" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">تحديد السعر بالريال السعودي</text>
        <text x="114" y="92" text-anchor="middle" fill="#475569" font-size="11.5">حقل الملاحظات + الربط بالمعاملات</text>

        {{-- شريط الإشعارات --}}
        <rect x="20" y="138" width="880" height="74" rx="14" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="460" y="165" text-anchor="middle" fill="#1e40af" font-size="13.5" font-weight="800">🔔 إشعارات دليل الخدمات</text>
        <text x="460" y="191" text-anchor="middle" fill="#1e3a8a" font-size="12">لا يُرسل النظام إشعارات تلقائية عند إضافة خدمة أو تعديل سعرها في الدليل</text>

        {{-- شريط الضوابط --}}
        <rect x="20" y="226" width="880" height="84" rx="14" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="253" text-anchor="middle" fill="#991b1b" font-size="13.5" font-weight="800">🛡️ صلاحيات ونطاق استخدام الخدمات</text>
        <text x="460" y="277" text-anchor="middle" fill="#7f1d1d" font-size="12" font-weight="700">تخضع الخدمات لصلاحيات العرض والإنشاء والتعديل والحذف، وتُستخدم في معاملات الخدمات وتقاريرها</text>
        <text x="460" y="299" text-anchor="middle" fill="#b91c1c" font-size="11.5">⚠️ قائمة بنود عروض الأسعار تُدخل يدوياً ولا تسحب الأسعار تلقائياً من هذا الدليل</text>
    </svg>
</div>
