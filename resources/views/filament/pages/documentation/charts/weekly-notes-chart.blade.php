{{-- مخطط SVG: مسار الملاحظات الأسبوعية والحالات الخمس (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لدورة الملاحظات الأسبوعية وحالاتها الخمس</div>
            <div style="font-size: 12.5px; color: #64748b;">توثيق الملاحظة على مستوى المنشأة وإسنادها اختياريًا لموظف سعودي ومتابعة إغلاقها</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #fffbeb; color: #b45309; border: 1px solid #fde68a; font-size: 12px; font-weight: 800;">
            5 حالات متابعة
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 250" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="مخطط الملاحظات الأسبوعية">
        <defs>
            <marker id="wnArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="250" rx="14" fill="#f8fafc" />

        <rect x="705" y="20" width="195" height="92" rx="14" fill="#ffffff" stroke="#d97706" stroke-width="2" />
        <rect x="705" y="20" width="195" height="28" rx="12" fill="#d97706" />
        <rect x="705" y="36" width="195" height="12" fill="#d97706" />
        <text x="802" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. تسجيل الملاحظة</text>
        <text x="802" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">المنشأة والتاريخ والعنوان</text>
        <text x="802" y="89" text-anchor="middle" fill="#475569" font-size="11.5">رقم وصل تلقائي + محرر نص غني</text>

        <line x1="705" y1="66" x2="672" y2="66" stroke="#64748b" stroke-width="2.5" marker-end="url(#wnArrow)" />

        <rect x="475" y="20" width="192" height="92" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="475" y="20" width="192" height="28" rx="12" fill="#082c50" />
        <rect x="475" y="36" width="192" height="12" fill="#082c50" />
        <text x="571" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. إسناد المتابعة</text>
        <text x="571" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">اختياري لموظف سعودي</text>
        <text x="571" y="89" text-anchor="middle" fill="#475569" font-size="11.5">مصفى حسب المنشأة المختارة</text>

        <line x1="475" y1="66" x2="442" y2="66" stroke="#64748b" stroke-width="2.5" marker-end="url(#wnArrow)" />

        <rect x="245" y="20" width="192" height="92" rx="14" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <rect x="245" y="20" width="192" height="28" rx="12" fill="#0369a1" />
        <rect x="245" y="36" width="192" height="12" fill="#0369a1" />
        <text x="341" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. التنفيذ والمتابعة</text>
        <text x="341" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">تحديث حالة الملاحظة دوريًا</text>
        <text x="341" y="89" text-anchor="middle" fill="#475569" font-size="11.5">من معلقة إلى قيد العمل</text>

        <line x1="245" y1="66" x2="212" y2="66" stroke="#64748b" stroke-width="2.5" marker-end="url(#wnArrow)" />

        <rect x="20" y="20" width="188" height="92" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="20" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="36" width="188" height="12" fill="#059669" />
        <text x="114" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. الإغلاق والفرز</text>
        <text x="114" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">إغلاق أو تأجيل أو إلغاء</text>
        <text x="114" y="89" text-anchor="middle" fill="#475569" font-size="11.5">فلترة بالمنشأة والحالة</text>

        {{-- 5 Statuses Strip --}}
        <rect x="20" y="142" width="880" height="88" rx="12" fill="#ffffff" stroke="#cbd5e1" stroke-width="1.8" />
        <text x="460" y="168" text-anchor="middle" fill="#0f172a" font-size="13" font-weight="800">📌 الحالات الخمس المعتمدة للملاحظات الأسبوعية</text>

        <rect x="720" y="182" width="155" height="34" rx="9" fill="#fef3c7" stroke="#f59e0b" />
        <text x="797" y="204" text-anchor="middle" fill="#92400e" font-size="12" font-weight="800">1. معلقة / جديدة</text>

        <rect x="548" y="182" width="155" height="34" rx="9" fill="#dbeafe" stroke="#3b82f6" />
        <text x="625" y="204" text-anchor="middle" fill="#1e40af" font-size="12" font-weight="800">2. قيد المتابعة والعمل</text>

        <rect x="376" y="182" width="155" height="34" rx="9" fill="#d1fae5" stroke="#10b981" />
        <text x="453" y="204" text-anchor="middle" fill="#065f46" font-size="12" font-weight="800">3. منفذة / مغلقة</text>

        <rect x="204" y="182" width="155" height="34" rx="9" fill="#f3e8ff" stroke="#a855f7" />
        <text x="281" y="204" text-anchor="middle" fill="#6b21a8" font-size="12" font-weight="800">4. مؤجلة</text>

        <rect x="32" y="182" width="155" height="34" rx="9" fill="#fee2e2" stroke="#ef4444" />
        <text x="109" y="204" text-anchor="middle" fill="#991b1b" font-size="12" font-weight="800">5. ملغاة</text>
    </svg>
</div>
