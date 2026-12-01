{{-- مخطط SVG: دورة حياة طلب الإجازة والأرصدة ومباشرة العمل (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لدورة حياة طلب الإجازة والأرصدة ومباشرة العمل</div>
            <div style="font-size: 12.5px; color: #64748b;">الرصيد السنوي تراكمي من تاريخ التعيين، والحالات الأربع المعتمدة: معلق • معتمد • مرفوض • ملغى</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #fffbeb; color: #b45309; border: 1px solid #fde68a; font-size: 12px; font-weight: 800;">
            4 حالات معتمدة
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 275" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="مخطط دورة حياة الإجازة">
        <defs>
            <marker id="lvArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="275" rx="14" fill="#f8fafc" />

        <rect x="705" y="20" width="195" height="96" rx="14" fill="#ffffff" stroke="#d97706" stroke-width="2" />
        <rect x="705" y="20" width="195" height="28" rx="12" fill="#d97706" />
        <rect x="705" y="36" width="195" height="12" fill="#d97706" />
        <text x="802" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. تقديم الطلب</text>
        <text x="802" y="70" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">حساب الرصيد التراكمي لحظيًا</text>
        <text x="802" y="92" text-anchor="middle" fill="#475569" font-size="11.5">مزامنة التواريخ والأيام + مرفق</text>

        <line x1="705" y1="68" x2="672" y2="68" stroke="#64748b" stroke-width="2.5" marker-end="url(#lvArrow)" />

        <rect x="475" y="20" width="192" height="96" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="475" y="20" width="192" height="28" rx="12" fill="#059669" />
        <rect x="475" y="36" width="192" height="12" fill="#059669" />
        <text x="571" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. الاعتماد أو الرفض</text>
        <text x="571" y="70" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">منع تجاوز الرصيد إلا بتفويض</text>
        <text x="571" y="92" text-anchor="middle" fill="#475569" font-size="11.5">سبب الرفض إلزامي بالرفض السريع</text>

        <line x1="475" y1="68" x2="442" y2="68" stroke="#64748b" stroke-width="2.5" marker-end="url(#lvArrow)" />

        <rect x="245" y="20" width="192" height="96" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="245" y="20" width="192" height="28" rx="12" fill="#082c50" />
        <rect x="245" y="36" width="192" height="12" fill="#082c50" />
        <text x="341" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. سريان الإجازة</text>
        <text x="341" y="70" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">حماية تلقائية في الحضور</text>
        <text x="341" y="92" text-anchor="middle" fill="#475569" font-size="11.5">يُسجل «في إجازة» بلا غياب</text>

        <line x1="245" y1="68" x2="212" y2="68" stroke="#64748b" stroke-width="2.5" marker-end="url(#lvArrow)" />

        <rect x="20" y="20" width="188" height="96" rx="14" fill="#ffffff" stroke="#4f46e5" stroke-width="2" />
        <rect x="20" y="20" width="188" height="28" rx="12" fill="#4f46e5" />
        <rect x="20" y="36" width="188" height="12" fill="#4f46e5" />
        <text x="114" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. مباشرة العمل</text>
        <text x="114" y="70" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">من الجدول أو شاشة التعديل</text>
        <text x="114" y="92" text-anchor="middle" fill="#475569" font-size="11.5">مؤشر عودة مبكرة/بالموعد/متأخر</text>

        <rect x="470" y="148" width="430" height="104" rx="12" fill="#fffbeb" stroke="#f59e0b" stroke-width="1.8" />
        <text x="685" y="176" text-anchor="middle" fill="#92400e" font-size="13.5" font-weight="800">⚠️ تنبيه: العودة المبكرة والرصيد</text>
        <text x="685" y="202" text-anchor="middle" fill="#78350f" font-size="12">تسجيل تاريخ العودة المبكر للعرض والتنبيه فقط ولا يسترد الأيام تلقائيًا</text>
        <text x="685" y="224" text-anchor="middle" fill="#b45309" font-size="11.5">لاسترداد الأيام في الرصيد يلزم تعديل عدد الأيام أو تاريخ النهاية يدويًا</text>

        <rect x="20" y="148" width="430" height="104" rx="12" fill="#eff6ff" stroke="#93c5fd" stroke-width="1.8" />
        <text x="235" y="176" text-anchor="middle" fill="#1e3a8a" font-size="13.5" font-weight="800">ℹ️ العلاقة مع مسيرات الرواتب</text>
        <text x="235" y="202" text-anchor="middle" fill="#1e40af" font-size="12">لا تقوم مسيرات الرواتب حاليًا بخصم الإجازات بدون راتب أو تأخير العودة آليًا</text>
        <text x="235" y="224" text-anchor="middle" fill="#475569" font-size="11.5">تُعالج أي خصومات مالية مرتبطة بها يدويًا عند إعداد المسير</text>
    </svg>
</div>
