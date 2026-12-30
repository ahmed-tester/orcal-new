# خطة السماح بحذف سجل تحصيل الرواتب المرتبط بتحويل بنكي مرفوض فقط

## 1. موجز المهمة (Task Brief)

- **الحاجة:** بعد رفض تحويل بنكي معلّق على سجل تحصيل رواتب (`PayrollRecord` من نوع `collection`)، يظل السجل مقفلًا ضد الحذف لأن `PayrollRecord::hasFinancialImpact()` تعدّ وجود أي صف في `financial_receipts` — حتى الملغى/المرفوض — مانعًا للحذف. وعند إنشاء سجل تحصيل بالخطأ لموظف أو بمبلغ خاطئ ثم رفض تحويله البنكي، لا يتمكن المخوّل بصلاحية الحذف من إزالته من أي من مسارات الحذف (صفحة التعديل، جدول السجلات، أو الكشف).
- **الهدف:** السماح لأي مستخدم مخوّل بصلاحية حذف مسيرات الرواتب (`delete_payroll_record`) ضمن نطاق منشآته وفروعه بحذف سجل التحصيل المُدار **فقط** عندما تكون جميع سنداته تحويلات بنكية مرفوضة بلا أي أثر مالي فعلي، مع توحيد مسارات الحذف الثلاثة، وأرشفة كاملة في التدقيق المالي، ومنع الصفوف اليتيمة أو النشطة بالخطأ، ومنع إعادة استخدام أرقام المسير والسندات.
- **النطاق:**
  - توحيد مسارات حذف سجل التحصيل الثلاثة عبر خدمة واحدة (`PayrollCollectionDeletionService`):
    1. الحذف الفردي من صفحة التعديل (`EditPayrollRecord`).
    2. الحذف الفردي والجماعي من جدول السجلات (`PayrollRecordsTable`).
    3. الحذف من الكشف نفسه (`PayrollEmployeeRecordService::deleteEmployeeRecord()` عبر `PayrollSheetService::deleteEmployeeRecord()`).
  - حماية `PayrollRecordObserver` و`FinancialReceipt` لمنع تجاوز الخدمة أو تعديل السند المؤرشف.
  - حماية `PayrollCollectionReceiptConnector` عند غياب سجل التحصيل المحذوف.
  - حجز أرقام المسير المحذوفة عند توليد `record_number` في `PayrollRecordObserver` مع تخزين مؤقت على مستوى الطلب لتفادي تكرار الاستعلامات.
  - الترجمة (عربي وإنجليزي) واختبارات Feature والتزامن والتراجع (Rollback) والتوثيق المرافق عند التنفيذ.
- **التغيير المقترح:** إضافة خدمة معزولة (`PayrollCollectionDeletionService`) تنفّذ التفويض على السجل وفرع كل سند، والتقفيل بالترتيب المعتمد، والحذف والأرشفة والتدقيق ذريًا داخل `DB::transaction` واحدة؛ مع الإبقاء على `financial_receipts` المرفوضة كصفوف مؤرشفة غير محذوفة (`source_id = 0` + حفظ كامل بيانات المصدر الأصلي في `metadata['deleted_source']`).
- **النتيجة المتوقعة:** سلوك متطابق وآمن من صفحة التعديل والجدول والكشف لحذف سجل التحصيل المرفوض تحويله البنكي فقط دون أي أثر على الخزنة أو العهدة أو التوريدات أو التدقيق، مع بقاء المنع الصارم لكل الحالات الأخرى وبقاء السجلات القديمة غير المُدارة (`!isManaged()`) على قواعدها دون تداخل.
- **القيود المهمة:**
  - **لا Migration ولا جداول ولا أعمدة ولا صلاحيات جديدة.**
  - **لا حذف لصفوف `financial_receipts`** (التزامًا بقاعدة عدم حذف المستندات المالية ومنع إعادة استخدام `receipt_number` و`request_key`).
  - **لا تعديل لصرف الرواتب (`payroll`) أو الفواتير أو معاملات الخدمات أو الأقساط أو رصيد الخزنة أو البيانات التاريخية.**
  - على المنفّذ مراجعة الكود الحالي قبل التنفيذ وعرض أي ملاحظة أو تحفظ قبل البدء؛ **اعتماد هذه الخطة منفصل عن اعتماد التنفيذ، ولا تمنح الخطة إذنًا بتوسيع النطاق دون موافقة صريحة.**

> **الحالة بتاريخ 2026-12-29 (النسخة المحدّثة بعد مراجعة Codex على الالتزام `8273fd4`):** أُدمجت جميع ملاحظات مراجعة Codex الست (توحيد مسار `PayrollEmployeeRecordService::deleteEmployeeRecord()`، فحص فرع كل سند قبل أرشفته، تحصين حارس `PayrollRecordObserver` و`FinancialReceipt` ضد تغيير `source_id = 0`، توضيح سلوك السجلات القديمة `!isManaged()`، التخزين المؤقت لأرقام المسيرات المحذوفة لكل شركة، واختبارات التزامن والتراجع وإتاحة قراءة المصدر الأصلي تاريخيًا). الخطة بانتظار اعتمادك النهائي لبدء التنفيذ.

---

## 2. مراجعة الوضع الحالي في الكود (على `8273fd4`)

تمت مطابقة الملفات التالية قراءةً فقط:

1. **`app/Models/Payroll/PayrollRecord.php` (`hasFinancialImpact`, `hasActiveApprovalRequest`):**
   - لا يستخدم `SoftDeletes`؛ الحذف من `payroll_records` نهائي (`Hard Delete`).
   - للتحصيل: `hasFinancialImpact()` تعيد `true` بمجرد وجود أي صف في `financialReceipts()` (بما فيها السندات بحالة `cancelled` أو `reversed`) أو وجود `metadata['linked_payroll_deductions']`.
2. **`app/Observers/PayrollRecordObserver.php` (`creating`, `deleting`):**
   - `deleting()` تمنع الحذف إذا كان `$record->hasActiveApprovalRequest() || ($record->isManaged() && $record->hasFinancialImpact())` برمي `ValidationException` (`financial.errors.cannot_delete_with_financial_records`).
   - `creating()` تولّد `record_number` عبر `CodeGeneratorService::generate(...)` من السجلات القائمة فقط دون `reservedCodes`؛ وتقوم بتعيين `company_id` الاحتياطي بعد توليد الرقم بدلًا من قبله.
3. **`app/Services/Payroll/Sheet/PayrollEmployeeRecordService.php` (`deleteEmployeeRecord`):**
   - يمثّل مسار الحذف الثالث (من الكشف عبر `ListPayrollRecords::deleteRecord()` ← `PayrollSheetService::deleteEmployeeRecord()`).
   - يفتح حاليًا `DB::transaction` ويقفل `Employee` ثم `PayrollRecord` ويستدعي `$record->delete()` مباشرةً؛ ما يعني ضرورة توحيده مع الخدمة الجديدة وضبط ترتيب الأقفال (`companies` أولًا) لتفادي أي Deadlock.
4. **`app/Models/FinancialReceipt.php` (`isRejectedPayrollBankTransfer`, `booted`):**
   - يحدّد `isRejectedPayrollBankTransfer()` بدقة أن السند يتبع `SOURCE_PAYROLL_COLLECTION` وطريقته `BANK_TRANSFER` وحالته `CANCELLED` و`metadata['payroll_bank_rejected'] === true`.
   - جدول `financial_receipts` يربط بالمصدر عبر `(source_type, source_id)` بدون Foreign Key (`source_id` من نوع `unsignedBigInteger` غير قابل لـ `null`).
5. **`app/Services/Financial/PayrollCollectionReceiptConnector.php` (`find`, `findLocked`):**
   - يستدعي `PayrollRecord::findOrFail()` و`lockForUpdate()->firstOrFail()`؛ ما قد يرمي `ModelNotFoundException` لو جرى الاستعلام عن مصدر محذوف، بخلاف `ServiceTransactionReceiptConnector` الذي يرمي `ValidationException` واضحًا.
6. **`app/Filament/Components/PayrollFinancialActions.php` و`PayrollRecordsTable.php` و`EditPayrollRecord.php`:**
   - تستخدم `PayrollFinancialActions::deleteRecord()` و`deleteBulkRecords()` و`isDeletionBlocked()`، مع `withExists` في `PayrollRecordsTable` لتجنّب استعلامات `N+1`.
7. **النمط المرجعي المعتمد في المشروع (`ServiceTransaction`):**
   - `ServiceTransaction::deletedTransactionNumbersForCompany()` + `CodeGeneratorService::generate(..., reservedCodes: ...)` يمنع إعادة استخدام الأرقام المحذوفة بالرجوع إلى `unified_audit_logs`.
   - `ServiceTransactionObserver::deleting()` يتحقق من سياق تنفيذ داخلي مؤقت يُفرّغ في `finally` لمنع تجاوز الخدمة الحامية عبر استدعاء `$model->delete()` المباشر.

---

## 3. السلوك النهائي المعتمد ومصفوفة الحالات

| حالة سجل التحصيل (`collection`) | السماح بالحذف |
| --- | --- |
| مسودة بدون تحصيل (لا توجد سندات أو خصومات أو طلب اعتماد) | ✅ يُسمح |
| تحويل بنكي معلّق (`pending_confirmation`) | ❌ يُمنع |
| تحويل بنكي مرفوض (`cancelled` + `payroll_bank_rejected = true`) | ✅ يُسمح (للمُدار فقط عبر الخدمة) |
| أكثر من تحويل بنكي وكلها مرفوضة فقط | ✅ يُسمح (للمُدار فقط عبر الخدمة) |
| تحويل مرفوض وآخر مؤكد (أو معلّق أو معكوس) | ❌ يُمنع |
| تحصيل نقدي (مؤكد أو محجوز أو مورّد) | ❌ يُمنع |
| تحصيل تم عكسه (`reversed`) | ❌ يُمنع |
| خصم من الراتب (`salary_deduction_allocations` أو `linked_payroll_deductions`) | ❌ يُمنع |
| طلب اعتماد نشط (`hasActiveApprovalRequest`) | ❌ يُمنع |

> **السجلات القديمة غير المُدارة (`! $record->isManaged()`):**
> - لا ينطبق عليها الاستثناء الجديد الخاص بأرشفة التحويلات البنكية المرفوضة إطلاقًا، وتبقى على قواعد الحذف الحالية في `PayrollRecordObserver::deleting()` (تُمنع إذا كان عليها طلب اعتماد نشط، وتُحذف بالمسار التقليدي إذا لم يكن عليها أثر مالي مُدار).
> - كحماية إضافية ضد البيانات الشاذة: إذا وُجد لأي سجل غير مُدار (`!isManaged()`) أي صف مرتبط في `financial_receipts`، يُمنع حذفه في `PayrollRecordObserver::deleting()` بدلًا من ترك صفوف يتيمة أو تطبيق الاستثناء عليه بالخطأ.
> - سجلات **صرف الرواتب (`payroll`)** تبقى على قواعدها الحالية دون أي تغيير.

---

## 4. قواعد الأمان والاتساق والتصميم الفني

### 4.1 شروط الحذف الصارمة في `PayrollCollectionDeletionService`
يُسمح بحذف سجل التحصيل المُدار عبر `PayrollCollectionDeletionService` فقط عند تحقق **جميع** الشروط التالية على الصفوف المقفلة داخل `DB::transaction`:

1. **الصلاحية على السجل:**
   - وجود مستخدم نشط مخوّل بصلاحية `delete` على السجل عبر `Gate::forUser($actor)->authorize('delete', $locked)` (`delete_payroll_record` + نطاق الشركة والفرع المعتمد في `PayrollRecordPolicy`).
2. **نوع وإدارة السجل:**
   - `$locked->isCollection()` و`$locked->isManaged()`.
3. **غياب أي أثر مالي أو اعتمادي آخر:**
   - `! $locked->hasActiveApprovalRequest()` (فحص مباشر من قاعدة البيانات تحت القفل).
   - `! $locked->payments()->exists()`.
   - `empty($locked->metadata['linked_payroll_deductions'])`.
   - `empty($locked->metadata['salary_deduction_allocations'])`.
   - `(float) $locked->paid_amount <= 0.0`.
4. **شروط كل سند مرتبط (`financial_receipts`) — بما فيها التحقق من الفرع:**
   - في حال **عدم وجود أي سندات** (`$receipts->isEmpty()`): يُحذف كمسودة نظيفة، مع تسجيل قيد تدقيق وحجز `record_number` إن وُجد.
   - في حال **وجود سندات** (`$receipts->isNotEmpty()`): يجب أن يستوفي **كل سند** على حدة:
     - `(int) $receipt->company_id === (int) $locked->company_id`.
     - `$receipt->isRejectedPayrollBankTransfer()` (`source_type === 'payroll_collection'`، `payment_method === 'bank_transfer'`، `status === 'cancelled'`، `metadata['payroll_bank_rejected'] === true`).
     - `empty($receipt->metadata['treasury_transaction_id'])` و`empty($receipt->metadata['reversal_treasury_transaction_id'])`.
     - `! $receipt->handoverItems()->exists()` (لا ارتباط بأي وصل توريد).
     - **سلامة وصلاحية الفرع المحفوظ على السند:**
       - إذا كان `$receipt->branch_id !== null`: التحقق من كونه رقمًا موجبًا وأن الفرع موجود وينتمي لنفس الشركة `Branch::whereKey($branchId)->where('company_id', $locked->company_id)->exists()` (حتى للسوبر أدمن، التزامًا بقواعد `AGENTS.md`).
       - التحقق الحي من تفويض المستخدم على فرع كل سند عبر:
         `app(CompanyAuthorizationService::class)->authorize($actor, 'delete_payroll_record', (int) $locked->company_id, branchId: $receiptBranchId, requireBranch: true);`
         بحيث لا يستطيع مستخدم مقيد بفرع معين أرشفة/حذف سند تابع لفرع آخر أو سند بلا فرع (`null` يتطلب صلاحية على مستوى الشركة كاملة).

### 4.2 ترتيب الأقفال والتنفيذ داخل `DB::transaction` (وحماية الـ Observer)
لتفادي Deadlock وضمان أن حارس `PayrollRecordObserver` يعمل باستقلالية حقيقية ولا يمكن تجاوزه بتصفير `source_id`:

1. **ترتيب الأقفال الموحّد في كل مسارات الحذف الثلاثة:**
   - قفل صف الشركة أولًا: `DB::table('companies')->where('id', $companyId)->lockForUpdate()->firstOrFail()`.
   - (في مسار الكشف `PayrollEmployeeRecordService` فقط): قفل صف `Employee` إن وُجد `$row`، والتحقق من تطابق `company_id` والسياق (`PayrollSheetScope::assertRowContext`).
   - قفل صف سجل المسير: `PayrollRecord::whereKey($recordId)->lockForUpdate()->firstOrFail()` والتحقق من تطابق `company_id`.
   - قفل جميع سندات السجل بترتيب تصاعدي ثابت: `FinancialReceipt::forSource(SOURCE_PAYROLL_COLLECTION, $recordId)->orderBy('id')->lockForUpdate()->get()`.
   *(هذا الترتيب يطابق تمامًا ترتيب الأقفال في `FinancialReceiptService::recordFor` و`confirm` و`rejectPayrollBankTransfer`.)*

2. **ترتيب الخطوات الذري داخل المعاملة (الحذف قبل أرشفة `source_id`):**
   - **الخطوة أ:** استيفاء جميع شروط الصلاحية والسندات والفروع (القسم 4.1).
   - **الخطوة ب:** تنفيذ `$locked->delete()` داخل سياق تنفيذ مؤقت موثّق لرقم السجل (`PayrollCollectionDeletionService::runAuthorizedDeletion($locked->id, ...)`) يُفرَّغ حتمًا في `finally`.
     - **الأهمية:** في لحظة دخول `PayrollRecordObserver::deleting()`، لا تزال السندات تحمل `source_id = $locked->id` فتظل `hasFinancialImpact()` تعيد `true`، ما يضمن أن الحارس في `PayrollRecordObserver` يُفحص فعليًا ولا يمكن تجاوزه أبدًا.
   - **الخطوة ج:** مباشرةً بعد نجاح `$locked->delete()` (داخل نفس `DB::transaction` وقبل `commit`):
     - أرشفة كل سند مرفوض مقفل (داخل سياق الأرشفة المصرح به `runAuthorizedReceiptArchiving`): تعيين `source_id = 0` وحفظ كامل بيانات المصدر الأصلي في `metadata['deleted_source']`.
     - تسجيل قيد التدقيق الدائم `payroll_collection_record_deleted` في `unified_audit_logs` عبر `OperationsAuditService::recordFor(...)`.
   - **الخطوة د (في `DB::afterCommit` فقط):** تحديث/تفريغ التخزين المؤقت لأرقام المسيرات المحذوفة (`record_number`) حتى لا يتلوث الكاش أبدًا عند حدوث Rollback.

3. **تحصين طبقة الحماية على `PayrollRecordObserver` و`FinancialReceipt`:**
   - **`PayrollRecordObserver::deleting()`:**
     - يتحقق من الحماية كالتالي:
       - إذا كان `$record->hasActiveApprovalRequest()` → منع دائم.
       - إذا كان `$record->isManaged() && $record->hasFinancialImpact()`: لا يمر **إلا** إذا كان `PayrollCollectionDeletionService::isAuthorizedDeletionInProgress((int) $record->id)` نشطًا؛ وإلا يرمي `ValidationException` (`financial.errors.cannot_delete_with_financial_records`).
       - إذا كان `! $record->isManaged() && $record->isCollection() && $record->financialReceipts()->exists()` → منع دائم (حماية السجلات غير المُدارة الشاذة).
   - **`FinancialReceipt` (`booted` ← `updating`):**
     - **منع تصفير `source_id` خارج الخدمة:** يرفض أي تحديث يغيّر `source_id` إلى `0` لسندات `SOURCE_PAYROLL_COLLECTION` إلا داخل سياق `PayrollCollectionDeletionService::isAuthorizedReceiptArchivingInProgress((int) $receipt->id)` (فيمنع تمامًا أي محاولة للتحايل على الـ Observer عبر تعديل `source_id = 0` ثم استدعاء `$record->delete()`).
     - **تجميد السند المؤرشف:** يرفض أي تحديث لاحق على سند مؤرشف (`(int) $receipt->getOriginal('source_id') === 0`) لئلا يُعاد ربطه أو تفعيله كمصدر نشط أبدًا.

### 4.3 أرشفة السند (`source_id = 0`) وإتاحة المراجعة التاريخية
- **ما يُحفظ داخل `metadata['deleted_source']` على كل سند مؤرشف:**
  ```php
  [
      'source_type' => FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
      'record_id' => (int) $locked->id,
      'record_number' => (string) $locked->record_number,
      'company_id' => (int) $locked->company_id,
      'employee_id' => (int) $locked->employee_id,
      'employee_name' => $locked->employee?->user?->name,
      'payroll_month' => $locked->payroll_month?->toDateString(),
      'net_amount' => round((float) $locked->net_amount, 2),
      'deleted_at' => now()->toDateTimeString(),
      'deleted_by' => (int) $actor->id,
  ]
  ```
- **دوال قراءة تاريخية على `FinancialReceipt`:**
  - `isArchivedDeletedPayrollSource(): bool` — تتحقق من `source_type === SOURCE_PAYROLL_COLLECTION && (int) $this->source_id === 0 && is_array($this->metadata['deleted_source'] ?? null)`.
  - `archivedPayrollSource(): ?array` — تعيد مصفوفة بيانات المسير الأصلي عند مراجعة السند تاريخيًا في التقارير أو التدقيق.
- **منع التعامل معه كمصدر نشط:**
  - `PayrollCollectionReceiptConnector::find()` و`findLocked()` يرميان `ValidationException` (`financial.errors.source_payroll_record_deleted`) عند `$sourceId <= 0` أو غياب `PayrollRecord`.
  - `OperationsNotificationEligibilityService` يتحقق من `(int) $subject->source_id !== (int) $record->id` فيرفض أي إشعار قديم تلقائيًا.
  - استعلامات الملخصات والأداء والعهدة والتوريد تستبعد حالة `cancelled` و`source_id = 0`.

### 4.4 أداء حجز أرقام المسيرات المحذوفة (`deletedRecordNumbersForCompany`)
- لتجنب إعادة قراءة `unified_audit_logs` مع كل صف عند إنشاء كشف رواتب كبير (مئات الموظفين في طلب واحد):
  - يُضاف تخزين مؤقت على مستوى الطلب (`private static array $deletedRecordNumbersCache = [];`) داخل `PayrollRecord` مفهرسًا بـ `company_id` (يُحمّل **مرة واحدة لكل شركة** داخل العملية).
  - عند إتمام حذف مسير بنجاح، يُحدّث الكاش داخل `DB::afterCommit()` بإضافة `record_number` المحذوف إلى قائمة الشركة (إن كانت محمّلة بالفعل).
  - توفير دالة `PayrollRecord::clearDeletedRecordNumbersCache(?int $companyId = null): void` للاختبارات وبيئات العمليات الطويلة.
  - في `PayrollRecordObserver::creating()`: حسم `$record->company_id` **قبل** استدعاء `CodeGeneratorService::generate(...)` وتمرير `reservedCodes: PayrollRecord::deletedRecordNumbersForCompany($effectiveCompanyId)`.

### 4.5 توحيد مسارات الحذف الثلاثة وسلوك الواجهة
1. **صفحة التعديل (`EditPayrollRecord`) وجدول السجلات (`PayrollRecordsTable` الفردي والجماعي):**
   - `PayrollFinancialActions::deleteRecord()` و`deleteBulkRecords()` يستدعيان `PayrollCollectionDeletionService::delete($record, auth()->user())` لكل سجل تحصيل مُدار (`$record->isCollection() && $record->isManaged()`)، مع إبقاء المسار الحالي لسجلات `payroll` والسجلات غير المُدارة.
   - `PayrollFinancialActions::isDeletionBlocked(PayrollRecord $record)` يعتمد على `PayrollCollectionDeletionService::canDeleteFromUi($record, auth()->user())` (التي تفحص الشروط نفسها بما فيها صلاحية فرع كل سند مرفوض، باستخدام العلاقات المحمّلة مسبقًا في الجدول بدون `N+1`).
   - إظهار وصف تأكيدي واضح في نافذة الحذف عندما يحتوي السجل على تحويلات بنكية مرفوضة (`financial.actions.delete_rejected_collection_confirm_desc`).
2. **الكشف التفاعلي (`PayrollEmployeeRecordService::deleteEmployeeRecord()`):**
   - إعادة ترتيب الأقفال في `deleteEmployeeRecord()` لتبدأ بقفل صف الشركة (`companies`) أولًا ثم `Employee` و`PayrollRecord`، ثم تمرير سجلات التحصيل المُدارة إلى `PayrollCollectionDeletionService::deleteLocked($record, $actor)` (أو `delete()` ضمن نفس المعاملة المقفلة) حتى يكون السلوك والتحقق من الفروع والأرشفة والتدقيق متطابقًا 100% مع صفحة التعديل والجدول.
   - في `ListPayrollRecords::deleteRecord()`: يلتقط بالفعل `AuthorizationException|ValidationException` ويعرض إشعارًا أحمر واضحًا.

---

## 5. خريطة الملفات والتغييرات المقترحة

| الملف | المسؤولية والتغيير |
| --- | --- |
| `app/Services/Payroll/PayrollCollectionDeletionService.php` *(جديد)* | الخدمة المركزية: `canDeleteFromUi()`, `delete()`, `deleteLocked()`, فحص الأهلية والفروع، الأقفال، أرشفة `financial_receipts` بـ `source_id = 0` + `metadata['deleted_source']`، تسجيل `unified_audit_logs`، وحراس التنفيذ المؤقتين (`isAuthorizedDeletionInProgress` و`isAuthorizedReceiptArchivingInProgress`) مع التفريغ في `finally`. |
| `app/Models/Payroll/PayrollRecord.php` | إضافة `deletedRecordNumbersForCompany(?int $companyId)` مع كاش على مستوى الطلب (`$deletedRecordNumbersCache`) و`rememberDeletedRecordNumber()` و`clearDeletedRecordNumbersCache()`. |
| `app/Models/FinancialReceipt.php` | إضافة حارس `updating` لمنع تصفير `source_id` خارج الخدمة ومنع تعديل السندات المؤرشفة (`source_id === 0`)، وإضافة `isArchivedDeletedPayrollSource()` و`archivedPayrollSource()`. |
| `app/Observers/PayrollRecordObserver.php` | 1) في `creating()`: حسم `company_id` قبل توليد `record_number` وتمرير `reservedCodes`. <br> 2) في `deleting()`: السماح بالمرور فقط عبر `PayrollCollectionDeletionService::isAuthorizedDeletionInProgress()` للسجل المُدار ذي السندات، ومنع حذف السجلات غير المُدارة إذا وُجدت لها `financialReceipts`. |
| `app/Services/Financial/PayrollCollectionReceiptConnector.php` | تعديل `find()` و`findLocked()` لرمي `ValidationException` (`financial.errors.source_payroll_record_deleted`) عند `$sourceId <= 0` أو غياب السجل بدل `ModelNotFoundException`. |
| `app/Services/Payroll/Sheet/PayrollEmployeeRecordService.php` | توحيد `deleteEmployeeRecord()` بضبط ترتيب قفل الشركة أولًا ثم تفويض حذف سجلات التحصيل المُدارة إلى `PayrollCollectionDeletionService`. |
| `app/Filament/Components/PayrollFinancialActions.php` | تحديث `isDeletionBlocked()` و`deleteRecord()` و`deleteBulkRecords()` للربط مع `PayrollCollectionDeletionService` وإضافة وصف التأكيد لحالة التحويل المرفوض. |
| `app/Filament/Resources/PayrollRecords/Tables/PayrollRecordsTable.php` | تحميل `financialReceipts:id,company_id,source_type,source_id,branch_id,payment_method,status,metadata` مع `withExists('handoverItems')` لتفادي `N+1` وضمان التوافق الكامل بين MySQL وSQLite. |
| `lang/ar/financial.php` و`lang/en/financial.php` | إضافة مفتاحين متطابقين: `errors.source_payroll_record_deleted` و`actions.delete_rejected_collection_confirm_desc`. |
| `tests/Feature/PayrollCollectionDeletionTest.php` *(جديد)* | اختبارات شاملة تغطي جميع السيناريوهات والـ Rollback والتزامن في القسم 6. |
| `docs/modules/FINANCIAL_WORKFLOW.md` و`docs/CHANGELOG.md` و`docs/INDEX.md` | تحديث التوثيق وسجل التغييرات بعد التنفيذ والتحقق الفعلي فقط. |

---

## 6. معايير القبول وخطة التحقق

### 6.1 سيناريوهات الاختبار (`tests/Feature/PayrollCollectionDeletionTest.php`)
1. **مسارات الحذف الثلاثة (سجل مسودة + سجل بتحويل مرفوض واحد + سجل بأكثر من تحويل مرفوض):**
   - اختبار النجاح من `PayrollCollectionDeletionService`، ومن `EditPayrollRecord`، ومن `PayrollRecordsTable` (فردي وجماعي)، ومن `PayrollEmployeeRecordService::deleteEmployeeRecord()` (مسار الكشف).
   - التحقق من بقاء السندات المرفوضة بحالة `cancelled` و`source_id = 0` واكتمال `metadata['deleted_source']` وصحة `isArchivedDeletedPayrollSource()` و`archivedPayrollSource()`.
   - التحقق من تسجيل `payroll_collection_record_deleted` في `unified_audit_logs` وعدم تأثر الخزنة أو العهدة.
   - التحقق من عدم إعادة استخدام `record_number` المحذوف وعدم إعادة استخدام `receipt_number`، وعودة الموظف في كشف التحصيل كصف جديد قابل للتحصيل النقدي.
   - التحقق من أن إنشاء عدة مسيرات متتالية لا يعيد استعلام `unified_audit_logs` لكل مسير (تفعيل الكاش لكل شركة وتحديثه بعد الـ commit).
2. **منع الحذف الصارم للحالات غير المؤهلة:**
   - تحويل بنكي معلّق، سند نقدي مؤكد، تحويل بنكي مؤكد، سند معكوس (`reversed`)، خليط مرفوض + مؤكد/معلّق/معكوس، خصم راتب، طلب اعتماد نشط، سند مرتبط بـ `cash_handover_items` أو `treasury_transaction_id`، سجل صرف رواتب (`payroll`) ذو أثر مالي، وسجل غير مُدار (`!isManaged()`) عليه سند شاذ.
3. **الصلاحيات والفروع وحماية التجاوز:**
   - مستخدم بلا `delete_payroll_record` أو خارج نطاق الشركة → رفض.
   - مستخدم مقيد بالفرع A يحاول حذف سجل تحصيل عليه تحويل مرفوض محفوظ بفرع B أو بلا فرع (`branch_id = null`) → رفض في الواجهة والخدمة.
   - سند مرفوض بفرع تالف أو تابع لشركة أخرى → رفض حتى للسوبر أدمن.
   - محاولة استدعاء `$record->delete()` مباشرةً خارج الخدمة → رفض من `PayrollRecordObserver`.
   - محاولة تصفير `source_id = 0` مباشرةً على `FinancialReceipt` خارج الخدمة أو تعديل سند مؤرشف → رفض من `FinancialReceipt::updating()`.
   - `PayrollCollectionReceiptConnector::find(0)` و`find($deletedId)` يرميان `ValidationException` واضحًا.
4. **اختبارات التزامن والتراجع (Concurrency & Rollback):**
   - **تراجع ذري (Rollback):** حقن فشل متعمّد أثناء كتابة `UnifiedAuditLog` (أو أثناء أرشفة السند) داخل المعاملة والتحقق من بقاء `PayrollRecord` كما هو، وبقاء `FinancialReceipt.source_id` على قيمته الأصلية دون `deleted_source`، وعدم تلوّث كاش `deletedRecordNumbersCache`.
   - **تزامن الحذف مع تحصيل جديد أو تأكيد تحويل:** اختبار تسلسل الأقفال بين الحذف وتسجيل تحصيل جديد (واختبار باتصالين متوازيين على MariaDB/MySQL عند التحقق خارج SQLite) للتأكد من أن إحدى العمليتين فقط تنجح والأخرى تُرفض برسالة تحقق نظيفة بلا صفوف يتيمة أو أثر مزدوج.
5. **أداء الجدول (`N+1`):**
   - التحقق من ثبات عدد استعلامات `PayrollRecordsTable` عند زيادة عدد سجلات التحصيل ذات السندات المرفوضة.

### 6.2 فحوص ما قبل التسليم
1. `php -l` و`vendor\bin\pint` على كل ملف PHP معدّل أو مضاف.
2. `php artisan view:clear` إن عُدّلت أي قوالب.
3. تشغيل `PayrollCollectionDeletionTest` و`PayrollCollectionFlowCompletionTest` و`PayrollFinancialWorkflowTest` و`PayrollCollectionCollectorScopeTest` (مع توضيح نتائج SQLite وحدود اختبار MariaDB).
4. مراجعة مستقلة للنسخة النهائية ومعاينة يدوية في المتصفح.
5. **النشر:** يدوي بواسطة المستخدم؛ وبما أن الخطة تضيف كلاسًا جديدًا (`PayrollCollectionDeletionService.php`) يلزم تشغيل **`php artisan optimize:clear`** على الخادم بعد الرفع وقبل الاختبار.

---

## 7. بانتظار اعتمادك قبل البدء في التنفيذ

- تم دمج جميع ملاحظات مراجعة Codex الست بالكامل في هذه النسخة من الخطة.
- هل تعتمد البدء في تنفيذ هذه الخطة المحدّثة كما وردت (وهل تشمل الموافقة إصلاحات المراجعة ضمن نفس النطاق عند الحاجة)؟
