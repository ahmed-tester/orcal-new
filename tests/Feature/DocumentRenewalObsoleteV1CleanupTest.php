<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialCashDirection;
use App\Enums\FinancialDisbursementStatus;
use App\Enums\FinancialDisbursementType;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\FinancialDisbursement;
use App\Models\FinancialReceipt;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ServiceTransaction;
use App\Models\TaskAssignment;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Operations\OperationsAuditService;
use App\Services\Tasks\Renewals\DocumentRenewalObsoleteCleanupService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class DocumentRenewalObsoleteV1CleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        DocumentRenewalObsoleteCleanupService::setBeforeRequestDeleteHookForTesting(null);
        parent::tearDown();
    }

    private function createLegacyCompanyRenewal(string $expiry = '2026-12-01'): UnifiedDeficiencyTask
    {
        config(['document_renewals.enabled' => true, 'document_renewals.workflow_version' => 1]);
        $company = Company::query()->create([
            'trade_name' => 'Cleanup Co '.uniqid(),
            'status' => GeneralStatus::ACTIVE,
            'commercial_registration_expiry' => $expiry,
        ]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-22'),
        );

        config(['document_renewals.workflow_version' => 2]);

        return UnifiedDeficiencyTask::documentRenewals()
            ->where('company_id', $company->id)
            ->firstOrFail();
    }

    private function createLegacyEmployeeContractRenewal(string $expiry = '2026-12-01'): array
    {
        config(['document_renewals.enabled' => true, 'document_renewals.workflow_version' => 1]);
        $company = Company::query()->create([
            'trade_name' => 'Emp Co '.uniqid(),
            'status' => GeneralStatus::ACTIVE,
        ]);
        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => GeneralStatus::ACTIVE]);
        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
            'contract_end_date' => $expiry,
        ]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_EMPLOYEE_CONTRACT],
            asOfDate: Carbon::parse('2026-12-22'),
        );

        config(['document_renewals.workflow_version' => 2]);

        $request = UnifiedDeficiencyTask::documentRenewals()
            ->where('taskable_type', Employee::class)
            ->where('taskable_id', $employee->id)
            ->firstOrFail();

        return [$request, $employee, $company];
    }

    private function createLegacyIqamaRenewal(string $expiry = '2026-12-01'): array
    {
        config(['document_renewals.enabled' => true, 'document_renewals.workflow_version' => 1]);
        $company = Company::query()->create([
            'trade_name' => 'Iqama Co '.uniqid(),
            'status' => GeneralStatus::ACTIVE,
        ]);
        $user = User::factory()->create(['user_type' => UserType::FOREIGN_EMPLOYEE, 'status' => GeneralStatus::ACTIVE]);
        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ]);
        $detail = EmployeeDetail::query()->create([
            'employee_id' => $employee->id,
            'iqama_number' => '2'.random_int(100000000, 999999999),
            'iqama_expiry' => $expiry,
        ]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_IQAMA],
            asOfDate: Carbon::parse('2026-12-22'),
        );

        config(['document_renewals.workflow_version' => 2]);

        $request = UnifiedDeficiencyTask::documentRenewals()
            ->where('taskable_type', EmployeeDetail::class)
            ->where('taskable_id', $detail->id)
            ->firstOrFail();

        return [$request, $employee, $detail, $company];
    }

    private function invoiceOf(UnifiedDeficiencyTask $request): Invoice
    {
        return Invoice::query()->findOrFail($request->metadata['invoice_id']);
    }

    public function test_preview_is_read_only_and_deletes_expiry_changed_pairs_atomically_then_scan_creates_v2_cycle(): void
    {
        Notification::fake();

        $futureReq = $this->createLegacyCompanyRenewal('2026-12-01');
        $pastDueReq = $this->createLegacyCompanyRenewal('2026-11-01');
        $consistentReq = $this->createLegacyCompanyRenewal('2026-12-01');

        $futureInvId = (int) $futureReq->metadata['invoice_id'];
        Company::query()->whereKey($futureReq->company_id)->update(['commercial_registration_expiry' => '2027-06-15']);

        $pastDueInvId = (int) $pastDueReq->metadata['invoice_id'];
        Company::query()->whereKey($pastDueReq->company_id)->update(['commercial_registration_expiry' => '2026-12-10']);

        $tables = ['unified_deficiency_tasks', 'invoices', 'task_assignments', 'task_assignment_items', 'treasury_transactions', 'unified_audit_logs', 'notifications', 'companies'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toArray(), $tables);
        $before = $snapshot();

        $this->artisan('documents:cleanup-obsolete-v1', ['--dry-run' => true])->assertSuccessful();
        $this->assertEquals($before, $snapshot());
        Notification::assertNothingSent();

        $codes = [$futureReq->task_code, $pastDueReq->task_code];
        $preview = DocumentRenewalObsoleteCleanupService::preview($codes);
        $this->assertSame(2, $preview['deletable']);
        $this->assertSame(0, $preview['needs_confirmation']);
        $this->assertSame(0, $preview['skipped']);

        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => $codes,
            '--confirm-preview' => $preview['preview_hash'],
        ])->assertSuccessful();

        $this->assertDatabaseMissing('unified_deficiency_tasks', ['id' => $futureReq->id]);
        $this->assertDatabaseMissing('invoices', ['id' => $futureInvId]);
        $this->assertDatabaseMissing('unified_deficiency_tasks', ['id' => $pastDueReq->id]);
        $this->assertDatabaseMissing('invoices', ['id' => $pastDueInvId]);

        // Source companies and consistent V1 request remain untouched.
        $this->assertDatabaseHas('companies', ['id' => $futureReq->company_id]);
        $this->assertDatabaseHas('companies', ['id' => $pastDueReq->company_id]);
        $this->assertDatabaseHas('unified_deficiency_tasks', ['id' => $consistentReq->id]);

        // Audit logs remain after deletion with null user_id and artisan_cli channel.
        $audits = UnifiedAuditLog::query()
            ->where('action_type', DocumentRenewalObsoleteCleanupService::AUDIT_ACTION_DELETED)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $audits);
        foreach ($audits as $audit) {
            $this->assertNull($audit->user_id);
            $this->assertSame('artisan_cli', $audit->payload['actor_channel'] ?? null);
            $this->assertSame('source_expiry_changed', $audit->payload['conflict_cause'] ?? null);
        }

        // Idempotent re-run on deleted codes deletes nothing else and reports not_found.
        $previewAfter = DocumentRenewalObsoleteCleanupService::preview($codes);
        $this->assertSame(0, $previewAfter['checked']);
        $this->assertCount(2, $previewAfter['not_found']);

        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => $codes,
            '--confirm-preview' => $previewAfter['preview_hash'],
        ])->assertSuccessful();
        $this->assertDatabaseHas('unified_deficiency_tasks', ['id' => $consistentReq->id]);

        // Running V2 scan creates only the due cycle (2026-12-10) as V2 and does not create the future cycle (2027-06-15).
        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-22'),
        );

        $newPastDue = UnifiedDeficiencyTask::documentRenewals()
            ->where('company_id', $pastDueReq->company_id)
            ->get();
        $this->assertCount(1, $newPastDue);
        $this->assertTrue($newPastDue->first()->isRenewalV2());
        $this->assertSame('2026-12-10', $newPastDue->first()->metadata['cycle_expiry_date']);

        $this->assertSame(0, UnifiedDeficiencyTask::documentRenewals()->where('company_id', $futureReq->company_id)->count());

        // Second scan does not duplicate the newly created V2 cycle.
        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-22'),
        );
        $this->assertSame(1, UnifiedDeficiencyTask::documentRenewals()->where('company_id', $pastDueReq->company_id)->count());
    }

    public function test_needs_confirmation_cases_require_explicit_flag_and_detect_soft_deletes(): void
    {
        Notification::fake();

        // 1. source_company_changed
        [$transferredReq, $transferredEmp] = $this->createLegacyEmployeeContractRenewal();
        $otherCompany = Company::query()->create(['trade_name' => 'Target Co '.uniqid(), 'status' => GeneralStatus::ACTIVE]);
        $transferredEmp->update(['company_id' => $otherCompany->id]);

        // 2. source_soft_deleted (Employee contract)
        [$softDeletedEmpReq, $softDeletedEmp] = $this->createLegacyEmployeeContractRenewal();
        $softDeletedEmp->delete();

        // 3. employee_soft_deleted (EmployeeDetail iqama)
        [$softDeletedIqamaReq, $softDeletedIqamaEmp] = $this->createLegacyIqamaRenewal();
        $softDeletedIqamaEmp->delete();

        // 4. source_missing (hard-deleted EmployeeDetail)
        [$missingDetailReq, , $missingDetail] = $this->createLegacyIqamaRenewal();
        $missingDetail->delete();

        $codes = [
            $transferredReq->task_code,
            $softDeletedEmpReq->task_code,
            $softDeletedIqamaReq->task_code,
            $missingDetailReq->task_code,
        ];

        $preview = DocumentRenewalObsoleteCleanupService::preview($codes);
        $this->assertSame(0, $preview['deletable']);
        $this->assertSame(4, $preview['needs_confirmation']);
        $this->assertSame(0, $preview['skipped']);

        $byCode = collect($preview['items'])->keyBy('task_code');
        $this->assertSame('source_company_changed', $byCode[$transferredReq->task_code]['cause']);
        $this->assertSame('source_soft_deleted', $byCode[$softDeletedEmpReq->task_code]['cause']);
        $this->assertTrue($byCode[$softDeletedEmpReq->task_code]['source_soft_deleted']);
        $this->assertSame('employee_soft_deleted', $byCode[$softDeletedIqamaReq->task_code]['cause']);
        $this->assertTrue($byCode[$softDeletedIqamaReq->task_code]['employee_soft_deleted']);
        $this->assertSame('source_missing', $byCode[$missingDetailReq->task_code]['cause']);

        // Without --allow-confirmed-review, none of them are deleted.
        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => $codes,
            '--confirm-preview' => $preview['preview_hash'],
        ])->assertSuccessful();

        foreach ([$transferredReq, $softDeletedEmpReq, $softDeletedIqamaReq, $missingDetailReq] as $req) {
            $this->assertDatabaseHas('unified_deficiency_tasks', ['id' => $req->id]);
            $this->assertDatabaseHas('invoices', ['id' => $req->metadata['invoice_id']]);
        }

        // With --allow-confirmed-review and matching preview hash, all 4 confirmed pairs are deleted.
        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => $codes,
            '--confirm-preview' => $preview['preview_hash'],
            '--allow-confirmed-review' => true,
        ])->assertSuccessful();

        foreach ([$transferredReq, $softDeletedEmpReq, $softDeletedIqamaReq, $missingDetailReq] as $req) {
            $this->assertDatabaseMissing('unified_deficiency_tasks', ['id' => $req->id]);
            $this->assertDatabaseMissing('invoices', ['id' => $req->metadata['invoice_id']]);
        }

        $this->assertSame(4, UnifiedAuditLog::query()
            ->where('action_type', DocumentRenewalObsoleteCleanupService::AUDIT_ACTION_DELETED)
            ->count());
    }

    public function test_all_safety_and_financial_blockers_are_strictly_skipped_even_with_allow_confirmed_review(): void
    {
        Notification::fake();

        $cases = [];

        // 1. V2 request
        $v2 = $this->createLegacyCompanyRenewal();
        $v2->update(['metadata' => array_merge($v2->metadata, ['workflow_version' => 2])]);
        Company::query()->whereKey($v2->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['v2'] = $v2;

        // 2. Consistent V1 (unassignable with 0 claimants, no conflict)
        $consistent = $this->createLegacyCompanyRenewal();
        $cases['consistent'] = $consistent;

        // 3. Invalid source binding
        $badBinding = $this->createLegacyCompanyRenewal();
        $badBinding->update(['taskable_type' => Employee::class]);
        $cases['bad_binding'] = $badBinding;

        // 4. Claimed request
        $claimed = $this->createLegacyCompanyRenewal();
        $claimed->update(['status' => UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED]);
        Company::query()->whereKey($claimed->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['claimed'] = $claimed;

        // 5. TaskAssignment linked via metadata
        $assigned = $this->createLegacyCompanyRenewal();
        $empUser = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => GeneralStatus::ACTIVE]);
        $emp = Employee::query()->create([
            'user_id' => $empUser->id,
            'company_id' => $assigned->company_id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ]);
        TaskAssignment::withoutRenewalGuard(fn () => TaskAssignment::query()->create([
            'assignment_date' => '2026-12-20',
            'employee_id' => $emp->id,
            'metadata' => ['renewal_request_id' => $assigned->id],
        ]));
        Company::query()->whereKey($assigned->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['assigned'] = $assigned;

        // 6. Prior renewal audit on request
        $auditedReq = $this->createLegacyCompanyRenewal();
        OperationsAuditService::recordFor($auditedReq, 'document_renewal_viewed', payload: ['renewal_request_id' => $auditedReq->id]);
        Company::query()->whereKey($auditedReq->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['audited_req'] = $auditedReq;

        // 7. Prior audit on invoice itself
        $auditedInv = $this->createLegacyCompanyRenewal();
        OperationsAuditService::recordFor($this->invoiceOf($auditedInv), 'invoice_manual_note');
        Company::query()->whereKey($auditedInv->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['audited_inv'] = $auditedInv;

        // 8. Missing invoice
        $missingInv = $this->createLegacyCompanyRenewal();
        $missingInv->update(['metadata' => array_merge($missingInv->metadata, ['invoice_id' => 999999])]);
        Company::query()->whereKey($missingInv->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['missing_inv'] = $missingInv;

        // 9. Zero-amount invoice with InvoiceItem
        $withItem = $this->createLegacyCompanyRenewal();
        InvoiceItem::query()->create([
            'invoice_id' => $this->invoiceOf($withItem)->id,
            'item_name' => 'Zero Fee Item',
            'quantity' => 1,
            'unit_price' => 0,
            'subtotal' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'total_amount' => 0,
        ]);
        Company::query()->whereKey($withItem->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['with_item'] = $withItem;

        // 10. Zero-amount invoice with FinancialReceipt
        $withReceipt = $this->createLegacyCompanyRenewal();
        FinancialReceipt::query()->create([
            'company_id' => $withReceipt->company_id,
            'source_type' => FinancialReceipt::SOURCE_INVOICE,
            'source_id' => $this->invoiceOf($withReceipt)->id,
            'request_key' => 'test-receipt-'.uniqid(),
            'payer_name' => 'Payer',
            'amount' => 0,
            'payment_method' => FinancialPaymentMethod::CASH,
            'status' => FinancialReceiptStatus::CONFIRMED,
        ]);
        Company::query()->whereKey($withReceipt->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['with_receipt'] = $withReceipt;

        // 11. Zero-amount invoice with TreasuryTransaction reservation
        $withTreasury = $this->createLegacyCompanyRenewal();
        FinancialTreasuryService::post(
            companyId: $withTreasury->company_id,
            direction: FinancialCashDirection::INCOMING,
            amount: 15,
            description: 'Reserved test',
            metadata: ['reserved_by_renewal_request_id' => $withTreasury->id],
        );
        Company::query()->whereKey($withTreasury->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['with_treasury'] = $withTreasury;

        // 12. Zero-amount invoice with FinancialDisbursement via metadata->invoice_id
        $withDisbursement = $this->createLegacyCompanyRenewal();
        FinancialDisbursement::query()->create([
            'company_id' => $withDisbursement->company_id,
            'source_type' => 'other',
            'source_id' => 1,
            'request_key' => 'test-disb-'.uniqid(),
            'disbursement_type' => FinancialDisbursementType::TREASURY_DIRECT,
            'amount' => 0,
            'beneficiary_name' => 'Test',
            'status' => FinancialDisbursementStatus::PENDING_APPROVAL,
            'metadata' => ['invoice_id' => $this->invoiceOf($withDisbursement)->id],
        ]);
        Company::query()->whereKey($withDisbursement->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['with_disbursement'] = $withDisbursement;

        // 13. Zero-amount invoice with ServiceTransaction auto_invoice_id
        $withServiceTx = $this->createLegacyCompanyRenewal();
        ServiceTransaction::query()->create([
            'company_id' => $withServiceTx->company_id,
            'service_type' => 'general',
            'status' => 'pending',
            'total_amount' => 0,
            'metadata' => ['auto_invoice_id' => $this->invoiceOf($withServiceTx)->id],
        ]);
        Company::query()->whereKey($withServiceTx->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['with_service_tx'] = $withServiceTx;

        // 14. Unknown nonempty metadata on request
        $unknownMeta = $this->createLegacyCompanyRenewal();
        $unknownMeta->update(['metadata' => array_merge($unknownMeta->metadata, ['custom_evidence' => 'keep'])]);
        Company::query()->whereKey($unknownMeta->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);
        $cases['unknown_meta'] = $unknownMeta;

        $codes = array_map(fn (UnifiedDeficiencyTask $r) => $r->task_code, array_values($cases));
        $treasuryCountBefore = TreasuryTransaction::query()->count();

        $preview = DocumentRenewalObsoleteCleanupService::preview($codes);
        $this->assertSame(0, $preview['deletable']);
        $this->assertSame(0, $preview['needs_confirmation']);
        $this->assertSame(count($cases), $preview['skipped']);

        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => $codes,
            '--confirm-preview' => $preview['preview_hash'],
            '--allow-confirmed-review' => true,
        ])->assertSuccessful();

        foreach ($cases as $req) {
            $this->assertDatabaseHas('unified_deficiency_tasks', ['id' => $req->id]);
        }
        $this->assertSame($treasuryCountBefore, TreasuryTransaction::query()->count());
        $this->assertSame(0, UnifiedAuditLog::query()
            ->where('action_type', DocumentRenewalObsoleteCleanupService::AUDIT_ACTION_DELETED)
            ->count());
    }

    public function test_command_guards_preview_hash_mismatch_and_state_change_after_preview(): void
    {
        Notification::fake();

        $req = $this->createLegacyCompanyRenewal('2026-12-01');
        Company::query()->whereKey($req->company_id)->update(['commercial_registration_expiry' => '2027-05-01']);

        // Missing --request and --confirm-preview
        $this->artisan('documents:cleanup-obsolete-v1', ['--apply' => true])->assertExitCode(2);
        $this->artisan('documents:cleanup-obsolete-v1', ['--apply' => true, '--request' => [$req->task_code]])->assertExitCode(2);
        $this->artisan('documents:cleanup-obsolete-v1', ['--apply' => true, '--dry-run' => true, '--request' => [$req->task_code], '--confirm-preview' => 'abc'])->assertExitCode(2);

        // Wrong preview hash
        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => [$req->task_code],
            '--confirm-preview' => str_repeat('0', 64),
        ])->assertFailed();
        $this->assertDatabaseHas('unified_deficiency_tasks', ['id' => $req->id]);

        // Valid preview hash, then source changes before apply -> rejected
        $preview = DocumentRenewalObsoleteCleanupService::preview([$req->task_code]);
        Company::query()->whereKey($req->company_id)->update(['commercial_registration_expiry' => '2026-12-01']);

        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => [$req->task_code],
            '--confirm-preview' => $preview['preview_hash'],
        ])->assertFailed();
        $this->assertDatabaseHas('unified_deficiency_tasks', ['id' => $req->id]);
        $this->assertDatabaseHas('invoices', ['id' => $req->metadata['invoice_id']]);
    }

    public function test_partial_delete_failure_rolls_back_invoice_and_audit_log(): void
    {
        Notification::fake();

        $req = $this->createLegacyCompanyRenewal('2026-12-01');
        $invId = (int) $req->metadata['invoice_id'];
        Company::query()->whereKey($req->company_id)->update(['commercial_registration_expiry' => '2027-07-01']);

        $preview = DocumentRenewalObsoleteCleanupService::preview([$req->task_code]);

        DocumentRenewalObsoleteCleanupService::setBeforeRequestDeleteHookForTesting(function (): void {
            throw new RuntimeException('Simulated request deletion failure');
        });

        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => [$req->task_code],
            '--confirm-preview' => $preview['preview_hash'],
        ])->assertFailed();

        // Full rollback: both invoice and request still exist, and no audit log persisted.
        $this->assertDatabaseHas('invoices', ['id' => $invId]);
        $this->assertDatabaseHas('unified_deficiency_tasks', ['id' => $req->id]);
        $this->assertSame(0, UnifiedAuditLog::query()
            ->where('action_type', DocumentRenewalObsoleteCleanupService::AUDIT_ACTION_DELETED)
            ->count());
    }

    public function test_deferred_notification_for_deleted_request_is_safely_denied(): void
    {
        Notification::fake();

        $req = $this->createLegacyCompanyRenewal('2026-12-01');
        Company::query()->whereKey($req->company_id)->update(['commercial_registration_expiry' => '2027-09-01']);

        $recipient = User::factory()->create(['user_type' => UserType::SUPER_ADMIN, 'status' => GeneralStatus::ACTIVE]);
        $notification = new BaseSystemNotification(
            eventKey: 'document_renewal_available',
            placeholders: [],
            customTitle: 'Test',
            customMessage: 'Test',
            recordType: UnifiedDeficiencyTask::class,
            recordId: $req->id,
            context: ['renewal_event' => 'available', 'workflow_version' => 1],
        );

        $preview = DocumentRenewalObsoleteCleanupService::preview([$req->task_code]);
        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => [$req->task_code],
            '--confirm-preview' => $preview['preview_hash'],
        ])->assertSuccessful();

        $this->assertFalse($notification->shouldSend($recipient, 'database'));
    }

    public function test_deleted_task_code_and_invoice_number_are_never_reused_by_subsequent_scan(): void
    {
        Notification::fake();

        $req = $this->createLegacyCompanyRenewal('2026-11-01');
        $deletedTaskCode = $req->task_code;
        $deletedInvoiceNumber = $this->invoiceOf($req)->invoice_number;

        Company::query()->whereKey($req->company_id)->update(['commercial_registration_expiry' => '2026-12-10']);

        $preview = DocumentRenewalObsoleteCleanupService::preview([$req->task_code]);
        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => [$req->task_code],
            '--confirm-preview' => $preview['preview_hash'],
        ])->assertSuccessful();

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-22'),
        );

        $newReq = UnifiedDeficiencyTask::documentRenewals()
            ->where('company_id', $req->company_id)
            ->firstOrFail();
        $newInv = $this->invoiceOf($newReq);

        $this->assertNotSame($deletedTaskCode, $newReq->task_code);
        $this->assertNotSame($deletedInvoiceNumber, $newInv->invoice_number);
    }

    public function test_invalid_or_missing_cycle_expiry_and_non_renewal_audit_logs_block_cleanup(): void
    {
        Notification::fake();

        // 1. Missing cycle_expiry_date on both request and invoice
        $missingExpiry = $this->createLegacyCompanyRenewal('2026-12-01');
        $reqMeta = $missingExpiry->metadata;
        unset($reqMeta['cycle_expiry_date']);
        $missingExpiry->update(['metadata' => $reqMeta]);
        $inv = $this->invoiceOf($missingExpiry);
        $invMeta = $inv->metadata;
        unset($invMeta['cycle_expiry_date']);
        $inv->update(['metadata' => $invMeta]);

        // 2. Corrupted non-ISO cycle_expiry_date on both request and invoice
        $corruptExpiry = $this->createLegacyCompanyRenewal('2026-12-01');
        $corruptExpiry->update(['metadata' => array_merge($corruptExpiry->metadata, ['cycle_expiry_date' => 'not-a-date'])]);
        $corruptInv = $this->invoiceOf($corruptExpiry);
        $corruptInv->update(['metadata' => array_merge($corruptInv->metadata, ['cycle_expiry_date' => 'not-a-date'])]);

        // 3. Soft-deleted source with corrupted cycle_expiry_date must be skipped (never needs_confirmation)
        [$softDeletedBadExpiry, $softDeletedEmp] = $this->createLegacyEmployeeContractRenewal('2026-12-01');
        $softDeletedBadExpiry->update(['metadata' => array_merge($softDeletedBadExpiry->metadata, ['cycle_expiry_date' => 'invalid-date'])]);
        $softDeletedBadInv = $this->invoiceOf($softDeletedBadExpiry);
        $softDeletedBadInv->update(['metadata' => array_merge($softDeletedBadInv->metadata, ['cycle_expiry_date' => 'invalid-date'])]);
        $softDeletedEmp->delete();

        // 4. Direct UnifiedAuditLog with non-document_renewal_ action_type
        $otherAudit = $this->createLegacyCompanyRenewal('2026-12-01');
        OperationsAuditService::recordFor($otherAudit, 'manual_operations_note');
        Company::query()->whereKey($otherAudit->company_id)->update(['commercial_registration_expiry' => '2027-08-01']);

        $codes = [$missingExpiry->task_code, $corruptExpiry->task_code, $softDeletedBadExpiry->task_code, $otherAudit->task_code];
        $preview = DocumentRenewalObsoleteCleanupService::preview($codes);

        $this->assertSame(0, $preview['deletable']);
        $this->assertSame(0, $preview['needs_confirmation']);
        $this->assertSame(4, $preview['skipped']);

        $byCode = collect($preview['items'])->keyBy('task_code');
        $this->assertSame('request_expiry_missing_or_invalid', $byCode[$missingExpiry->task_code]['reason']);
        $this->assertSame('request_expiry_missing_or_invalid', $byCode[$corruptExpiry->task_code]['reason']);
        $this->assertSame('request_expiry_missing_or_invalid', $byCode[$softDeletedBadExpiry->task_code]['reason']);
        $this->assertSame('previous_renewal_audit', $byCode[$otherAudit->task_code]['reason']);

        $this->artisan('documents:cleanup-obsolete-v1', [
            '--apply' => true,
            '--request' => $codes,
            '--confirm-preview' => $preview['preview_hash'],
            '--allow-confirmed-review' => true,
        ])->assertSuccessful();

        foreach ([$missingExpiry, $corruptExpiry, $softDeletedBadExpiry, $otherAudit] as $req) {
            $this->assertDatabaseHas('unified_deficiency_tasks', ['id' => $req->id]);
        }
    }
}
