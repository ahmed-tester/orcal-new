{{-- مخطط SVG: دورة مسيرات الرواتب والتحصيل والاعتماد المالي (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط التوضيحي لدورة مسيرات الرواتب والتحصيل</div>
            <div style="font-size: 12.5px; color: #64748b;">مسار تجهيز الكشف التفاعلي واحتساب المستحقات ثم رحلة الاعتماد المالي والصرف أو التحصيل</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; font-size: 12px; font-weight: 800;">
            اعتماد مالي موحّد
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 340" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لدورة مسيرات الرواتب والتحصيل">
        <defs>
            <marker id="payrollArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="340" rx="14" fill="#f8fafc" />

        {{-- الخطوة 1 (أقصى اليمين للعرض العربي) --}}
        <rect x="705" y="22" width="195" height="98" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="705" y="22" width="195" height="28" rx="12" fill="#082c50" />
        <rect x="705" y="38" width="195" height="12" fill="#082c50" />
        <text x="802" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. تصفية الكشف</text>
        <text x="802" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">المنشأة والشهر ونوع العملية</text>
        <text x="802" y="91" text-anchor="middle" fill="#475569" font-size="11.5">سعوديون / أجانب + حالة السداد</text>
        <text x="802" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">4 أنماط عرض مرنة للمنشآت</text>

        <line x1="705" y1="70" x2="672" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#payrollArrow)" />

        {{-- الخطوة 2 --}}
        <rect x="475" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#0369a1" stroke-width="2" />
        <rect x="475" y="22" width="192" height="28" rx="12" fill="#0369a1" />
        <rect x="475" y="38" width="192" height="12" fill="#0369a1" />
        <text x="571" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. احتساب الاستحقاق</text>
        <text x="571" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">الأساسي + البدلات + الإضافي</text>
        <text x="571" y="91" text-anchor="middle" fill="#475569" font-size="11.5">المكافآت والتعويض − الغياب والتأخير</text>
        <text x="571" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">السلف والأقساط مفصولة عن المسير</text>

        <line x1="475" y1="70" x2="442" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#payrollArrow)" />

        {{-- الخطوة 3 --}}
        <rect x="245" y="22" width="192" height="98" rx="14" fill="#ffffff" stroke="#0d9488" stroke-width="2" />
        <rect x="245" y="22" width="192" height="28" rx="12" fill="#0d9488" />
        <rect x="245" y="38" width="192" height="12" fill="#0d9488" />
        <text x="341" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. حفظ ومراجعة الخزنة</text>
        <text x="341" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">حفظ الاستحقاق + طلب اعتماد واحد</text>
        <text x="341" y="91" text-anchor="middle" fill="#475569" font-size="11.5">مراجعة مسؤول الخزنة المؤهل</text>
        <text x="341" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">يُشترط تغطية كافة شركات الطلب</text>

        <line x1="245" y1="70" x2="212" y2="70" stroke="#64748b" stroke-width="2.5" marker-end="url(#payrollArrow)" />

        {{-- الخطوة 4 --}}
        <rect x="20" y="22" width="188" height="98" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="20" y="22" width="188" height="28" rx="12" fill="#059669" />
        <rect x="20" y="38" width="188" height="12" fill="#059669" />
        <text x="114" y="40" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. الاعتماد والصرف</text>
        <text x="114" y="71" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">اعتماد مدير الإدارة العامة</text>
        <text x="114" y="91" text-anchor="middle" fill="#475569" font-size="11.5">إصدار سند الصرف وحركة الخزنة</text>
        <text x="114" y="108" text-anchor="middle" fill="#64748b" font-size="10.5">تنفيذ فوري في معاملة واحدة</text>

        {{-- شريط توضيح مسير التحصيل --}}
        <rect x="20" y="140" width="880" height="78" rx="14" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="460" y="167" text-anchor="middle" fill="#1e40af" font-size="13.5" font-weight="800">📥 مسير التحصيل مقابل مسير الرواتب</text>
        <text x="460" y="191" text-anchor="middle" fill="#1e3a8a" font-size="12">مسير التحصيل يوثّق مبالغ مستحقة على الموظف ويُنفذ مباشرة عبر سند قبض دون المرور بدورة اعتماد الرواتب</text>
        <text x="460" y="209" text-anchor="middle" fill="#1d4ed8" font-size="11.5">لا يظهر الموظف في كشف التحصيل العام إلا إذا كان له سجل تحصيل في نفس الشهر أو تم اختياره كموظف معين</text>

        {{-- شريط الضوابط والحماية --}}
        <rect x="20" y="232" width="880" height="88" rx="14" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="259" text-anchor="middle" fill="#991b1b" font-size="13.5" font-weight="800">🛡️ ضوابط الاحتساب والحماية المالية</text>
        <text x="460" y="283" text-anchor="middle" fill="#7f1d1d" font-size="12" font-weight="700">الصرف المباشر للرواتب مغلق ولا يُخصم من الخزنة إلا بعد موافقة الخزنة ثم اعتماد المدير النهائي (الكل أو لا شيء)</text>
        <text x="460" y="305" text-anchor="middle" fill="#b91c1c" font-size="11.5">⚠️ الموظف الخاضع للسياسة الجديدة بدون ساعات عمل يومية يُتخطى مع تنبيه واضح باسمه دون إيقاف باقي الموظفين</text>
    </svg>
</div>
