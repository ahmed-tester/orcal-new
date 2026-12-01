{{-- مخطط SVG: الترتيب الصحيح لتأسيس المنظومة وعزل المنشآت والفروع (عربي بالكامل) --}}
<div class="orcal-svg-chart-shell" style="margin: 0 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">📊 مخطط الترتيب الصحيح لتأسيس المنظومة والفروع وعزل البيانات</div>
            <div style="font-size: 12.5px; color: #64748b;">المنشأة أولًا، ثم الفروع والملاك والأقسام الفرعية، ثم تسكين الموظفين</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; font-size: 12px; font-weight: 800;">
            عزل المنشآت والفروع
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 920 275" width="100%" style="min-width: 680px; width: 100%; height: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="مخطط تأسيس المنظومة والفروع">
        <defs>
            <marker id="brArrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" /></marker>
        </defs>
        <rect x="0" y="0" width="920" height="275" rx="14" fill="#f8fafc" />

        <rect x="705" y="20" width="195" height="94" rx="14" fill="#ffffff" stroke="#082c50" stroke-width="2" />
        <rect x="705" y="20" width="195" height="28" rx="12" fill="#082c50" />
        <rect x="705" y="36" width="195" height="12" fill="#082c50" />
        <text x="802" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">1. المنشأة أولًا</text>
        <text x="802" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">تأسيس الكيان التجاري</text>
        <text x="802" y="90" text-anchor="middle" fill="#475569" font-size="11.5">السجل التجاري والشعار والختم</text>

        <line x1="705" y1="67" x2="672" y2="67" stroke="#64748b" stroke-width="2.5" marker-end="url(#brArrow)" />

        <rect x="475" y="20" width="192" height="94" rx="14" fill="#ffffff" stroke="#059669" stroke-width="2" />
        <rect x="475" y="20" width="192" height="28" rx="12" fill="#059669" />
        <rect x="475" y="36" width="192" height="12" fill="#059669" />
        <text x="571" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">2. الفروع المدمجة</text>
        <text x="571" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">من داخل نموذج المنشأة</text>
        <text x="571" y="90" text-anchor="middle" fill="#475569" font-size="11.5">كود تلقائي + الدوام والغياب</text>

        <line x1="475" y1="67" x2="442" y2="67" stroke="#64748b" stroke-width="2.5" marker-end="url(#brArrow)" />

        <rect x="245" y="20" width="192" height="94" rx="14" fill="#ffffff" stroke="#d97706" stroke-width="2" />
        <rect x="245" y="20" width="192" height="28" rx="12" fill="#d97706" />
        <rect x="245" y="36" width="192" height="12" fill="#d97706" />
        <text x="341" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">3. الملاك والأقسام</text>
        <text x="341" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">ربط الشركاء (سقف 100%)</text>
        <text x="341" y="90" text-anchor="middle" fill="#475569" font-size="11.5">+ ربط الأقسام الفرعية (طبقة 3)</text>

        <line x1="245" y1="67" x2="212" y2="67" stroke="#64748b" stroke-width="2.5" marker-end="url(#brArrow)" />

        <rect x="20" y="20" width="188" height="94" rx="14" fill="#ffffff" stroke="#4f46e5" stroke-width="2" />
        <rect x="20" y="20" width="188" height="28" rx="12" fill="#4f46e5" />
        <rect x="20" y="36" width="188" height="12" fill="#4f46e5" />
        <text x="114" y="38" text-anchor="middle" fill="#ffffff" font-size="13" font-weight="800">4. تسكين الموظفين</text>
        <text x="114" y="69" text-anchor="middle" fill="#0f172a" font-size="12" font-weight="700">منشأة + فرع + 3 طبقات</text>
        <text x="114" y="90" text-anchor="middle" fill="#475569" font-size="11.5">تطبيق العزل التلقائي فورًا</text>

        {{-- Scoping summary boxes --}}
        <rect x="615" y="146" width="285" height="106" rx="12" fill="#eff6ff" stroke="#93c5fd" stroke-width="1.8" />
        <text x="757" y="172" text-anchor="middle" fill="#1e3a8a" font-size="13" font-weight="800">👑 السوبر أدمن</text>
        <text x="757" y="198" text-anchor="middle" fill="#1e40af" font-size="12">يرى جميع المنشآت والفروع</text>
        <text x="757" y="220" text-anchor="middle" fill="#475569" font-size="11.5">ويدير الطبقتين الأولى والثانية للأقسام</text>

        <rect x="318" y="146" width="284" height="106" rx="12" fill="#fffbeb" stroke="#fcd34d" stroke-width="1.8" />
        <text x="460" y="172" text-anchor="middle" fill="#92400e" font-size="13" font-weight="800">💼 المالك (الشريك)</text>
        <text x="460" y="198" text-anchor="middle" fill="#92400e" font-size="12">منشآته المملوكة (بتخطي كامل)</text>
        <text x="460" y="220" text-anchor="middle" fill="#78350f" font-size="11.5">+ منشآت قسمه الفرعي النشط (بصلاحيات دوره)</text>

        <rect x="20" y="146" width="285" height="106" rx="12" fill="#ecfdf5" stroke="#6ee7b7" stroke-width="1.8" />
        <text x="162" y="172" text-anchor="middle" fill="#065f46" font-size="13" font-weight="800">👤 الموظف</text>
        <text x="162" y="198" text-anchor="middle" fill="#047857" font-size="12">منشآته المصرح بها فقط</text>
        <text x="162" y="220" text-anchor="middle" fill="#475569" font-size="11.5">بدون فرع محدد = كل فروع منشآته المصرح بها</text>
    </svg>
</div>
