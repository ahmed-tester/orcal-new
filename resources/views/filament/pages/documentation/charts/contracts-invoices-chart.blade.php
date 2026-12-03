{{-- مخطط SVG: دورة الفواتير والتحصيل وتوريد العهد (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لدورة الفواتير والتحصيل وتوريد العهد</div>
            <div style="font-size: 12.5px; color: #64748b;">إنشاء الفاتورة وضبط الضريبة، تسجيل التحصيل النقدي أو غير النقدي، ثم التأكيد أو التوريد للخزينة</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; font-size: 12px; font-weight: 800;">
            دورة مالية موحّدة
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 350" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لدورة الفواتير والتحصيل وتوريد العهد">
        <defs>
            <marker id="invArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="350" rx="14" fill="#f8fafc" />

        {{-- الخطوة 1 --}}
        <rect x="705" y="22" width="195" height="102" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#082c50" />
        <rect x="705" y="38" width="195" height="12" fill="#082c50" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. إنشاء الفاتورة</text>
        <text x="802" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">المنشأة والنوع والعميل</text>
        <text x="802" y="91" text-anchor="middle" fill="#475569" font-size="11.5">البنود + نسبة الضريبة (افتراضي 0)</text>
        <text x="802" y="109" text-anchor="middle" fill="#64748b" font-size="10.5">خيار تم التحصيل عند الإنشاء</text>

        <line x1="705" y1="72" x2="672" y2="72" stroke="#64748b" stroke-width="2.5" marker-end="url(#invArrow)" />

        {{-- الخطوة 2 --}}
        <rect x="475" y="22" width="192" height="102" rx="14" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#0369a1" />
        <rect x="475" y="38" width="192" height="12" fill="#0369a1" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. تسجيل التحصيل</text>
        <text x="571" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">نقدي أو غير نقدي</text>
        <text x="571" y="91" text-anchor="middle" fill="#475569" font-size="11.5">النقدي: يدخل عهدة الموظف فوراً</text>
        <text x="571" y="109" text-anchor="middle" fill="#64748b" font-size="10.5">غير النقدي: بانتظار التأكيد</text>

        <line x1="475" y1="72" x2="442" y2="72" stroke="#64748b" stroke-width="2.5" marker-end="url(#invArrow)" />

        {{-- الخطوة 3 --}}
        <rect x="245" y="22" width="192" height="102" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="38" width="192" height="12" fill="#0d9488" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. التأكيد أو التوريد</text>
        <text x="341" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">تأكيد غير النقدي / توريد العهدة</text>
        <text x="341" y="91" text-anchor="middle" fill="#475569" font-size="11.5">تأكيد غير النقدي بالمرجع والإثبات</text>
        <text x="341" y="109" text-anchor="middle" fill="#64748b" font-size="10.5">توريد العهدة النقدية برمز التوقيع</text>

        <line x1="245" y1="72" x2="212" y2="72" stroke="#64748b" stroke-width="2.5" marker-end="url(#invArrow)" />

        {{-- الخطوة 4 --}}
        <rect x="20" y="22" width="188" height="102" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="38" width="188" height="12" fill="#059669" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. الترحيل للخزينة</text>
        <text x="114" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">تحديث المدفوع والرصيد</text>
        <text x="114" y="91" text-anchor="middle" fill="#475569" font-size="11.5">قيد وارد في الخزينة عند التأكيد</text>
        <text x="114" y="109" text-anchor="middle" fill="#64748b" font-size="10.5">مع إمكانية العكس للمخولين</text>

        {{-- شريط الإشعارات --}}
        <rect x="20" y="144" width="880" height="76" rx="14" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="460" y="170" text-anchor="middle" fill="#1e40af" font-size="13.5" font-weight="800">🔔 إشعارات الفواتير والتحصيل</text>
        <text x="460" y="193" text-anchor="middle" fill="#1e3a8a" font-size="12">التحصيل غير النقدي يُشعر مؤكدي التحصيل، والتأكيد يُشعر منشئ الفاتورة، وتوريد العهدة يُشعر مؤكدي العهد ثم المحصل</text>
        <text x="460" y="211" text-anchor="middle" fill="#1d4ed8" font-size="11.5">عكس أي تحصيل مؤكد يُشعر منشئ الفاتورة والمحصل (مع استبعاد متخذ الإجراء في كل المراحل)</text>

        {{-- شريط الضوابط المهمة --}}
        <rect x="20" y="232" width="880" height="96" rx="14" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="259" text-anchor="middle" fill="#991b1b" font-size="13.5" font-weight="800">🛡️ حماية الفواتير ذات الأثر المالي</text>
        <text x="460" y="283" text-anchor="middle" fill="#7f1d1d" font-size="12" font-weight="700">أي فاتورة لها أثر مالي أو مرتبطة بمعاملة خدمة أو مصروف تجديد يُمنع تعديل بنودها ومبالغها ومنشأتها أو حذفها</text>
        <text x="460" y="305" text-anchor="middle" fill="#b91c1c" font-size="11.5">⚠️ نسبة الضريبة في الفاتورة تبدأ من صفر وتُدخل يدوياً لكل بند، ولا تتصل الفواتير بمسيرات الرواتب أو التحصيل</text>
    </svg>
</div>
