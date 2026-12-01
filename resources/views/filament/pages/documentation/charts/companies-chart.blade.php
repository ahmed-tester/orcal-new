{{-- مخطط SVG: دورة تأسيس المنشأة وحماية حذفها (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لتأسيس المنشأة وحماية الحذف</div>
            <div style="font-size: 12.5px; color: #64748b;">مسار إضافة المنشأة والفروع والمرفقات ثم ربط الملاك والأقسام الفرعية</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; font-size: 12px; font-weight: 800;">
            تعدد المنشآت
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 270" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لتأسيس المنشأة وحماية الحذف">
        <defs>
            <marker id="compArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="270" rx="14" fill="#f8fafc" />

        {{-- Step 1 (Rightmost for RTL) --}}
        <rect x="705" y="22" width="195" height="96" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#082c50" />
        <rect x="705" y="38" width="195" height="12" fill="#082c50" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. البيانات الأساسية</text>
        <text x="802" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الاسم التجاري والحالة</text>
        <text x="802" y="92" text-anchor="middle" fill="#475569" font-size="11.5">رقم منشأة تلقائي + شعار وختم</text>

        <line x1="705" y1="70" x2="672" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#compArrow)" />

        {{-- Step 2 --}}
        <rect x="475" y="22" width="192" height="96" rx="14" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#0369a1" />
        <rect x="475" y="38" width="192" height="12" fill="#0369a1" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. التراخيص والأرقام</text>
        <text x="571" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">السجل والبلدية والدفاع المدني</text>
        <text x="571" y="92" text-anchor="middle" fill="#475569" font-size="11.5">شارات انتهاء السجل (90 / 30 يومًا)</text>

        <line x1="475" y1="70" x2="442" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#compArrow)" />

        {{-- Step 3 --}}
        <rect x="245" y="22" width="192" height="96" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="38" width="192" height="12" fill="#0d9488" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. الفروع والمرفقات</text>
        <text x="341" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">إضافة الفروع داخل النموذج</text>
        <text x="341" y="92" text-anchor="middle" fill="#475569" font-size="11.5">أوقات الدوام + التأخير والغياب</text>

        <line x1="245" y1="70" x2="212" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#compArrow)" />

        {{-- Step 4 --}}
        <rect x="20" y="22" width="188" height="96" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="38" width="188" height="12" fill="#059669" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. الربط بعد الحفظ</text>
        <text x="114" y="72" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الملاك من شاشة الملاك</text>
        <text x="114" y="92" text-anchor="middle" fill="#475569" font-size="11.5">الأقسام الفرعية من شاشة الأقسام</text>

        {{-- Deletion Guard Bottom Bar --}}
        <rect x="20" y="148" width="880" height="100" rx="14" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="176" text-anchor="middle" fill="#991b1b" font-size="14" font-weight="800">🛡️ قاعدة حماية حذف المنشأة</text>
        <text x="460" y="202" text-anchor="middle" fill="#7f1d1d" font-size="12.5" font-weight="700">قبل حذف أي منشأة يقفل النظام سجلها ويفحص جميع جداول النظام والمنشآت التابعة لها</text>
        <text x="460" y="226" text-anchor="middle" fill="#b91c1c" font-size="12">⛔ إذا وُجد أي فرع أو موظف أو فاتورة أو حركة مالية مرتبطة بها يُمنع الحذف فورًا مع رسالة توضيحية</text>
    </svg>
</div>
