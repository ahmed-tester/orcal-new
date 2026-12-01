{{-- مخطط SVG: هيكل الأقسام ثلاثي الطبقات ومسار الحذف الآمن (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 المخطط الهيكلي للأقسام ثلاثية الطبقات ومسار الحذف الآمن</div>
            <div style="font-size: 12.5px; color: #64748b;">نظرة سريعة على الطبقات الثلاث المعتمدة، ومنع الطبقة الرابعة، وخيارات الحذف والنقل</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe; font-size: 12px; font-weight: 800;">
            3 طبقات فقط
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 470" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط الهيكلي للأقسام ثلاثية الطبقات">
        <defs>
            <linearGradient id="depGrad1" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#082c50" /><stop offset="100%" stop-color="#0a4d8c" /></linearGradient>
            <linearGradient id="depGrad2" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#4338ca" /><stop offset="100%" stop-color="#6366f1" /></linearGradient>
            <linearGradient id="depGrad3a" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#047857" /><stop offset="100%" stop-color="#10b981" /></linearGradient>
            <linearGradient id="depGrad3b" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#0f766e" /><stop offset="100%" stop-color="#14b8a6" /></linearGradient>
            <marker id="depArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
            <marker id="depArrowRed" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#dc2626" /></marker>
        </defs>

        <rect x="0" y="0" width="920" height="470" rx="14" fill="#f8fafc" />

        <g>
            <rect x="230" y="18" width="460" height="86" rx="14" fill="#ffffff" stroke="#0a4d8c" stroke-width="2" />
            <rect x="230" y="18" width="460" height="30" rx="12" fill="url(#depGrad1)" />
            <rect x="230" y="36" width="460" height="12" fill="url(#depGrad1)" />
            <text x="460" y="38" text-anchor="middle" fill="#ffffff" font-size="14" font-weight="800">الطبقة الأولى • إدارة المجموعة (كود تلقائي من المستوى الأول)</text>
            <text x="460" y="69" text-anchor="middle" fill="#0f172a" font-size="13" font-weight="700">تحت مظلة المجموعة بالكامل — بدون ربط بمنشآت محددة</text>
            <text x="460" y="90" text-anchor="middle" fill="#475569" font-size="12">يديرها السوبر أدمن فقط • يمكن تعيين مدير سعودي وصلاحيات تجديد المستندات</text>
        </g>

        <line x1="460" y1="104" x2="460" y2="142" stroke="#64748b" stroke-width="2.5" marker-end="url(#depArrow)" />
        <rect x="472" y="112" width="146" height="22" rx="11" fill="#e0e7ff" />
        <text x="545" y="127" text-anchor="middle" fill="#3730a3" font-size="11" font-weight="700">الأب مقفل عند الإنشاء</text>

        <g>
            <rect x="245" y="146" width="430" height="82" rx="14" fill="#ffffff" stroke="#4f46e5" stroke-width="2" />
            <rect x="245" y="146" width="430" height="30" rx="12" fill="url(#depGrad2)" />
            <rect x="245" y="164" width="430" height="12" fill="url(#depGrad2)" />
            <text x="460" y="166" text-anchor="middle" fill="#ffffff" font-size="14" font-weight="800">الطبقة الثانية • القسم الرئيسي العام (كود تلقائي من المستوى الثاني)</text>
            <text x="460" y="196" text-anchor="middle" fill="#0f172a" font-size="13" font-weight="700">على مستوى المجموعة — بدون ربط بمنشآت وبدون مدير</text>
            <text x="460" y="216" text-anchor="middle" fill="#475569" font-size="12">الإنشاء والتعديل والحذف محصور في السوبر أدمن فقط</text>
        </g>

        <line x1="460" y1="228" x2="460" y2="254" stroke="#64748b" stroke-width="2.5" />
        <line x1="230" y1="254" x2="690" y2="254" stroke="#64748b" stroke-width="2.5" />
        <line x1="230" y1="254" x2="230" y2="282" stroke="#64748b" stroke-width="2.5" marker-end="url(#depArrow)" />
        <line x1="690" y1="254" x2="690" y2="282" stroke="#64748b" stroke-width="2.5" marker-end="url(#depArrow)" />

        <g>
            <rect x="495" y="286" width="390" height="86" rx="14" fill="#ffffff" stroke="#0f766e" stroke-width="2" />
            <rect x="495" y="286" width="390" height="30" rx="12" fill="url(#depGrad3b)" />
            <rect x="495" y="304" width="390" height="12" fill="url(#depGrad3b)" />
            <text x="690" y="306" text-anchor="middle" fill="#ffffff" font-size="13.5" font-weight="800">الطبقة الثالثة • قسم فرعي مشترك بين عدة منشآت</text>
            <text x="690" y="336" text-anchor="middle" fill="#0f172a" font-size="12.5" font-weight="700">يُربط بمجموعة منشآت محددة</text>
            <text x="690" y="357" text-anchor="middle" fill="#475569" font-size="11.5">يراه ويديره الملاك والموظفون المصرح لهم لتلك المنشآت</text>
        </g>

        <g>
            <rect x="35" y="286" width="390" height="86" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
            <rect x="35" y="286" width="390" height="30" rx="12" fill="url(#depGrad3a)" />
            <rect x="35" y="304" width="390" height="12" fill="url(#depGrad3a)" />
            <text x="230" y="306" text-anchor="middle" fill="#ffffff" font-size="13.5" font-weight="800">الطبقة الثالثة • قسم فرعي لمنشأة واحدة</text>
            <text x="230" y="336" text-anchor="middle" fill="#0f172a" font-size="12.5" font-weight="700">يُربط إلزاميًا بمنشأة واحدة محددة</text>
            <text x="230" y="357" text-anchor="middle" fill="#475569" font-size="11.5">يديره السوبر أدمن أو المالك أو الموظف بصلاحية الأقسام</text>
        </g>

        <line x1="230" y1="372" x2="230" y2="404" stroke="#dc2626" stroke-width="2" stroke-dasharray="5 4" marker-end="url(#depArrowRed)" />
        <line x1="690" y1="372" x2="690" y2="404" stroke="#dc2626" stroke-width="2" stroke-dasharray="5 4" marker-end="url(#depArrowRed)" />
        <rect x="200" y="408" width="520" height="44" rx="12" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="460" y="435" text-anchor="middle" fill="#b91c1c" font-size="13.5" font-weight="800">⛔ الطبقة الرابعة ممنوعة تمامًا على مستوى الشاشة والنظام</text>
    </svg>

    <div style="margin-top: 16px; padding-top: 14px; border-top: 1px dashed #cbd5e1;">
        <div style="font-size: 14.5px; font-weight: 800; color: #0f172a; margin-bottom: 10px;">🔀 مخطط قرار الحذف الآمن ونقل البيانات</div>
        <svg class="orcal-diagram-svg" viewBox="0 0 920 220" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="مخطط قرار الحذف الآمن ونقل البيانات في الأقسام">
            <rect x="0" y="0" width="920" height="220" rx="14" fill="#f8fafc" />

            <rect x="720" y="75" width="175" height="64" rx="12" fill="#082c50" />
            <text x="807" y="102" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">طلب حذف قسم</text>
            <text x="807" y="122" text-anchor="middle" fill="#bfdbfe" font-size="11.5">فحص البيانات المرتبطة أولًا</text>

            <line x1="720" y1="107" x2="650" y2="107" stroke="#64748b" stroke-width="2.5" marker-end="url(#depArrow)" />

            <polygon points="560,48 646,107 560,166 474,107" fill="#fffbeb" stroke="#d97706" stroke-width="2.5" />
            <text x="560" y="103" text-anchor="middle" fill="#92400e" font-size="12.5" font-weight="800">هل توجد بيانات</text>
            <text x="560" y="121" text-anchor="middle" fill="#92400e" font-size="12.5" font-weight="800">أو موظفون مرتبطون؟</text>

            <polyline points="560,48 560,26 420,26" fill="none" stroke="#059669" stroke-width="2.5" marker-end="url(#depArrow)" />
            <rect x="466" y="14" width="44" height="20" rx="10" fill="#d1fae5" />
            <text x="488" y="28" text-anchor="middle" fill="#065f46" font-size="11" font-weight="800">نعم</text>

            <rect x="30" y="12" width="384" height="58" rx="12" fill="#ecfdf5" stroke="#10b981" stroke-width="2" />
            <text x="222" y="36" text-anchor="middle" fill="#065f46" font-size="13" font-weight="800">خيار 1: نقل البيانات لقسم متوافق + أرشفة القسم</text>
            <text x="222" y="56" text-anchor="middle" fill="#047857" font-size="11.5">يحافظ على هويات الموظفين والسجل المالي بالكامل</text>

            <polyline points="474,107 420,107" fill="none" stroke="#d97706" stroke-width="2.5" marker-end="url(#depArrow)" />
            <rect x="30" y="78" width="384" height="58" rx="12" fill="#fffbeb" stroke="#f59e0b" stroke-width="2" />
            <text x="222" y="102" text-anchor="middle" fill="#92400e" font-size="13" font-weight="800">خيار 2: أرشفة منطقية للقسم وتوابعه (بتأكيد نصي ثانٍ)</text>
            <text x="222" y="122" text-anchor="middle" fill="#b45309" font-size="11.5">حذف منطقي قابل للاستعادة الإدارية بواسطة السوبر أدمن</text>

            <polyline points="560,166 560,180 420,180" fill="none" stroke="#2563eb" stroke-width="2.5" marker-end="url(#depArrow)" />
            <rect x="470" y="168" width="36" height="20" rx="10" fill="#dbeafe" />
            <text x="488" y="182" text-anchor="middle" fill="#1e40af" font-size="11" font-weight="800">لا</text>

            <rect x="30" y="150" width="384" height="54" rx="12" fill="#eff6ff" stroke="#3b82f6" stroke-width="2" />
            <text x="222" y="173" text-anchor="middle" fill="#1e3a8a" font-size="13" font-weight="800">أرشفة منطقية مباشرة</text>
            <text x="222" y="192" text-anchor="middle" fill="#1d4ed8" font-size="11.5">الحذف النهائي من قاعدة البيانات ممنوع تمامًا</text>
        </svg>
    </div>
</div>
