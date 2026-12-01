{{-- مخطط SVG: مسار إدارة الموظف غير السعودي وتنبيهات الإقامة (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لملف الموظف غير السعودي (المقيم) وتنبيهات الإقامة</div>
            <div style="font-size: 12.5px; color: #64748b;">الوصول عبر تبويب «غير السعوديين» في شاشة الموظفين الموحدة، ومتابعة مراحل انتهاء الإقامة</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe; font-size: 12px; font-weight: 800;">
            تنبيهات الإقامة 90 / 60 / 30
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 270" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="مخطط إدارة الموظف غير السعودي">
        <defs>
            <marker id="fgArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="270" rx="14" fill="#f8fafc" />

        <rect x="705" y="20" width="195" height="94" rx="14" fill="#ffffff" stroke="#4338ca" stroke-width="2" />
        <rect x="705" y="20" width="195" height="28" rx="12" fill="#4338ca" />
        <rect x="705" y="36" width="195" height="12" fill="#4338ca" />
        <text x="802" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. البيانات والجنسية</text>
        <text x="802" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الاسم والبريد والجنسية</text>
        <text x="802" y="90" text-anchor="middle" fill="#475569" font-size="11.5">حساب العمر تلقائيًا من الميلاد</text>

        <line x1="705" y1="67" x2="672" y2="67" stroke="#64748b" stroke-width="2.5" marker-end="url(#fgArrow)" />

        <rect x="475" y="20" width="192" height="94" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="475" y="20" width="192" height="28" rx="12" fill="#082c50" />
        <rect x="475" y="36" width="192" height="12" fill="#082c50" />
        <text x="571" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. الإقامة والوثائق</text>
        <text x="571" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الإقامة (10 أرقام) إلزامية</text>
        <text x="571" y="90" text-anchor="middle" fill="#475569" font-size="11.5">الجواز + رخصة العمل + التأمين</text>

        <line x1="475" y1="67" x2="442" y2="67" stroke="#64748b" stroke-width="2.5" marker-end="url(#fgArrow)" />

        <rect x="245" y="20" width="192" height="94" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="20" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="36" width="192" height="12" fill="#0d9488" />
        <text x="341" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. الكفيل والمرفقات</text>
        <text x="341" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">بدون / داخلي / خارجي</text>
        <text x="341" y="90" text-anchor="middle" fill="#475569" font-size="11.5">رفع ملفات الإقامة والجواز والعقد</text>

        <line x1="245" y1="67" x2="212" y2="67" stroke="#64748b" stroke-width="2.5" marker-end="url(#fgArrow)" />

        <rect x="20" y="20" width="188" height="94" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="20" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="36" width="188" height="12" fill="#059669" />
        <text x="114" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. التسكين والراتب</text>
        <text x="114" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الراتب الأساسي وساعات العمل</text>
        <text x="114" y="90" text-anchor="middle" fill="#475569" font-size="11.5">المنشأة + الفرع + القسم</text>

        {{-- Iqama Alerts Color Scale --}}
        <rect x="20" y="146" width="880" height="102" rx="12" fill="#ffffff" stroke="#cbd5e1" stroke-width="1.8" />
        <text x="460" y="172" text-anchor="middle" fill="#0f172a" font-size="13.5" font-weight="800">🚦 شارات وتنبيهات انتهاء الإقامة فقط (أكثر من 90 / حتى 90 / حتى 30 يومًا)</text>

        <rect x="620" y="190" width="250" height="42" rx="10" fill="#ecfdf5" stroke="#10b981" stroke-width="1.5" />
        <text x="745" y="216" text-anchor="middle" fill="#065f46" font-size="12.5" font-weight="800">🟢 سارية: أكثر من 90 يومًا</text>

        <rect x="335" y="190" width="250" height="42" rx="10" fill="#fffbeb" stroke="#f59e0b" stroke-width="1.5" />
        <text x="460" y="216" text-anchor="middle" fill="#92400e" font-size="12.5" font-weight="800">🟡 تحذير: 90 إلى 31 يومًا</text>

        <rect x="50" y="190" width="250" height="42" rx="10" fill="#fef2f2" stroke="#ef4444" stroke-width="1.5" />
        <text x="175" y="216" text-anchor="middle" fill="#b91c1c" font-size="12.5" font-weight="800">🔴 خطر: 30 يومًا فأقل أو منتهية</text>
    </svg>
</div>
