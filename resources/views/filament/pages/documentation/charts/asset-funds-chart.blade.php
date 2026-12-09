{{-- مخطط SVG: دورة صندوق الأصول والسندات وكشف الحساب (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لصندوق الأصول وسنداته وكشف الحساب</div>
            <div style="font-size: 12.5px; color: #64748b;">تأسيس الصندوق وضبط نسبة الضريبة الافتراضية، معادلات الإيداع والسحب، وكشف الحساب القابل للتخصيص</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #f0f9ff; color: #0369a1; border: 1px solid #bae6fd; font-size: 12px; font-weight: 800;">
            مستقل عن الخزينة العامة
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 350" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لصندوق الأصول وسنداته وكشف الحساب">
        <defs>
            <marker id="assetArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="350" rx="14" fill="#f8fafc" />

        {{-- الخطوة 1 --}}
        <rect x="705" y="22" width="195" height="102" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#082c50" />
        <rect x="705" y="38" width="195" height="12" fill="#082c50" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. تأسيس الصندوق</text>
        <text x="802" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">اسم الصندوق ونسبة الضريبة</text>
        <text x="802" y="91" text-anchor="middle" fill="#475569" font-size="11.5">ضريبة افتراضية (مثلاً 15%)</text>
        <text x="802" y="109" text-anchor="middle" fill="#64748b" font-size="10.5">تعبأ تلقائياً في سندات الإيداع</text>

        <line x1="705" y1="72" x2="672" y2="72" stroke="#64748b" stroke-width="2.5" marker-end="url(#assetArrow)" />

        {{-- الخطوة 2 --}}
        <rect x="475" y="22" width="192" height="102" rx="14" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#0369a1" />
        <rect x="475" y="38" width="192" height="12" fill="#0369a1" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. سند الإيداع</text>
        <text x="571" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الإجمالي شامل الضريبة</text>
        <text x="571" y="91" text-anchor="middle" fill="#475569" font-size="11.5">فصل الضريبة ⬅ الصافي بعد الضريبة</text>
        <text x="571" y="109" text-anchor="middle" fill="#64748b" font-size="10.5">− نسبة الحجز − حصة الصندوق = الصافي</text>

        <line x1="475" y1="72" x2="442" y2="72" stroke="#64748b" stroke-width="2.5" marker-end="url(#assetArrow)" />

        {{-- الخطوة 3 --}}
        <rect x="245" y="22" width="192" height="102" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="38" width="192" height="12" fill="#0d9488" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. سند السحب</text>
        <text x="341" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">مصروف عام أو مرتبط بإيداع</text>
        <text x="341" y="91" text-anchor="middle" fill="#475569" font-size="11.5">المبلغ بدون ضريبة + الضريبة</text>
        <text x="341" y="109" text-anchor="middle" fill="#64748b" font-size="10.5">يفحص الرصيد المتاح ويمنع السالب</text>

        <line x1="245" y1="72" x2="212" y2="72" stroke="#64748b" stroke-width="2.5" marker-end="url(#assetArrow)" />

        {{-- الخطوة 4 --}}
        <rect x="20" y="22" width="188" height="102" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="38" width="188" height="12" fill="#059669" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. كشف الحساب والطباعة</text>
        <text x="114" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">7 بطاقات + جدولان منفصلان</text>
        <text x="114" y="91" text-anchor="middle" fill="#475569" font-size="11.5">جدول للإيداعات وجدول للسحوبات</text>
        <text x="114" y="109" text-anchor="middle" fill="#64748b" font-size="10.5">تخصيص الأعمدة والبطاقات + طباعة</text>

        {{-- شريط الإشعارات --}}
        <rect x="20" y="144" width="880" height="74" rx="14" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="460" y="171" text-anchor="middle" fill="#1e40af" font-size="13.5" font-weight="800">🔔 إشعارات صندوق الأصول</text>
        <text x="460" y="197" text-anchor="middle" fill="#1e3a8a" font-size="12">لا يُرسل النظام إشعارات تلقائية عند إنشاء صندوق أصول أو تسجيل سندات إيداع أو سحب، ولا يرتبط برصيد الخزينة العامة</text>

        {{-- شريط الضوابط والحماية --}}
        <rect x="20" y="232" width="880" height="96" rx="14" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="259" text-anchor="middle" fill="#991b1b" font-size="13.5" font-weight="800">🛡️ قواعد الحماية ومنع السحب الزائد والحذف</text>
        <text x="460" y="283" text-anchor="middle" fill="#7f1d1d" font-size="12" font-weight="700">يمنع النظام برمجياً تسجيل أي سحب يتجاوز الرصيد المتاح للصندوق، أو يتجاوز المتبقي من سند الإيداع المرتبط به</text>
        <text x="460" y="305" text-anchor="middle" fill="#b91c1c" font-size="11.5">⛔ يُمنع حذف أي سند إيداع إذا كانت هناك سندات سحب مرتبطة به لحين حذف السحوبات المرتبطة أولاً</text>
    </svg>
</div>
