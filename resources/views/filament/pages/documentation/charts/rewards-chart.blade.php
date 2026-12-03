{{-- مخطط SVG: دورة المكافآت والحوافز (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لدورة المكافآت والحوافز</div>
            <div style="font-size: 12.5px; color: #64748b;">احتساب قيمة الساعات والدقائق، مراجعة الحالات الأربع، وتأثيرها على مسير الرواتب</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #fffbeb; color: #b45309; border: 1px solid #fde68a; font-size: 12px; font-weight: 800;">
            ملخص + سجل تفصيلي
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 340" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لدورة المكافآت والحوافز">
        <defs>
            <marker id="rewardArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="340" rx="14" fill="#f8fafc" />

        {{-- الخطوة 1 --}}
        <rect x="705" y="22" width="195" height="98" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#082c50" />
        <rect x="705" y="38" width="195" height="12" fill="#082c50" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. اختيار الموظف والتاريخ</text>
        <text x="802" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">توليد رقم المكافأة تلقائياً</text>
        <text x="802" y="91" text-anchor="middle" fill="#475569" font-size="11.5">سحب الراتب الأساسي من الملف</text>
        <text x="802" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">حساب أجر الساعة (الأساسي ÷ 240)</text>

        <line x1="705" y1="70" x2="672" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#rewardArrow)" />

        {{-- الخطوة 2 --}}
        <rect x="475" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#0369a1" />
        <rect x="475" y="38" width="192" height="12" fill="#0369a1" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. حساب الصافي</text>
        <text x="571" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الساعات + الدقائق الإضافية</text>
        <text x="571" y="91" text-anchor="middle" fill="#475569" font-size="11.5">بمعدل 100% عادي (قابل للتعديل)</text>
        <text x="571" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">صافي المكافأة = مبلغ الساعات + الدقائق</text>

        <line x1="475" y1="70" x2="442" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#rewardArrow)" />

        {{-- الخطوة 3 --}}
        <rect x="245" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="38" width="192" height="12" fill="#0d9488" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. اعتماد المكافأة</text>
        <text x="341" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">معلقة ⬅ معتمدة أو ملغاة</text>
        <text x="341" y="91" text-anchor="middle" fill="#475569" font-size="11.5">المعتمدة فقط تدخل في المسير</text>
        <text x="341" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">حسب شهر وسنة تاريخ المكافأة</text>

        <line x1="245" y1="70" x2="212" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#rewardArrow)" />

        {{-- الخطوة 4 --}}
        <rect x="20" y="22" width="188" height="98" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="38" width="188" height="12" fill="#059669" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. الصرف والملخص</text>
        <text x="114" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">مصروفة (مع تاريخ وسند خزينة)</text>
        <text x="114" y="91" text-anchor="middle" fill="#475569" font-size="11.5">تُستبعد من مسير الرواتب</text>
        <text x="114" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">شاشة ملخص سنوي + سجل تفصيلي</text>

        {{-- شريط الإشعارات --}}
        <rect x="20" y="140" width="880" height="74" rx="14" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="460" y="167" text-anchor="middle" fill="#1e40af" font-size="13.5" font-weight="800">🔔 إشعارات المكافآت والحوافز</text>
        <text x="460" y="193" text-anchor="middle" fill="#1e3a8a" font-size="12">لا يُرسل النظام إشعارات تلقائية عند تسجيل المكافأة أو اعتمادها أو صرفها؛ وتُتابع الحالات من شاشات الملخص والجدول</text>

        {{-- شريط الضوابط المهمة --}}
        <rect x="20" y="228" width="880" height="92" rx="14" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="255" text-anchor="middle" fill="#991b1b" font-size="13.5" font-weight="800">🛡️ الحالات الفعلية وضوابط التكامل مع الرواتب</text>
        <text x="460" y="279" text-anchor="middle" fill="#7f1d1d" font-size="12" font-weight="700">الحالات الأربع المعتمدة هي: معلقة، معتمدة، مصروفة، ملغاة (لا توجد حالة مرفوضة، ولا يُضرب أجر الساعة في 150% تلقائياً)</text>
        <text x="460" y="301" text-anchor="middle" fill="#b91c1c" font-size="11.5">⚠️ لتجنب التكرار: المكافآت بحالة «مصروفة» لا تُجمع في مسير الراتب؛ وتُجمع فقط المكافآت بحالة «معتمدة» لنفس الشهر</text>
    </svg>
</div>
