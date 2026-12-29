# خطة الحذف النهائي الشامل لمسيرات الرواتب والتحصيل وعكس أثرها المالي (للسوبر أدمن النشط فقط)

## 1. موجز المهمة (Task Brief)

- **الحاجة:** يمنع النظام افتراضيًا حذف أي مسير راتب (`payroll`) أو مسير تحصيل (`collection`) ارتبط بحركات مالية (سندات قبض، توريدات، دفعات صرف، خصومات راتب، أو طلبات اعتماد مالية) حمايةً للدفاتر والتدقيق. لكن عند وقوع **خطأ إدخال جسيم** (مثل تحصيل أو صرف مسجّل على موظف أو شهر أو منشأة خاطئة حتى بعد عكسه أو توريده)، يحتاج **السوبر أدمن النشط** إلى مسار استثنائي محكم يعكس الأثر المالي تلقائيًا وفق الترتيب المحاسبي الصحيح بعد معاينة كاملة وبصمة تحقق وسبب إلزامي، تمامًا كما هو معتمد في حذف معاملات الخدمات (`ServiceTransactionDeletionService`).
- **الهدف:** بناء منظومة حذف نهائي ذرية وآمنة لمسيرات **التحصيل والرواتب معًا** (`collection` و`payroll`) — فرديًا وجماعيًا — مقتصرة حصريًا على **السوبر أدمن النشط** (`deletePermanently`) دون صلاحية Spatie جديدة، مع معاينة كاملة قبل التنفيذ، وفحص الموانع الحرجة ورصيد الخزنة، وحفظ جميع المستندات المالية المعكوسة والملغاة وإثباتاتها وأرقامها وسجل التدقيق الدائم.
- **النطاق:**
  - مسيرات التحصيل (`collection`) ومسيرات صرف الرواتب (`payroll`) من صفحة التعديل (`EditPayrollRecord`) وجدول السجلات (`PayrollRecordsTable` فردي وجماعي).
  - خدمة التحليل والمعاينة (`PayrollRecordDeletionAnalyzer`) وخدمة التنفيذ الذرية (`PayrollRecordDeletionService`) وإجراءات الواجهة (`PayrollRecordDeletionActions`) وقالب المعاينة (`resources/views/filament/payroll-records/deletion-preview.blade.php` داخل نافذة مركزية فقط — لا Slide-over).
  - **Migration إضافية واحدة فقط** لتحويل `payroll_payments.payroll_record_id` (حاليًا `cascadeOnDelete`) و`financial_approval_request_items.payroll_record_id` (حاليًا `restrictOnDelete`) إلى `nullable()->restrictOnDelete()` حتى لا تفشل قاعدة البيانات عند الحذف ولا تُحذف دفعات الصرف التاريخية تلقائيًا.
  - سياسة التفويض (`PayrollRecordPolicy::deletePermanently` مع الاستثناء القائم في `AppServiceProvider`)، وحماية الـ Observers و`FinancialReceipt` و`PayrollCollectionReceiptConnector`، وحجز أرقام المسير المحذوفة.
  - هذه الخطة **مستقلة ومكمّلة** للخطة الأولى ([خطة حذف التحويل البنكي المرفوض فقط](PAYROLL_COLLECTION_REJECTED_TRANSFER_DELETION_PLAN_AR.md))؛ ويمكن تنفيذ الخطة الأولى قبلها بلا تعارض، وتتقاسمان آلية حجز `record_number` وأرشفة `FinancialReceipt` بـ `source_id = 0`.
- **النتيجة المتوقعة:** يستطيع السوبر أدمن النشط فقط معاينة كل الآثار المالية لمسير أو مجموعة مسيرات، والتحقق من خلوها من الموانع وكفاية رصيد الخزنة، ثم تنفيذ العكس الذري والحذف النهائي مع توثيق كامل في `unified_audit_logs` وعدم فقدان أي سند مالي أو مرفق إثبات أو إعادة استخدام رقم مسير/سند/دفعة.
- **القيود المهمة:**
  - **لا صلاحيات Spatie جديدة** — يقتصر الإجراء على السوبر أدمن النشط فقط بفحص مباشر لقاعدة البيانات (`status === 'active' && isSuperAdmin()`).
  - **لا حذف لأي مستند مالي من قاعدة البيانات:** تبقى `financial_receipts` (ملغاة/معكوسة ومؤرشفة بـ `source_id = 0`) و`payroll_payments` (معكوسة ومؤرشفة بـ `payroll_record_id = null`) و`financial_approval_request_items` (مؤرشفة بـ `payroll_record_id = null`) و`cash_handovers` و`treasury_transactions` محفوظة بالكامل لأغراض التدقيق المالي.
  - **لا حذف لمرفقات الإثبات المالية من التخزين** (`FinancialReceipt.proof_path` و`FinancialApprovalRequestItem.proof_path` و`PayrollPayment.metadata.proof_path`)؛ تُحفظ مساراتها في `unified_audit_logs.payload['preserved_financial_proofs']`.
  - **لا تعديل لأي Migration سابقة منشورة**؛ تُنشأ Migration جديدة فقط.
  - **لا مساس بمعاملات الخدمات أو الفواتير أو الأقساط أو بيانات الإنتاج التاريخية.**
  - على المنفّذ مراجعة الكود الحالي قبل التنفيذ وعرض أي اعتراض أو تحسين قبل البدء؛ **اعتماد الخطة منفصل عن اعتماد التنفيذ، ولا يُسمح بتوسيع النطاق دون موافقة صريحة.**

> **تحديث 2026-12-29:** راجع Codex مقترح Gemini على `8273fd4` وأدرج الملاحظات بتوجيه المستخدم. ظهرت أثناء التحديث تغييرات محلية للخطة الأولى. يلزم تثبيت نسختها قبل الدمج. هذه مراجعة تصميم فقط، والتنفيذ والنشر غير معتمدين بهذه الوثيقة.

---

## 2. مطابقة البنية الحالية والقيود الحرجة في قاعدة البيانات (على `8273fd4`)

| الجدول / المكون | الحالة الحالية في الكود وقاعدة البيانات | الأثر المطلوب معالجته في هذه الخطة |
| --- | --- | --- |
| `payroll_records` | لا يستخدم `SoftDeletes`؛ فهرس فريد `(company_id, employee_id, payroll_month, operation_type)` ورقم فريد `record_number`. | الحذف نهائي (`Hard Delete`) داخل `DB::transaction` مع تسجيل `unified_audit_logs` وحجز `record_number` عبر `reservedCodes` (بكاش على مستوى الطلب). |
| `financial_approval_request_items.payroll_record_id` | في `2026_11_25_170000_create_financial_approval_tables.php:60` معرّف كـ **`restrictOnDelete()`** (غير قابل لـ `null`). | **مانع قاعدة بيانات حتمي على MySQL** لأي مسير راتب دخل طلب اعتماد سابق (حتى بعد الاعتماد أو الرفض). يلزم Migration إضافية لجعله `nullable()->restrictOnDelete()` مع حفظ بيانات المسير المحذوف داخل `snapshot['deleted_payroll_record']`. |
| `payroll_payments.payroll_record_id` | في `2026_09_24_150000_create_finance_stage_three_tables.php:58` معرّف كـ **`cascadeOnDelete()`** (غير قابل لـ `null`). | الحذف المباشر لـ `PayrollRecord` سيحذف صفوف `payroll_payments` تلقائيًا في MySQL ويمحو أثر الدفعات المعكوسة وأرقام `payment_number`! يلزم في نفس الـ Migration تحويله إلى `nullable()->restrictOnDelete()`، ومنع `PayrollRecordObserver::deleting()` من تنفيذ `$record->payments()->delete()` أثناء الحذف الموثّق، وتجميد الدفعات المؤرشفة في `PayrollPaymentObserver`. |
| `financial_receipts` | ربط polymorphic بـ `(source_type = 'payroll_collection', source_id)` غير قابل لـ `null` وبدون Foreign Key. | لا تُحذف صفوفه؛ تُعكس المؤكدة وتُلغى المعلّقة، ثم تُؤرشف بتعيين `source_id = 0` وحفظ `metadata['deleted_source']`، مع حماية `FinancialReceipt::updating()` و`PayrollCollectionReceiptConnector::find()/findLocked()`. |
| `cash_handovers` و`cash_handover_items` | ترتبط بسندات القبض النقدية وقد تجمع إيصالات **أكثر من مسير تحصيل** في وصل واحد. | **منع التحديد الجزئي للوصل المشترك:** إذا ضمّ وصل `submitted` أو `confirmed` سندات لمسيرات خارج دفعة الحذف → **مانع صلب (`shared_handover`)**. إن كان حصريًا للدفعة: يُلغى `submitted` ويُعكس `confirmed` (مع فحص `UnifiedSuspenseAmount` ورصيد الخزنة). |
| `PayrollDeductionSettlementService` | ربط ثنائي في `metadata` بين مسير التحصيل (`salary_deduction_allocations`) ومسير الراتب (`linked_collection_deductions`). | فك الحجز لـ `reserved`، وعكس `confirmed` عبر `PayrollDeductionSettlementService::reverse()` ومزامنة السجل المقابل الباقي، مع حجب الحذف إذا كان السجل المقابل داخل طلب اعتماد نشط (`pending_treasury` / `pending_manager`). |
| `installment_payments.payroll_record_id` | في `2026_09_24_150000_create_finance_stage_three_tables.php:154` (`nullable()->nullOnDelete()`). الخصم الجديد معطّل في `InstallmentPayment::booted()`، لكن قد توجد صفوف تاريخية. | **مانع صلب (`linked_installment_payments`)** لأي مسير مرتبط بصفوف قائمة في `installment_payments` حتى لا تتشوّه جداول الأقساط التاريخية صمتًا. |
| `SaudiCompensationGrantService` | مخصصات `metadata['compensation_allocations']` على مسير الراتب. | عكسها عبر `SaudiCompensationGrantService::reverseAllocationsForRecord($locked, $reason)` (لا يعيد إحياء الدورات المنتهية). |
| `AppServiceProvider` و`PayrollRecordPolicy` | `AppServiceProvider:233` يستثني أصلًا صلاحية `'deletePermanently'` من `Gate::before`. | إضافة `before()` استثناءً لـ `deletePermanently` + دالة `deletePermanently()` في `PayrollRecordPolicy` تفحص السوبر أدمن النشط من قاعدة البيانات مباشرةً (مطابق 100% لـ `ServiceTransactionPolicy`). |

---

## 3. الموانع الصلبة في المعاينة والتنفيذ (Hard Blockers)

يعرض `PayrollRecordDeletionAnalyzer::analyze()` كل الموانع بوضوح في نافذة المعاينة ويعطّل زر التنفيذ (ويُعيد التحقق منها تحت الأقفال داخل `execute()`):

| المانع (`code`) | السبب | ماذا يفعل السوبر أدمن قبل الحذف؟ |
| --- | --- | --- |
| `active_approval_request` | المسير (أو المسير المقابل له في خصم راتب مرتبط) مدرج في طلب اعتماد مالي نشط (`pending_treasury` أو `pending_manager`). | رفض أو إرجاع أو إلغاء طلب الاعتماد النشط أولًا. |
| `shared_handover` | وصل توريد `submitted` أو `confirmed` يشمل سندات لمسيرات أخرى خارج الدفعة المحددة للحذف. | تحديد كل المسيرات المشتركة في نفس الوصل معًا أو عكس/إلغاء الوصل يدويًا أولًا. |
| `allocated_suspense_amount` | وصل التوريد المرتبط أنشأ فائضًا في `unified_suspense_amounts` جرى تخصيصه بالفعل لمعاملة أخرى. | فك تخصيص الفائض المعلّق أولًا. |
| `linked_installment_payments` | وجود صفوف تاريخية في `installment_payments` مرتبطة بـ `payroll_record_id`. | منع الحذف حفاظًا على أرصدة السلف والأقساط. |
| `insufficient_treasury_balance` | صافي الحركات العكسية الصادرة للشركة (عكس التوريدات المؤكدة + السندات البنكية المؤكدة بعد احتساب الوارد من عكس `PayrollPayment`) يجعل رصيد الخزنة سالبًا. | توفير رصيد كافٍ في خزنة المنشأة قبل تنفيذ العكس والحذف. |
| `paid_amount_mismatch` | عدم تطابق `paid_amount` المخزّن مع صافي السندات/الخصومات/الدفعات المؤكدة (حماية ضد سجلات تالفة أو متضاربة). | مراجعة ومطابقة السجل قبل السماح بعكسه وحذفه تلقائيًا. |
| `invalid_branch_or_company_integrity` | وجود سند قبض أو دفعة أو بند اعتماد تابع لشركة مخالفة لشركة المسير أو بفرع تالف/غير تابع للشركة. | منع الحذف التلقائي لحين فحص تضارب البيانات. |
| `legacy_unsupported_state` | سجل غير مُدار عليه أي أثر مالي، ولو وجدت دفعات تقليدية، أو تعذر إثبات خلوه من الأثر. | منع الحذف النهائي في هذه المرحلة. يُراجع عكس الدفعات القديمة بشكل مستقل. |
| `unresolved_payroll_transfer` | تحويل صرف قديم معلّق في `pending_bank_transfers` أو طلب في `disbursement_requests` بلا نتيجة موثقة. | منع الحذف حتى المطابقة. اربط المنفّذ بدفعته ومفتاحه، واحفظ الملغى الموثق. لا تُلغِ تحويل صرف كأنه سند قبض. |
| `invalid_treasury_transaction` | حركة أصلية مطلوبة مفقودة أو متضاربة، أو عكس سابق غير مطابق أو مكرر. | إيقاف الدفعة كلها حتى مطابقة دفتر الخزنة وفق 3.1. |
| `invalid_deduction_link` | خصم نشط بلا طرف مقابل أو ببيانات متضاربة. | مراجعة الربط قبل أي فك أو عكس. |
| `refunded_or_allocated_receipt` | سند داخل توريد مطلوب عكسه عليه استرداد، أو سند من فائض مخصص يمنع عكسه. | احترام قيود خدمات العكس وعرض السند والسبب في المعاينة. |

### 3.1 مطابقة دفتر الخزنة والخصومات

- افحص الحركة الأصلية لكل دفعة صرف وكل تحويل قبض مؤكد وكل توريد مؤكد، وكذلك الأصول والعكوس السابقة للمستندات المعكوسة. طابق الشركة والمبلغ بالهللات والاتجاه ونوع المصدر وهويته بمفاتيح الربط الفعلية، ومنها رقم المسير و`request_key` للصرف. ارفض تكرار الأصل بين مستندين مستقلين أو وجود عكس بلا أصل أو اختلاف حالة المستند عن حركاته. لا تعتمد على `reversed_at` وحده.
- احسب كل وصل مرة واحدة مهما تعددت بنوده. الخارج لعكسه يساوي `total_confirmed_amount + metadata.extra_amount` بعد مطابقة البنود والفائض. ارفض مرجع فائض مفقودًا أو متضاربًا. لا تخصم قيمة السند النقدي مرة ثانية، ولا تفترض حركة لسند نقدي لم يورّد. لا أثر لخصم الراتب على الخزنة. اعرض الرصيد قبل التنفيذ والوارد والصادر والرصيد المتوقع لكل شركة دون مقاصة بين الشركات.
- طابق `salary_deduction_allocations` مع `linked_collection_deductions` في الاتجاهين حسب معرّف التخصيص ومفتاح الطلب والمسيرين والشركة والموظف والمبلغ والحالة. نفّذ كل تخصيص مرة واحدة ولو حُدد الطرفان. احفظ مرجع الطرف المحذوف في تاريخ الطرف الباقي، ولا تعكس تخصيصًا منتهيًا مرة أخرى.
- طابق `paid_amount` للراتب مع الدفعات غير المعكوسة فقط، وللتحصيل مع صافي المقبوض والخصم المؤكد وفق `PayrollRecordFinancialService`. اعرض تغيّر المستحق والمتبقي لكل مسير باقٍ. العكس قيد داخلي ولا يثبت استرجاع أموال من البنك أو الموظف.

---

## 4. ترتيب الأقفال والتنفيذ الذري داخل `DB::transaction`

### 4.1 التحقق المسبق وبصمة المعاينة (`expectedFingerprint`)
1. التحقق الحي من `Gate::forUser($user)->authorize('deletePermanently', PayrollRecord::class)` (سوبر أدمن نشط).
2. إلزامية `reason` غير فارغ بعد `trim`، وإلزامية `expectedFingerprint` غير فارغ (يرفض `null` أو الفارغ عبر `ValidationException`).
3. بناء البصمة (`PayrollRecordDeletionAnalyzer::buildFingerprint()`) من:
   - كل `PayrollRecord` محدد وكل `PayrollRecord` مقابل مرتبط بخصم راتب (`id`, `record_number`, `operation_type`, `company_id`, `paid_amount`, `remaining_amount`, `payment_status`, `metadata`, `updated_at`).
   - كل `PayrollPayment` (`id`, `payment_number`, `amount`, `treasury_transaction_id`, `metadata`, `updated_at`).
   - كل `FinancialApprovalRequestItem` (`id`, `request_id`, `status`, `payroll_payment_id`, `updated_at`).
   - كل `FinancialReceipt` (`id`, `receipt_number`, `status`, `payment_method`, `amount`, `branch_id`, `proof_path`, `metadata`, `updated_at`).
   - كل `CashHandover` و`CashHandoverItem` (`id`, `status`, `total_requested_amount`, `total_confirmed_amount`, `updated_at`).
   - كل `UnifiedSuspenseAmount` المرتبط.
   - هوية الدفعة المحددة منفصلة عن السجلات المرتبطة، وبيانات الموظف والشهر والصافي، ورؤوس الاعتمادات وحالاتها وإصداراتها، وربط البنود ومبالغها وإثباتاتها، ومبالغ كل بند توريد ومعرّف سنده والفائض والاستردادات، والحركات الأصلية والعكسية وبيانات المطابقة في 3.1 والأرصدة المعروضة. رتّب المفاتيح والمعرّفات وثبّت دقة المبالغ. ارفض أي سجل ناقص أو تغيير في التحديد حتى لو ظل مجموع الدفعة ثابتًا.

### 4.2 الأقفال وإعادة التحقق

1. اكتشف التبعيات من قاعدة البيانات دون الاعتماد على معرّفات تابعة من الواجهة. أعد التحقق من المستخدم النشط وصلاحية الحذف داخل المعاملة قبل الكتابة. افصل دائمًا المسيرات المحددة عن المسيرات المقابلة التي تحتاج مزامنة فقط.
2. راجع ترتيب الأقفال مع `FinancialApprovalService` قبل التنفيذ. اعتماد المدير يقفل رأس الطلب قبل الشركات، وإعادة التوجيه تقفل الرأس ثم البنود ثم المسيرات، بينما الإرسال الجديد يقفل المسيرات قبل فحص البنود. اقفل رؤوس الطلبات المعروفة أولًا، وارفض النشط فورًا. لا تنتظر قفل رأس جديد بعد قفل الشركات أو المسيرات.
3. للسجلات المؤهلة اقفل الشركات ثم المسيرات المحددة والمقابلة ثم الدفعات وبنود الاعتمادات التاريخية ثم التوريدات وبنودها وكافة سنداتها والسندات المستقلة ثم الفوائض وحركات الخزنة الأصلية والعكسية. استخدم ترتيب المعرّفات التصاعدي داخل كل مجموعة. افحص ارتباطات الأقساط تحت القفل. راجع توافق الترتيب مع مسارات الإنشاء والعكس والتوريد على MariaDB.
4. أعد اكتشاف العلاقات بقراءات حالية مقفلة. إذا ظهر طلب أو طرف جديد، أو تغيرت المجموعة، أوقف التنفيذ واطلب معاينة جديدة. أعد حساب الموانع والبصمة والرصيد من البيانات المقفلة. عند تعارض أقفال عابر أعد المعاملة كاملة بعدد محاولات محدود مع نفس البصمة وإعادة التفويض، ولا تعد محاولة تجاوز اختلاف البيانات.
5. قبل أول عكس، احفظ في الذاكرة لقطة مستقلة للقيم الأصلية للمسيرات والخصومات والتعويضات والمستندات والإثباتات والأرصدة. استخدمها للتدقيق بعد التنفيذ. حدّث النماذج من القاعدة بعد كل خدمة تغيّر بياناتها قبل تمريرها لخدمة أخرى.

### 4.3 تسلسل العكس المالي والأرشفة والحذف (وارد أولًا ← صادر ثانيًا ← حذف ← أرشفة وتدقيق)
1. **عكس دفعات صرف الرواتب المؤكدة (`INCOMING` للخزنة أولًا):**
   - لكل `PayrollPayment` غير معكوس (`empty($payment->metadata['reversed_at'])`): استدعاء `PayrollDisbursementService::reverse($payment, $reason, $actor, suppressSideEffects: true)` — يزيد رصيد الخزنة أولًا قبل أي حركة عكس صادرة.
2. **معالجة خصومات الراتب المتبادلة (`PayrollDeductionSettlementService`):**
   - استخدام `cancelReserved()` الجديدة لفك أي حجز `reserved` من كلا السجلين (`collection` و`payroll`) ومزامنة السجل المقابل الباقي.
   - عكس أي تخصيص `confirmed` عبر `PayrollDeductionSettlementService::reverse(...)` مرة واحدة لكل تخصيص ومزامنة السجل المقابل الباقي.
3. **عكس مخصصات التعويض للسعوديين:**
   - استدعاء `SaudiCompensationGrantService::reverseAllocationsForRecord($locked, $reason)` لمسيرات الرواتب.
4. **إلغاء/عكس أوصال التوريد الحصرية للدفعة (`OUTGOING` للخزنة):**
   - `SUBMITTED` ← `CashHandoverService::cancel($handover, $actor, $reason)`.
   - `CONFIRMED` ← `CashHandoverService::reverse($handover, $reason, $actor, suppressSideEffects: true)` (بما يشمل الفائض غير المخصص).
5. **إلغاء/عكس سندات القبض (`OUTGOING` للخزنة لغير النقدي):**
   - `PENDING_CONFIRMATION` ← `FinancialReceiptService::cancelPending($receipt, $reason, $actor)`.
   - `CONFIRMED` ← `FinancialReceiptService::reverse($receipt, $reason, $actor, suppressSideEffects: true)`.
   - *(السندات الملغاة أو المعكوسة مسبقًا تُوثّق في ملخص الأرشفة دون عكس مكرر).*
   - قبل فك الارتباط طابق الحركات الناتجة والأرصدة الفعلية مع المعاينة لكل شركة، وتحقق من مزامنة الطرف الباقي وعدم بقاء أي حجز أو أثر نشط على المحذوف. أي فرق أو فشل حفظ أو حذف ولو أعاد `false` يُفشل المعاملة كلها.
6. **تجهيز بيانات السجل المحذوف وأرشفة الصفوف التابعة المرتبطة بـ FK قبل الحذف (مع إبقاء `FinancialReceipt.source_id` حتى يمر الـ Observer!):**
   - **لحماية الـ Observer (نفس قاعدة الخطة 1):** تنفيذ `$locked->delete()` داخل سياق تنفيذ مؤقت موثّق (`PayrollRecordDeletionService::runAuthorizedDeletion($ids, ...)` يُفرَّغ في `finally`) بينما:
     - `payroll_payments` و`financial_approval_request_items` تُفك عن `payroll_record_id` (`null`) وتُحفظ فيها لقطة المسير المحذوف (`metadata['deleted_source']` / `snapshot['deleted_payroll_record']`) عبر `saveQuietly()` قبل `$locked->delete()` (مع منع `PayrollRecordObserver::deleting()` من حذف `payments()` أثناء السياق الموثّق).
     - `financial_receipts` تبقى حاملةً `source_id = $locked->id` أثناء `$locked->delete()` حتى يظل حارس الـ Observer فعّالًا ومستقلًا، ثم **فور نجاح `$locked->delete()` داخل نفس الـ `DB::transaction`** تُؤرشف بـ `source_id = 0` + `metadata['deleted_source'] = [...]` داخل سياق الأرشفة الموثّق (`isAuthorizedReceiptArchivingInProgress`)!
     - يبقى القيدان `nullable()->restrictOnDelete()` لضمان فشل الحذف إذا نُسي صف. لا تستخدم `nullOnDelete()` لهما. جمّد السندات والدفعات وبنود الاعتماد المؤرشفة ضد التعديل والحذف وإعادة الربط، مع فحص القيم الأصلية وحصر الانتقال للأرشيف في سياق داخلي مرتبط بالمعرّف ويُنظّف في `finally`. راجع الكتابات الجماعية التي تتجاوز الأحداث.
7. **تسجيل قيد التدقيق الدائم (`unified_audit_logs`):**
   - لكل مسير محذوف: `OperationsAuditService::recordFor($locked, 'payroll_record_deleted_permanently', ...)` متضمنًا:
     - كامل بيانات المسير (`record_id`, `record_number`, `company_id`, `employee_id`, `employee_name`, `operation_type`, `payroll_month`, `net_amount`, `paid_amount_before`, `reason`).
     - كل السندات المعكوسة والملغاة والمؤرشفة مسبقًا (`receipt_id`, `receipt_number`, `amount`, `original_treasury_id`, `reversal_treasury_id`).
     - كل التوريدات الملغاة والمعكوسة (`handover_id`, `handover_number`, `treasury_ids`).
     - كل دفعات الصرف المعكوسة والمؤرشفة (`payment_id`, `payment_number`, `amount`, `treasury_ids`).
     - كل خصومات الراتب المفكوكة/المعكوسة، وبنود طلبات الاعتماد المؤرشفة.
     - `preserved_financial_proofs` بجميع مسارات `proof_path` المحفوظة دون حذف.
     - لقطة ما قبل العكس بما فيها `compensation_allocations` وإثباتات `PayrollPayment.metadata.proof_path`، والنتيجة بعد العكس وأرصدة الشركات ومعرّف موحّد للدفعة. لا تُعد كتابة إجمالي الطلب التاريخي أو بنود الموظفين الآخرين.
8. **في `DB::afterCommit()` فقط:**
   - تحديث كاش `PayrollRecord::deletedRecordNumbersForCompany()` بـ `record_number` المحذوف حتى لا يتلوث الكاش عند أي Rollback.
   - عند التوليد لا يكفي `afterCommit` وحده. افحص الرقم المرشح مقابل قيود التدقيق بنوعيها بقراءة حالية داخل المعاملة ولو كان الكاش محمّلًا، بما يشمل الحذف السابق في المعاملة نفسها. نسّق التوليد والحذف بقفل الشركة قبل التوليد وحتى الإدراج مع مراجعة ترتيب الأقفال في مسارات الإنشاء. لا تُسرّب نتائج معاملة متراجعة لكاش الطلب.
   - مسح كاش لوحة الأداء المالي للشركات المتأثرة (`PerformanceDashboardCacheService` إن وُجد).

---

## 5. خريطة الملفات والتغييرات المقترحة

| الملف | المسؤولية والتغيير |
| --- | --- |
| `database/migrations/2026_12_29_170000_make_payroll_record_fk_nullable_on_payments_and_approval_items.php` *(جديد)* | تحويل `payroll_payments.payroll_record_id` من `cascadeOnDelete` إلى `nullable()->restrictOnDelete()`، وتحويل `financial_approval_request_items.payroll_record_id` من `restrictOnDelete` إلى `nullable()->restrictOnDelete()` (بفحص آمن للقيود القائمة دون مساس بأي بيانات). |
| `app/Services/Payroll/PayrollRecordDeletionAnalyzer.php` *(جديد)* | محرك المعاينة والتحليل (قراءة فقط): تحميل كل التوابع بدفعات مجمّعة بلا `N+1`، كشف الموانع الصلبة، حساب الأثر الصافي على الخزنة لكل شركة، وبناء `fingerprint`. |
| `app/Services/Payroll/PayrollRecordDeletionService.php` *(جديد)* | `preview(array $recordIds, ?User $user)` و`execute(array $recordIds, string $reason, ?User $user, string $expectedFingerprint)`، الأقفال بالترتيب الموحّد، العكس الذري، الأرشفة، التدقيق، وسياقات الحماية المؤقتة (`finally`). |
| `app/Filament/Components/PayrollRecordDeletionActions.php` *(جديد)* | إجراءا `makeSingleAction(bool $redirectToIndex = false)` و`makeBulkAction()` للسوبر أدمن النشط فقط، بنافذة معاينة **مركزية** (ممنوع Slide-over)، حقل سبب إلزامي، إقرار، وبصمة مخفية. |
| `resources/views/filament/payroll-records/deletion-preview.blade.php` *(جديد)* | عرض بطاقات الأثر (المسيرات، السندات، التوريدات، دفعات الصرف، الخصومات، صافي أثر الخزنة لكل شركة، الموانع الصلبة إن وُجدت). |
| `app/Policies/PayrollRecordPolicy.php` | استثناء `'deletePermanently'` في `before()` وإضافة `deletePermanently()` بفحص `User::query()->find($user->getKey())` للتحقق من `status === 'active' && isSuperAdmin()`. |
| `app/Models/Payroll/PayrollRecord.php` | تضمين `'payroll_record_deleted_permanently'` إلى جانب `'payroll_collection_record_deleted'` في `deletedRecordNumbersForCompany()` مع الكاش على مستوى الطلب. |
| `app/Models/FinancialReceipt.php` و`app/Observers/PayrollPaymentObserver.php` | تجميد السندات المؤرشفة (`source_id = 0`) والدفعات المؤرشفة (`payroll_record_id = null`) ضد التعديل أو الحذف، وتوفير دوال قراءة المصدر التاريخي. |
| `app/Models/Payroll/FinancialApprovalRequestItem.php` | حماية البند المؤرشف وقراءة لقطة المسير المحذوف دون تعديل تاريخ الطلب. |
| `app/Observers/PayrollRecordObserver.php` | دمج سياق `PayrollRecordDeletionService::isAuthorizedDeletionInProgress()` وتخطي `$record->payments()->delete()` والمنطق التقليدي أثناء الحذف النهائي الموثّق وفحص حجز الرقم عند الإنشاء. |
| `app/Services/Payroll/PayrollDisbursementService.php` | إضافة معامل اختياري `bool $suppressSideEffects = false` في نهاية توقيع `reverse()` (متوافق خلفيًا 100%) لمنع تشتت الإشعارات أثناء الحذف الجماعي. |
| `app/Services/Payroll/PayrollDeductionSettlementService.php` | إضافة `cancelReserved()` للحجز فقط، وتطبيق مطابقة الطرفين في مسار الحذف قبل الفك أو العكس، وتدقيق الطرفين ومزامنتهما. |
| `app/Filament/Resources/PayrollRecords/Pages/EditPayrollRecord.php` و`PayrollRecordsTable.php` | إظهار إجراء «حذف نهائي وعكس الأثر المالي» للسوبر أدمن النشط فقط بجوار الإجراءات القائمة (دون تغيير زر الحذف العادي في الخطة 1). |
| مراجعة مستدعي `payrollRecord` على `PayrollPayment` و`FinancialApprovalRequestItem` | ضمان التعامل الآمن مع `payroll_record_id = null` عند عرض طلبات الاعتماد التاريخية أو تقارير الدفعات (باستخدام `employee_name_snapshot` و`snapshot['deleted_payroll_record']`). |
| `lang/ar/finance.php` و`lang/en/finance.php` و`lang/ar/financial.php` و`lang/en/financial.php` | مفاتيح النصوص والترجمات المتطابقة للواجهة والموانع ورسائل الخطأ والنجاح (دون أي نصوص عربية صلبة في PHP أو Blade). |
| `tests/Feature/PayrollRecordPermanentDeletionTest.php` *(جديد)* | اختبارات شاملة لكل السيناريوهات في القسم 6. |
| `docs/modules/FINANCIAL_WORKFLOW.md` و`docs/PAYROLL_SHEET_GUIDE.md` و`docs/CHANGELOG.md` و`docs/INDEX.md` | تحديث الأدلة وسجل التغييرات بعد التنفيذ والتحقق الفعلي. |

---

## 6. معايير القبول وخطة التحقق

### 6.1 سيناريوهات الاختبار (`tests/Feature/PayrollRecordPermanentDeletionTest.php`)
1. **تفويض صارم (`deletePermanently`):**
   - ينجح للسوبر أدمن النشط فقط؛ يُرفض للسوبر أدمن غير النشط، وللمالك، ولمشرف الطبقة الثالثة، وللموظف الذي يملك `delete_payroll_record` + `reverse_financial_transaction`.
2. **حذف نهائي لمسير تحصيل (`collection`) بكافة حالاته:**
   - سجل عليه سند نقدي مؤكد معكوس مسبقًا (`reversed`) أو تحويل بنكي مؤكد معكوس مسبقًا → يُحذف السجل وتُؤرشف السندات بـ `source_id = 0` + `metadata['deleted_source']` دون عكس مكرر في الخزنة.
   - سجل عليه سند نقدي مؤكد + وصل توريد حصري مؤكد → يعكس التوريد (`OUTGOING`) ويعكس السند ويؤرشفه ويحذف المسير، ويرجع رصيد الخزنة كما كان بالضبط.
   - سجل عليه تحويل بنكي مؤكد → يعكس السند (`OUTGOING`) ويحفظ `proof_path` دون حذف الملف من التخزين ويحذف المسير.
   - سجل عليه تحويل بنكي معلّق → يُلغيه (`cancelled`) دون أثر خزنة ويحذف المسير.
3. **حذف نهائي لمسير صرف راتب (`payroll`) بكافة حالاته:**
   - مسير راتب تم صرفه عبر طلب اعتماد مالي مغلق (`PayrollPayment` + `FinancialApprovalRequestItem`) → يعكس دفعة الصرف (`INCOMING` للخزنة)، ويؤرشف `PayrollPayment` و`FinancialApprovalRequestItem` بـ `payroll_record_id = null` مع حفظ اللقطة، ويحذف `PayrollRecord` دون كسر شاشة عرض طلب الاعتماد التاريخي.
   - مسير راتب عليه خصم تحصيل مؤكد أو محجوز → يعكس/يفك الخصم ويعيد مزامنة مسير التحصيل المقابل الباقي بدقة (أو يحذف الاثنين معًا إن اختيرا في نفس الدفعة).
   - مسير راتب عليه مخصصات تعويض سعوديين → يعكسها عبر `SaudiCompensationGrantService`.
4. **الموانع الصلبة وبصمة المعاينة:**
   - رفض تلقائي مع مانع واضح في المعاينة والتنفيذ لكل من: طلب اعتماد نشط، وصل توريد مشترك مع مسير خارج الدفعة، فائض معلّق مخصص، `installment_payments` مرتبطة، رصيد خزنة غير كافٍ، عدم تطابق `paid_amount`، وبصمة معاينة مفقودة أو متغيّرة بعد تعديل متزامن.
   - حذف دفعة مكونة من مسير راتب مصروف (+2000 للخزنة) ومسير تحصيل مورّد (-2000 من الخزنة) على رصيد خزنة حالي = `0` → ينجح لأن الوارد (`INCOMING`) يُنفّذ قبل الصادر (`OUTGOING`).
5. **عدم إعادة استخدام الأرقام، والـ Rollback، والتزامن:**
   - عدم إعادة استخدام `record_number` أو `receipt_number` أو `payment_number` بعد الحذف.
   - حقن فشل أثناء كتابة `UnifiedAuditLog` أو الأرشفة → تراجع كامل للخزنة والسندات والدفعات والسجل وعدم تلوّث كاش الأرقام المحذوفة.
   - تزامن على MariaDB/MySQL (اتصالان متوازيان) بين الحذف النهائي وبين تسجيل تحصيل/اعتماد جديد.
6. **عزل وعدم تأثير:**
   - التأكد من عدم تأثر مسار الحذف العادي في الخطة 1، ولا معاملات الخدمات، ولا الفواتير، ولا الأقساط.
7. **اختبارات إضافية إلزامية لملاحظات المراجعة**
   - راتب 5,000 وخصم مؤكد 1,000 وصرف 4,000. حذف التحصيل وحده يعيد المتبقي للموظف إلى 1,000 ويُبقي المصروف 4,000 دون تغيير الخزنة. حذف الطرفين يعكس الخصم مرة واحدة ويرد 4,000 فقط. اختبر الحجز وحده والربط الناقص واختلاف المبلغ والحالة.
   - اختبر كل مانع في 3.1 منفردًا، بما في ذلك الأصل المفقود والمكرر والعكس غير المسجل على المستند، وسجل قديم له دفعة، وتحويل صرف قديم معلّق، وطلب منفذ مطابق. تحقق من منع الحالات المتضاربة في المعاينة والتنفيذ دون كتابة.
   - وصل مشترك محدد بالكامل بتأكيد جزئي وفائض غير مخصص يُعكس مرة واحدة بمقدار المؤكد والفائض. اختبر الاسترداد والفائض المخصص وشركتين إحداهما عاجزة رغم كفاية المجموع.
   - اختبر تغيّر رأس الطلب أو بند توريد أو حركة أو رصيد بعد المعاينة، وتعطيل السوبر أدمن قبل التنفيذ. شغّل سباقات الإرسال واعتماد المدير وإعادة التوجيه والتحصيل والتوليد المتزامن مع الحذف على MariaDB باتصالين. أثبت عدم بقاء طلب نشط مفصول أو تكرار عكس أو رقم أو نجاح جزئي.
   - حمّل الكاش قبل الحذف ثم أنشئ مسيرًا في المعاملة نفسها، وفي اتصال آخر، وبعد تراجع متعمّد. اختبر رفض قاعدة البيانات حذف الأصل مع بقاء دفعة أو بند مرتبط، ومنع تعديل الأرشيف وحذفه وإعادة ربطه، وبقاء إثبات الدفعة ولقطة التعويضات وظهور طلب مشترك تاريخي بعد حذف مسير واحد.
   - اختبر فشل الحذف بعد فك الارتباط وفشل التدقيق بعد الحذف، وتحقق من عودة كل الروابط والأرصدة وعدم إرسال إشعارات نجاح. اختبر ترقية القيود والتراجع قبل وجود الأرشيف ورفض التراجع بعده.

### 6.2 فحوص ما قبل التسليم والنشر
1. `php -l` و`vendor\bin\pint` على كل ملف PHP معدّل أو جديد.
2. `php artisan view:clear` بعد إضافة قالب Blade الجديد.
3. تشغيل اختبارات `PayrollRecordPermanentDeletionTest` + `PayrollCollectionDeletionTest` + `PayrollFinancialWorkflowTest` + `PayrollApprovalWorkflowTest` + `PayrollCollectionFlowCompletionTest` (مع توضيح نتائج SQLite واختبارات MariaDB).
4. مراجعة مستقلة (Codex) ومعاينة بصرية في المتصفح (بما فيها شاشة عرض طلب الاعتماد التاريخي بعد حذف مسيره).
5. **متطلبات النشر على السيرفر (يدوي بعد اعتمادك):**
   - نسخة احتياطية لقاعدة البيانات قبل تشغيل الـ Migration.
   - تشغيل `php artisan migrate --path=database/migrations/2026_12_29_170000_make_payroll_record_fk_nullable_on_payments_and_approval_items.php`.
   - تشغيل **`php artisan optimize:clear`** (إلزامي لوجود كلاسات جديدة: Services وFilament Components وقالب Blade).

---
### 6.3 سلامة الترحيل والتراجع

- افحص أسماء القيود الفعلية والأنواع والفهارس والصفوف اليتيمة قبل أول تغيير. اختبر الترحيل على نسخة مماثلة لـ MariaDB مع حفظ الفهارس والبيانات، وتحقق من القيدين بعد الترحيل وقبل إتاحة الإجراء. لا تفترض إمكان تراجع تغييرات البنية تلقائيًا.
- في `down()` افحص الجدولين معًا قبل أي تغيير. إذا وُجدت قيمة `NULL` في أي منهما أوقف التراجع برسالة واضحة دون حذف أو اختلاق روابط. عند خلوهما من القيم الفارغة أعد عدم قبولها والقيد الأصلي لكل جدول. بعد الأرشفة يُفضّل إصلاح أمامي مع إبقاء القيود، وأي استعادة من نسخة احتياطية قرار تشغيلي مستقل.


## 7. التكامل مع الخطة الأولى وحدود الاعتماد

1. راجع النسخة النهائية من [خطة حذف التحويل البنكي المرفوض فقط](PAYROLL_COLLECTION_REJECTED_TRANSFER_DELETION_PLAN_AR.md) وتنفيذها المحلي في `PayrollCollectionDeletionService` وحراس الأرشفة وكاش الأرقام. أعد استخدام آلية الحجز وقراءة الأرشيف مع فصل سياقي التفويض. لا تمنح `delete_payroll_record` حق العكس أو الحذف النهائي.
2. يظل الحذف العادي للمسودة والتحويلات المرفوضة المؤهلة وفق الخطة الأولى. يظهر إجراء الحذف النهائي المستقل للسوبر أدمن النشط فقط في صفحة التعديل والجدول فرديًا وجماعيًا، مع تأكيد واضح للأثر على المسيرات الباقية. لا ينتقل الحذف العادي للنهائي تلقائيًا عند الفشل.

> حالة التحقق في 2026-12-29 — مراجعة الكود وتحديث الوثيقة فقط. لم تُنفّذ تغييرات الخطة الثانية أو اختبارات التشغيل أو الترحيل أو النشر. يلزم اعتماد التنفيذ ومراجعة النسخة المنفذة بصورة مستقلة.
