{{-- مخطط SVG: إدارة العملاء والمستفيدين (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لإدارة العملاء والمستفيدين</div>
            <div style="font-size: 12.5px; color: #64748b;">تصنيف العميل، توثيق البيانات النظامية الاختيارية، وربطه بعروض الأسعار والفواتير</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #fff1f2; color: #be123c; border: 1px solid #fecdd3; font-size: 12px; font-weight: 800;">
            عملاء ومستفيدون
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 330" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لإدارة العملاء والمستفيدين">
        <defs>
            <marker id="custArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="330" rx="14" fill="#f8fafc" />

        {{-- الخطوة 1 --}}
        <rect x="705" y="22" width="195" height="96" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#082c50" />
        <rect x="705" y="38" width="195" height="12" fill="#082c50" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. تصنيف العميل</text>
        <text x="802" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">فرد • منشأة • جهة حكومية</text>
        <text x="802" y="92" text-anchor="middle" fill="#475569" font-size="11.5">مع تحديد الحالة (نشط / غير نشط)</text>

        <line x1="705" y1="70" x2="672" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#custArrow)" />

        {{-- الخطوة 2 --}}
        <rect x="475" y="22" width="192" height="96" rx="14" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#0369a1" />
        <rect x="475" y="38" width="192" height="12" fill="#0369a1" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. الاسم والسجل والضريبي</text>
        <text x="571" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الاسم إلزامي والباقي اختياري</text>
        <text x="571" y="92" text-anchor="middle" fill="#475569" font-size="11.5">السجل التجاري + الرقم الضريبي</text>

        <line x1="475" y1="70" x2="442" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#custArrow)" />

        {{-- الخطوة 3 --}}
        <rect x="245" y="22" width="192" height="96" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="38" width="192" height="12" fill="#0d9488" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. التواصل والعنوان</text>
        <text x="341" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الجوال والبريد والمدينة</text>
        <text x="341" y="92" text-anchor="middle" fill="#475569" font-size="11.5">العنوان التفصيلي والملاحظات</text>

        <line x1="245" y1="70" x2="212" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#custArrow)" />

        {{-- الخطوة 4 --}}
        <rect x="20" y="22" width="188" height="96" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="38" width="188" height="12" fill="#059669" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. الربط بالعمليات</text>
        <text x="114" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">العروض والفواتير والمعاملات</text>
        <text x="114" y="92" text-anchor="middle" fill="#475569" font-size="11.5">مع خيار الإضافة السريعة من العروض</text>

        {{-- شريط الإشعارات --}}
        <rect x="20" y="138" width="880" height="74" rx="14" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="460" y="165" text-anchor="middle" fill="#1e40af" font-size="13.5" font-weight="800">🔔 إشعارات العملاء والمستفيدين</text>
        <text x="460" y="191" text-anchor="middle" fill="#1e3a8a" font-size="12">لا يُرسل النظام رسائل نصية أو بريد إلكتروني تلقائياً للعملاء؛ حقل الجوال والبريد للتوثيق والمرجعية فقط</text>

        {{-- شريط الضوابط --}}
        <rect x="20" y="226" width="880" height="84" rx="14" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="253" text-anchor="middle" fill="#991b1b" font-size="13.5" font-weight="800">🛡️ ضوابط التسجيل والصلاحيات</text>
        <text x="460" y="277" text-anchor="middle" fill="#7f1d1d" font-size="12" font-weight="700">الرقم الضريبي اختياري بدون إلزام 15 رقماً، والإضافة السريعة من نموذج العرض تكتفي بالنوع والاسم والجوال والسجل والعنوان</text>
        <text x="460" y="299" text-anchor="middle" fill="#b91c1c" font-size="11.5">⚠️ يخضع عرض وإضافة وتعديل وحذف العملاء لصلاحيات العملاء المعتمدة في الأدوار</text>
    </svg>
</div>
