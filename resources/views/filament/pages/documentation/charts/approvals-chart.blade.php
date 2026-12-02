{{-- مخطط SVG: دورة اعتماد السندات ومعاملات الخدمات والضوابط المالية (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لاعتماد السندات ومعاملات الخدمات</div>
            <div style="font-size: 12.5px; color: #64748b;">مسار اعتماد سندات سداد الأقساط وتحصيل الديون ومعاملات الخدمات، والفرق بين الاعتماد الإداري والدورة المالية</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; font-size: 12px; font-weight: 800;">
            اعتماد وحوكمة
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 340" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لاعتماد السندات ومعاملات الخدمات">
        <defs>
            <marker id="approvalsArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="340" rx="14" fill="#f8fafc" />

        {{-- الخطوة 1 (أقصى اليمين للعرض العربي) --}}
        <rect x="705" y="22" width="195" height="98" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#082c50" />
        <rect x="705" y="38" width="195" height="12" fill="#082c50" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. تحديد السجل</text>
        <text x="802" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">مراجعة السند أو المعاملة</text>
        <text x="802" y="91" text-anchor="middle" fill="#475569" font-size="11.5">سداد الأقساط • تحصيل الديون</text>
        <text x="802" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">ومعاملات الخدمات العامة</text>

        <line x1="705" y1="70" x2="672" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#approvalsArrow)" />

        {{-- الخطوة 2 --}}
        <rect x="475" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#0369a1" />
        <rect x="475" y="38" width="192" height="12" fill="#0369a1" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. إجراء الاعتماد</text>
        <text x="571" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">زر الاعتماد حسب الشاشة</text>
        <text x="571" y="91" text-anchor="middle" fill="#475569" font-size="11.5">من الجدول للأقساط والديون</text>
        <text x="571" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">ومن أعلى صفحة العرض/التعديل للخدمات</text>

        <line x1="475" y1="70" x2="442" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#approvalsArrow)" />

        {{-- الخطوة 3 --}}
        <rect x="245" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="38" width="192" height="12" fill="#0d9488" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. تحديث الحالة</text>
        <text x="341" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">تثبيت حالة «معتمد»</text>
        <text x="341" y="91" text-anchor="middle" fill="#475569" font-size="11.5">اعتماد إداري لحالة السجل</text>
        <text x="341" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">مع إمكانية إلغاء الاعتماد للمخولين</text>

        <line x1="245" y1="70" x2="212" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#approvalsArrow)" />

        {{-- الخطوة 4 --}}
        <rect x="20" y="22" width="188" height="98" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="38" width="188" height="12" fill="#059669" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. الدورة المالية للخدمات</text>
        <text x="114" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">تأكيد القبض والتوريد والصرف</text>
        <text x="114" y="91" text-anchor="middle" fill="#475569" font-size="11.5">تأكيد غير النقدي + تسليم العهد</text>
        <text x="114" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">واعتماد صرف المطالبات للخزنة</text>

        {{-- شريط الإشعارات --}}
        <rect x="20" y="140" width="880" height="78" rx="14" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="460" y="167" text-anchor="middle" fill="#1e40af" font-size="13.5" font-weight="800">🔔 إشعارات الاعتماد والعمليات</text>
        <text x="460" y="191" text-anchor="middle" fill="#1e3a8a" font-size="12">اعتماد وإلغاء اعتماد سندات الأقساط والديون لا يُرسل إشعارات؛ بينما معاملات الخدمات تُرسل إشعارات تشغيلية ومالية</text>
        <text x="460" y="209" text-anchor="middle" fill="#1d4ed8" font-size="11.5">تشمل إشعارات الخدمات: التكليف، التأخير، الإتمام، التصعيد، تسجيل القبض، تسليم العهدة، واعتماد وصرف المطالبات والعكس</text>

        {{-- شريط الضوابط المهمة --}}
        <rect x="20" y="232" width="880" height="88" rx="14" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="259" text-anchor="middle" fill="#991b1b" font-size="13.5" font-weight="800">🛡️ ضوابط مهمة في الاعتماد والصلاحيات</text>
        <text x="460" y="283" text-anchor="middle" fill="#7f1d1d" font-size="12" font-weight="700">الاعتماد الإداري يغيّر حالة السند فقط ولا يُرحّل حركة خزينة تلقائياً ولا يمنع التعديل أو الحذف برمجياً</text>
        <text x="460" y="305" text-anchor="middle" fill="#b91c1c" font-size="11.5">⛔ الترحيل الفعلي للخزنة في الخدمات يتم عبر: تأكيد التحصيل غير النقدي، تأكيد توريد العهدة النقدية، أو اعتماد صرف المطالبات</text>
    </svg>
</div>
