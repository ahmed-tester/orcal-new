{{-- مخطط SVG رأسي (من أعلى لأسفل): دورة اعتماد سندات صندوق المخالفات --}}
@php
    $steps = [
        [
            'num' => '1',
            'y' => 20,
            'color' => '#881337',
            'title' => 'إرسال طلب الاعتماد (بلا سند أو أثر مالي)',
            'line1' => 'المقدم بصلاحية create_violation_transaction يجهز القبض أو الصرف',
            'line2' => 'تُحفظ لقطة الطلب وتوزيع المخالفات وإثبات القبض النقدي إن وُجد دون تعديل الرصيد',
        ],
        [
            'num' => '2',
            'y' => 130,
            'color' => '#d97706',
            'title' => 'مراجعة مسؤول صندوق المخالفات (المرحلة الأولى)',
            'line1' => 'صلاحية مستقلة approve_violation_transaction وتغطية الشركة عبر قسمه والأقسام التابعة',
            'line2' => 'يُستبعد مقدم الطلب تلقائيًا • يمكن الموافقة أو الإرجاع للتعديل أو الرفض بسبب إلزامي',
        ],
        [
            'num' => '3',
            'y' => 240,
            'color' => '#0369a1',
            'title' => 'اعتماد مدير المستوى الأول النشط (المرحلة الثانية)',
            'line1' => 'مدير الإدارة العامة المحلول من هيكل المراجع الفعلي بحكم موقعه دون صلاحية مالية مستقلة',
            'line2' => 'عند تغيّر المسار يُوقف القرار وتُتاح إعادة التوجيه • وعند تطابق المراجع مع المدير يلزم قراران منفصلان',
        ],
        [
            'num' => '4',
            'y' => 350,
            'color' => '#059669',
            'title' => 'التنفيذ الذري وإصدار السند (معاملة واحدة)',
            'line1' => 'قفل الطلب ثم الشركة ثم المخالفات • إعادة فحص المتبقي واللقطة والرصيد (≥ 0.00)',
            'line2' => 'إصدار سند واحد (VT-...) وتحديث رصيد صندوق الشركة وتسوية المخالفات معًا أو تراجع كامل',
        ],
    ];
    $cardHeight = 84;
    $cardX = 40;
    $cardWidth = 680;
    $centerX = $cardX + ($cardWidth / 2);
@endphp

<div class="orcal-svg-chart-shell" dir="rtl" style="margin: 18px 0 22px; padding: 18px; border-radius: 16px; border: 1px solid #cbd5e1; background: #ffffff; box-shadow: 0 6px 20px -8px rgba(15, 23, 42, 0.12); overflow-x: auto;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px dashed #cbd5e1;">
        <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">🛡️ المخطط التوضيحي لدورة اعتماد سندات صندوق المخالفات</div>
            <div style="font-size: 12.5px; color: #64748b;">مسار الاعتماد الثنائي المستقل من التقديم وحتى الإصدار الذري للسند في شاشة طلبات الاعتماد المالي</div>
        </div>
        <span style="display: inline-flex; align-items: center; padding: 4px 12px; border-radius: 9999px; background: #fffbeb; color: #b45309; border: 1px solid #fde68a; font-size: 12px; font-weight: 800;">
            اعتماد ثنائي مستقل
        </span>
    </div>

    <svg class="orcal-diagram-svg" viewBox="0 0 760 620" width="100%" style="max-width: 760px; width: 100%; height: auto; margin-inline: auto; display: block; font-family: 'Tajawal', sans-serif;" role="img" aria-label="المخطط التوضيحي لدورة اعتماد سندات صندوق المخالفات" direction="rtl">
        <defs>
            <marker id="vioFundArrowDown" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto">
                <path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" />
            </marker>
        </defs>
        <rect x="0" y="0" width="760" height="620" rx="14" fill="#f8fafc" />

        @foreach($steps as $idx => $step)
            @php
                $y = $step['y'];
            @endphp
            <rect x="{{ $cardX }}" y="{{ $y }}" width="{{ $cardWidth }}" height="{{ $cardHeight }}" rx="14" fill="#ffffff" stroke="{{ $step['color'] }}" stroke-width="2" />
            <rect x="{{ $cardX }}" y="{{ $y }}" width="{{ $cardWidth }}" height="28" rx="12" fill="{{ $step['color'] }}" />
            <rect x="{{ $cardX }}" y="{{ $y + 16 }}" width="{{ $cardWidth }}" height="12" fill="{{ $step['color'] }}" />
            <text x="{{ $centerX }}" y="{{ $y + 19 }}" text-anchor="middle" direction="rtl" fill="#ffffff" font-size="13" font-weight="800">{{ $step['num'] }}. {{ $step['title'] }}</text>
            <text x="{{ $centerX }}" y="{{ $y + 49 }}" text-anchor="middle" direction="rtl" fill="#0f172a" font-size="12" font-weight="700">{{ $step['line1'] }}</text>
            <text x="{{ $centerX }}" y="{{ $y + 70 }}" text-anchor="middle" direction="rtl" fill="#475569" font-size="11.5">{{ $step['line2'] }}</text>

            @if($idx < count($steps) - 1)
                @php
                    $nextY = $steps[$idx + 1]['y'];
                    $lineY1 = $y + $cardHeight;
                    $lineY2 = $nextY - 4;
                @endphp
                <line x1="{{ $centerX }}" y1="{{ $lineY1 }}" x2="{{ $centerX }}" y2="{{ $lineY2 }}" stroke="#64748b" stroke-width="2.5" marker-end="url(#vioFundArrowDown)" />
            @endif
        @endforeach

        {{-- شريط الاستقلالية وفصل الأدوار --}}
        <rect x="24" y="458" width="712" height="66" rx="12" fill="#eff6ff" stroke="#93c5fd" stroke-width="2" />
        <text x="380" y="483" text-anchor="middle" direction="rtl" fill="#1e3a8a" font-size="13" font-weight="800">🔒 استقلالية الصندوق وفصل الأدوار</text>
        <text x="380" y="507" text-anchor="middle" direction="rtl" fill="#1e40af" font-size="11.5" font-weight="600">الصندوق مستقل تمامًا عن خزنة الشركة العامة • لا تكفي صلاحية الخزنة لمراجعته • ويبقى إثبات القبض النقدي محفوظًا حتى مع الإرجاع أو الرفض</text>

        {{-- شريط حماية السندات المنفذة --}}
        <rect x="24" y="536" width="712" height="66" rx="12" fill="#fef2f2" stroke="#fca5a5" stroke-width="2" />
        <text x="380" y="561" text-anchor="middle" direction="rtl" fill="#991b1b" font-size="13" font-weight="800">⛔ حظر الإنشاء والتعديل المالي المباشر</text>
        <text x="380" y="585" text-anchor="middle" direction="rtl" fill="#7f1d1d" font-size="11.5" font-weight="600">يُمنع إنشاء السند خارج مسار الاعتماد (بما فيه أدوات AI) • وبعد التنفيذ يُسمح بتصحيح الوصف فقط مع توثيق التعديل دون إعادة حساب الأرصدة</text>
    </svg>
</div>
