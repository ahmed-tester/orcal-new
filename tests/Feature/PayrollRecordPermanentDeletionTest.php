<?php

namespace Tests\Feature;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\InstallmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Components\PayrollRecordDeletionActions;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Installment;
use App\Models\InstallmentType;
use App\Models\Owner;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedSuspenseAmount;
use App\Models\User;
use App\Services\CompanyDeletionService;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Payroll\FinancialApprovalService;
use App\Services\Payroll\PayrollCollectionDeletionService;
use App\Services\Payroll\PayrollDeductionSettlementService;
use App\Services\Payroll\PayrollRecordDeletionService;
use App\Services\Payroll\PayrollRecordFinancialService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollRecordPermanentDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $owner;

    private Company $company;

    private Branch $branch;

    private Employee $employee;

    public function createApplication()
    {
        $database = dirname(__DIR__, 2).'/storage/framework/testing/payroll_record_permanent_deletion.sqlite';

        if (! is_dir(dirname($database))) {
            mkdir(dirname($database), 0777, true);
        }

        if (! file_exists($database)) {
            touch($database);
        }

        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $database;
        $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_SERVER['DB_DATABASE'] = $database;
        RefreshDatabaseState::$migrated = false;

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        PayrollRecord::clearDeletedRecordNumbersCache();

        $this->company = Company::create([
            'trade_name' => 'Alpha Payroll Co',
            'legal_name' => 'Alpha Payroll Co LLC',
            'status' => 'active',
        ]);

        $this->branch = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'Main Branch',
            'status' => 'active',
        ]);

        $this->superAdmin = User::factory()->create([
            'user_type' => 'super_admin',
            'status' => 'active',
        ]);

        $this->owner = User::factory()->create([
            'user_type' => 'owner',
            'status' => 'active',
        ]);

        Owner::create([
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
        ]);

        $this->employee = Employee::create([
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        foreach ([
            'view_any_payroll_record',
            'delete_payroll_record',
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'reverse_financial_transaction',
            'disburse_payroll_salary',
            'submit_financial_request',
            'update_treasury_transaction',
            'view_financial_request',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->owner->givePermissionTo([
            'view_any_payroll_record',
            'delete_payroll_record',
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'reverse_financial_transaction',
            'disburse_payroll_salary',
            'submit_financial_request',
            'update_treasury_transaction',
            'view_financial_request',
        ]);

        $this->actingAs($this->superAdmin);

        $rootDept = Department::create([
            'name' => 'Finance Root',
            'is_global' => true,
            'manager_id' => $this->employee->id,
            'status' => 'active',
        ]);
        $mainDept = Department::create([
            'name' => 'General Finance Dept',
            'parent_id' => $rootDept->id,
            'is_global' => true,
            'status' => 'active',
        ]);
        $subDept = Department::create([
            'name' => 'Alpha Sub Dept',
            'parent_id' => $mainDept->id,
            'company_id' => $this->company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $this->employee->update(['department_id' => $subDept->id]);
    }

    public function test_delete_permanently_authorization_is_strictly_limited_to_active_super_admin(): void
    {
        $inactiveSuperAdmin = User::factory()->create([
            'user_type' => 'super_admin',
            'status' => 'inactive',
        ]);

        $staff = User::factory()->create([
            'user_type' => 'employee',
            'status' => 'active',
        ]);
        $staff->givePermissionTo(['delete_payroll_record', 'reverse_financial_transaction']);

        $this->assertTrue(Gate::forUser($this->superAdmin)->allows('deletePermanently', PayrollRecord::class));
        $this->assertFalse(Gate::forUser($inactiveSuperAdmin)->allows('deletePermanently', PayrollRecord::class));
        $this->assertFalse(Gate::forUser($this->owner)->allows('deletePermanently', PayrollRecord::class));
        $this->assertFalse(Gate::forUser($staff)->allows('deletePermanently', PayrollRecord::class));

        $record = $this->createManagedRecord('collection', 500);
        $preview = PayrollRecordDeletionService::preview([$record->id], $this->superAdmin);

        // Deactivating Super Admin between preview and execute must fail authorization live.
        $this->superAdmin->update(['status' => 'inactive']);

        $this->expectException(AuthorizationException::class);
        PayrollRecordDeletionService::execute([$record->id], 'Admin deactivated', $this->superAdmin, $preview['fingerprint']);
    }

    public function test_permanent_deletion_reverses_cash_handover_with_unallocated_suspense_and_archives_receipt(): void
    {
        [$collection, $receipt, $confirmedHandover, $suspenseId] = $this->createHandoverWithSurplus();

        $this->assertSame(1050.0, FinancialTreasuryService::balance($this->company->id));
        $this->assertGreaterThan(0, $suspenseId);

        $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(1050.0, $preview['company_impacts'][0]['outgoing']);
        $this->assertSame(0.0, $preview['company_impacts'][0]['balance_after']);

        $result = PayrollRecordDeletionService::execute(
            [$collection->id],
            'Wrong collection employee',
            $this->superAdmin,
            $preview['fingerprint'],
        );

        $this->assertSame(1, $result['deleted_count']);
        $this->assertDatabaseMissing('payroll_records', ['id' => $collection->id]);
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));

        $confirmedHandover->refresh();
        $this->assertSame(FinancialHandoverStatus::REVERSED, $confirmedHandover->status);

        $suspense = UnifiedSuspenseAmount::find($suspenseId);
        $this->assertSame('cancelled', $suspense->status);

        $archivedReceipt = FinancialReceipt::find($receipt->id);
        $this->assertNotNull($archivedReceipt);
        $this->assertSame(0, (int) $archivedReceipt->source_id);
        $this->assertSame(FinancialReceiptStatus::REVERSED, $archivedReceipt->status);
        $this->assertTrue($archivedReceipt->isArchivedDeletedPayrollSource());
        $this->assertSame($collection->record_number, $archivedReceipt->archivedPayrollSource()['record_number']);

        $this->assertDatabaseHas('unified_audit_logs', [
            'action_type' => 'payroll_record_deleted_permanently',
            'company_id' => $this->company->id,
        ]);
    }

    public function test_reversed_handover_requires_cancelled_surplus(): void
    {
        [$collection, , $handover, $suspenseId] = $this->createHandoverWithSurplus();
        CashHandoverService::reverse($handover, 'Reverse before preview', $this->owner);
        $this->assertTrue(PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin)['can_proceed']);

        foreach (['pending', 'allocated'] as $status) {
            UnifiedSuspenseAmount::whereKey($suspenseId)->update(['status' => $status]);
            $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
            $this->assertContains('invalid_treasury_transaction', array_column($preview['blockers'], 'code'));
        }
    }

    public function test_new_handover_after_discovery_invalidates_the_preview_before_reversals(): void
    {
        [$collection, $receipt] = $this->createCashCollection();
        $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);

        // Simulate a submission immediately after the initial lookup returned no handovers.
        $submitted = false;
        DB::listen(function (QueryExecuted $event) use (&$submitted, $receipt): void {
            if ($submitted || ! str_starts_with($event->sql, 'select "cash_handover_id" from "cash_handover_items"')) {
                return;
            }

            $submitted = true;
            CashHandoverService::request([$receipt->id => 1000], [
                'request_key' => CashHandoverService::newRequestKey(),
            ], $this->owner);
        });

        try {
            PayrollRecordDeletionService::execute([$collection->id], 'New handover', $this->superAdmin, $preview['fingerprint']);
            $this->fail('Expected the handover to invalidate the preview.');
        } catch (ValidationException $e) {
            $this->assertTrue($submitted);
            $this->assertArrayHasKey('preview_fingerprint', $e->errors());
        }

        $this->assertSame(FinancialReceiptStatus::CONFIRMED, $receipt->fresh()->status);
        $this->assertModelExists($collection);
    }

    private function createCashCollection(): array
    {
        $collection = $this->createManagedRecord('collection', 1000);

        $receipt = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $collection->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 1000,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'collector_employee_id' => $this->employee->id,
        ], $this->owner);

        return [$collection, $receipt];
    }

    private function createHandoverWithSurplus(): array
    {
        [$collection, $receipt] = $this->createCashCollection();
        $handover = CashHandoverService::request([$receipt->id => 1000], [
            'request_key' => CashHandoverService::newRequestKey(),
        ], $this->owner);
        $sig = CashHandoverService::signatureCodeForDelivery($handover, $this->owner);
        $confirmedHandover = CashHandoverService::confirm($handover, [
            'confirmation_key' => CashHandoverService::newConfirmationKey(),
            'signature_code' => $sig,
            'confirmed_amounts' => [$receipt->id => 1000],
            'extra_amount' => 50,
            'extra_note' => 'Cash count report: collector delivered 1050 against receipts of 1000.',
        ], $this->owner);

        $suspenseId = (int) ($confirmedHandover->metadata['suspense_amount_id'] ?? 0);

        return [$collection, $receipt, $confirmedHandover, $suspenseId];
    }

    public function test_permanent_deletion_reverses_bank_receipt_and_preserves_proof_and_pending_receipt(): void
    {
        $collection = $this->createManagedRecord('collection', 1500);

        $confirmedBank = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $collection->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 1000,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
        ], $this->owner);

        $confirmedBank = FinancialReceiptService::confirm($confirmedBank, [
            'destination_type' => 'company_bank',
            'destination_reference' => 'IBAN-100',
            'reference_number' => 'REF-BANK-100',
            'proof_path' => 'proofs/bank-100.pdf',
        ], $this->owner);

        $pendingBank = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $collection->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 500,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
        ], $this->owner);

        $this->assertSame(1000.0, FinancialTreasuryService::balance($this->company->id));

        $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(1000.0, $preview['company_impacts'][0]['outgoing']);

        PayrollRecordDeletionService::execute([$collection->id], 'Bank collection reversed', $this->superAdmin, $preview['fingerprint']);

        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));
        $this->assertSame(FinancialReceiptStatus::REVERSED, $confirmedBank->fresh()->status);
        $this->assertSame('proofs/bank-100.pdf', $confirmedBank->fresh()->proof_path);
        $this->assertSame(0, (int) $confirmedBank->fresh()->source_id);
        $this->assertSame(FinancialReceiptStatus::CANCELLED, $pendingBank->fresh()->status);
        $this->assertSame(0, (int) $pendingBank->fresh()->source_id);

        $audit = UnifiedAuditLog::where('action_type', 'payroll_record_deleted_permanently')->latest('id')->first();
        $this->assertNotNull($audit);
        $proofPaths = array_column($audit->payload['preserved_financial_proofs'] ?? [], 'path');
        $this->assertContains('proofs/bank-100.pdf', $proofPaths);
    }

    public function test_permanent_deletion_of_disbursed_payroll_archives_payment_and_approval_item_and_preserves_shared_request(): void
    {
        $this->seedTreasury($this->company->id, 10000);

        $otherUser = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
        $otherEmp = Employee::create([
            'user_id' => $otherUser->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'basic_salary' => 3000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        $payroll1 = $this->createManagedRecord('payroll', 4000, $this->employee, '2026-11-01');
        $payroll2 = $this->createManagedRecord('payroll', 3000, $otherEmp, '2026-11-01');

        $req = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll1->id, 'amount' => 4000, 'payment_method' => FinancialPaymentMethod::CASH->value],
            ['payroll_record_id' => $payroll2->id, 'amount' => 3000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-11', attemptKey: 'attempt:shared-req-1');

        $reviewed = FinancialApprovalService::approveByTreasury($req, $this->owner);
        $executed = FinancialApprovalService::approveByManager($reviewed, $this->owner);
        $this->assertSame(FinancialApprovalStatus::EXECUTED, $executed->status);
        $this->assertSame(3000.0, FinancialTreasuryService::balance($this->company->id));

        $payment1 = PayrollPayment::where('payroll_record_id', $payroll1->id)->firstOrFail();
        $item1 = FinancialApprovalRequestItem::where('payroll_record_id', $payroll1->id)->firstOrFail();
        $item2 = FinancialApprovalRequestItem::where('payroll_record_id', $payroll2->id)->firstOrFail();

        $preview = PayrollRecordDeletionService::preview([$payroll1->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(4000.0, $preview['company_impacts'][0]['incoming']);
        $this->assertSame(7000.0, $preview['company_impacts'][0]['balance_after']);

        PayrollRecordDeletionService::execute([$payroll1->id], 'Wrong payroll record', $this->superAdmin, $preview['fingerprint']);

        $this->assertDatabaseMissing('payroll_records', ['id' => $payroll1->id]);
        $this->assertDatabaseHas('payroll_records', ['id' => $payroll2->id]);
        $this->assertSame(7000.0, FinancialTreasuryService::balance($this->company->id));

        // Archived payment & approval item stay frozen with null payroll_record_id and snapshot.
        $payment1->refresh();
        $this->assertNull($payment1->payroll_record_id);
        $this->assertTrue($payment1->isArchivedDeletedPayrollSource());
        $this->assertSame($payroll1->record_number, $payment1->archivedPayrollSource()['record_number']);

        $item1->refresh();
        $this->assertNull($item1->payroll_record_id);
        $this->assertTrue($item1->isArchivedDeletedPayrollSource());
        $this->assertSame($payroll1->record_number, $item1->archivedPayrollSource()['record_number']);

        // Shared approval request totals & other employee's item remain untouched.
        $executed->refresh();
        $this->assertSame(7000.0, (float) $executed->total_amount);
        $this->assertThrows(fn () => $executed->delete(), ValidationException::class);
        $this->assertModelExists($executed);
        $this->assertModelExists($item1);
        $this->assertSame($payroll2->id, (int) $item2->fresh()->payroll_record_id);

        // Archived payment & item are immutable against edits, re-linking, and deletion.
        $this->assertThrows(fn () => $payment1->update(['payroll_record_id' => $payroll2->id]), ValidationException::class);
        $this->assertThrows(fn () => $payment1->delete(), ValidationException::class);
        $this->assertThrows(fn () => $item1->update(['payroll_record_id' => $payroll2->id]), ValidationException::class);
        $this->assertThrows(fn () => $item1->delete(), ValidationException::class);
    }

    public function test_pending_header_blocks_both_sides_even_when_its_item_is_cancelled(): void
    {
        $this->seedTreasury($this->company->id, 5000);
        $payroll = $this->createManagedRecord('payroll', 5000);
        $collection = $this->createManagedRecord('collection', 1000);
        PayrollDeductionSettlementService::reserve($collection, $payroll, 1000, 'ded-pending', $this->owner);
        $request = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 4000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-11', attemptKey: 'attempt:pending-header');
        $this->assertTrue($request->status->isPending());
        FinancialApprovalRequestItem::where('request_id', $request->id)
            ->update(['status' => FinancialApprovalItemStatus::CANCELLED->value]);

        foreach ([$payroll, $collection] as $record) {
            $preview = PayrollRecordDeletionService::preview([$record->id], $this->superAdmin);
            $this->assertContains('active_approval_request', array_column($preview['blockers'], 'code'));
            $this->assertThrows(
                fn () => PayrollRecordDeletionService::execute([$record->id], 'Pending header', $this->superAdmin, $preview['fingerprint']),
                ValidationException::class,
            );
        }
    }

    public function test_inactive_deduction_cannot_hide_an_active_link_on_either_side(): void
    {
        $payroll = $this->createManagedRecord('payroll', 5000);
        $collection = $this->createManagedRecord('collection', 1000);
        $key = 'ded-inconsistent';
        PayrollDeductionSettlementService::reserve($collection, $payroll, 1000, $key, $this->owner);
        $payMeta = $payroll->refresh()->metadata;
        $colMeta = $collection->refresh()->metadata;

        $payMeta['linked_collection_deductions'][$key]['status'] = 'cancelled';
        $payroll->updateQuietly(['metadata' => $payMeta]);
        $preview = PayrollRecordDeletionService::preview([$payroll->id], $this->superAdmin);
        $this->assertContains('invalid_deduction_link', array_column($preview['blockers'], 'code'));

        $colMeta['salary_deduction_allocations'][$key]['status'] = 'reversed';
        $collection->updateQuietly(['metadata' => $colMeta]);
        $this->assertTrue(PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin)['can_proceed']);

        $payMeta['linked_collection_deductions'][$key]['status'] = 'confirmed';
        $payroll->updateQuietly(['metadata' => $payMeta]);
        $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
        $this->assertContains('invalid_deduction_link', array_column($preview['blockers'], 'code'));
    }

    public function test_remaining_after_reversal_accounts_for_payment_above_the_reduced_net(): void
    {
        $this->seedTreasury($this->company->id, 10000);
        $payroll = $this->createManagedRecord('payroll', 5000);
        $collection = $this->createManagedRecord('collection', 1000);
        PayrollDeductionSettlementService::reserve($collection, $payroll, 1000, 'ded-overpaid', $this->owner);
        $request = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 4000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-11', attemptKey: 'attempt:overpaid');
        $reviewed = FinancialApprovalService::approveByTreasury($request, $this->owner);
        FinancialApprovalService::approveByManager($reviewed, $this->owner);

        // Reproduce a historical overpayment on the surviving payroll.
        PayrollPayment::where('payroll_record_id', $payroll->id)->update(['amount' => 4500]);
        PayrollRecord::whereKey($payroll->id)->update(['paid_amount' => 4500]);
        $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(500.0, $preview['surviving_counterparts'][0]['remaining_after']);
        PayrollRecordDeletionService::execute([$collection->id], 'Reverse deduction', $this->superAdmin, $preview['fingerprint']);
        $this->assertSame(500.0, (float) $payroll->fresh()->remaining_amount);
    }

    public function test_deduction_5000_payroll_1000_confirmed_deduction_4000_disbursement_single_and_paired_deletion(): void
    {
        $this->seedTreasury($this->company->id, 10000);

        // Scenario A: Delete collection alone -> surviving payroll remaining returns to 1000, paid stays 4000, treasury unchanged.
        $payrollA = $this->createManagedRecord('payroll', 5000, $this->employee, '2026-10-01');
        $collectionA = $this->createManagedRecord('collection', 1000, $this->employee, '2026-10-01');

        $dedKeyA = 'ded-req-a';
        PayrollDeductionSettlementService::reserve($collectionA, $payrollA, 1000, $dedKeyA, $this->owner);
        $reqA = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payrollA->id, 'amount' => 4000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-10', attemptKey: 'attempt:ded-a');
        $revA = FinancialApprovalService::approveByTreasury($reqA, $this->owner);
        FinancialApprovalService::approveByManager($revA, $this->owner);

        $this->assertSame(6000.0, FinancialTreasuryService::balance($this->company->id));
        $payrollA->refresh();
        $this->assertSame(4000.0, (float) $payrollA->paid_amount);
        $this->assertSame(0.0, (float) $payrollA->remaining_amount);

        $previewA = PayrollRecordDeletionService::preview([$collectionA->id], $this->superAdmin);
        $this->assertTrue($previewA['can_proceed']);
        $this->assertCount(1, $previewA['surviving_counterparts']);
        $this->assertSame(1000.0, $previewA['surviving_counterparts'][0]['remaining_after']);

        PayrollRecordDeletionService::execute([$collectionA->id], 'Delete collection only', $this->superAdmin, $previewA['fingerprint']);

        $this->assertDatabaseMissing('payroll_records', ['id' => $collectionA->id]);
        $this->assertSame(6000.0, FinancialTreasuryService::balance($this->company->id));
        $payrollA->refresh();
        $this->assertSame(4000.0, (float) $payrollA->paid_amount);
        $this->assertSame(1000.0, (float) $payrollA->remaining_amount);
        $this->assertSame('reversed', $payrollA->metadata['linked_collection_deductions'][$dedKeyA]['status']);
        $this->assertSame($collectionA->record_number, $payrollA->metadata['linked_collection_deductions'][$dedKeyA]['deleted_counterpart']['record_number']);

        // Scenario B: Delete BOTH collection and payroll together -> reverses deduction once & refunds only 4000.
        $payrollB = $this->createManagedRecord('payroll', 5000, $this->employee, '2026-09-01');
        $collectionB = $this->createManagedRecord('collection', 1000, $this->employee, '2026-09-01');

        PayrollDeductionSettlementService::reserve($collectionB, $payrollB, 1000, 'ded-req-b', $this->owner);
        $reqB = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payrollB->id, 'amount' => 4000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-09', attemptKey: 'attempt:ded-b');
        $revB = FinancialApprovalService::approveByTreasury($reqB, $this->owner);
        FinancialApprovalService::approveByManager($revB, $this->owner);

        $this->assertSame(2000.0, FinancialTreasuryService::balance($this->company->id));

        $previewB = PayrollRecordDeletionService::preview([$collectionB->id, $payrollB->id], $this->superAdmin);
        $this->assertTrue($previewB['can_proceed']);
        $this->assertSame(1, $previewB['counts']['deductions_to_reverse']);
        $this->assertSame(4000.0, $previewB['company_impacts'][0]['incoming']);

        PayrollRecordDeletionService::execute([$collectionB->id, $payrollB->id], 'Delete both records', $this->superAdmin, $previewB['fingerprint']);

        $this->assertDatabaseMissing('payroll_records', ['id' => $collectionB->id]);
        $this->assertDatabaseMissing('payroll_records', ['id' => $payrollB->id]);
        $this->assertSame(6000.0, FinancialTreasuryService::balance($this->company->id));

        $next = PayrollRecordDeletionService::preview([$payrollA->id], $this->superAdmin);
        $this->assertTrue($next['can_proceed']);
        PayrollRecordDeletionService::execute([$payrollA->id], 'Delete surviving payroll', $this->superAdmin, $next['fingerprint']);
        $this->assertModelMissing($payrollA);
        $this->assertSame(10000.0, FinancialTreasuryService::balance($this->company->id));
    }

    public function test_cancelled_reservation_does_not_prevent_later_deletion_of_collection(): void
    {
        $payroll = $this->createManagedRecord('payroll', 5000);
        $collection = $this->createManagedRecord('collection', 1000);
        PayrollDeductionSettlementService::reserve($collection, $payroll, 500, 'reserve-first', $this->owner);

        foreach ([$payroll, $collection] as $record) {
            $preview = PayrollRecordDeletionService::preview([$record->id], $this->superAdmin);
            $this->assertTrue($preview['can_proceed']);
            PayrollRecordDeletionService::execute([$record->id], 'Remove in sequence', $this->superAdmin, $preview['fingerprint']);
            $this->assertModelMissing($record);
        }
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));
    }

    public function test_missing_payment_request_key_blocks_both_request_and_ledger_matching(): void
    {
        $this->seedTreasury($this->company->id, 5000);
        $record = $this->createManagedRecord('payroll', 1000);
        $request = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $record->id, 'amount' => 1000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-11', attemptKey: 'missing-payment-key');
        FinancialApprovalService::approveByManager(FinancialApprovalService::approveByTreasury($request, $this->owner), $this->owner);
        $payment = $record->payments()->firstOrFail();
        $meta = $payment->metadata;
        unset($meta['request_key']);
        $payment->metadata = $meta;
        $payment->saveQuietly();
        $this->assertBlocked($record, 'unresolved_payroll_transfer');
        $this->assertBlocked($record, 'invalid_treasury_transaction');
        $this->assertSame(4000.0, FinancialTreasuryService::balance($this->company->id));
    }

    public function test_employee_force_delete_cannot_cascade_to_archived_direct_payment(): void
    {
        $record = $this->createManagedRecord('payroll', 1000);
        $payment = PayrollPayment::withoutEvents(fn () => PayrollPayment::create([
            'company_id' => $record->company_id, 'employee_id' => $record->employee_id,
            'payroll_record_id' => null, 'payment_date' => now(), 'amount' => 1000,
            'payment_method' => 'cash', 'metadata' => ['deleted_source' => ['record_id' => $record->id]],
        ]));
        $this->employee->delete();
        $this->assertSoftDeleted($this->employee);
        $this->assertThrows(fn () => $this->employee->forceDelete(), ValidationException::class);
        $this->assertModelExists($payment);
        $this->assertSoftDeleted($this->employee);
    }

    public function test_modal_reuses_preview_but_execution_rechecks_changed_data(): void
    {
        $this->actingAs($this->superAdmin);
        $record = $this->createManagedRecord('payroll', 1000);
        $action = PayrollRecordDeletionActions::makeSingleAction()->record($record);
        $first = $action->getModalContent()->getData()['preview'];
        $record->update(['notes' => 'Changed after opening']);
        $second = $action->getModalContent()->getData()['preview'];
        $this->assertSame($first['fingerprint'], $second['fingerprint']);
        $this->assertThrows(fn () => PayrollRecordDeletionService::execute(
            [$record->id], 'Stale preview', $this->superAdmin, $first['fingerprint']
        ), ValidationException::class);
        $this->assertModelExists($record);
    }

    public function test_incoming_payment_reversal_runs_before_outgoing_handover_reversal_on_zero_balance(): void
    {
        $this->seedTreasury($this->company->id, 2000);

        $payroll = $this->createManagedRecord('payroll', 2000, $this->employee, '2026-08-01');
        $req = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 2000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-08', attemptKey: 'attempt:zero-net');
        $rev = FinancialApprovalService::approveByTreasury($req, $this->owner);
        FinancialApprovalService::approveByManager($rev, $this->owner);
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));

        // Now collect + hand over 2000, then spend 2000 elsewhere so balance is 0 while payroll (+2000) and handover (-2000) net to 0.
        $collection = $this->createManagedRecord('collection', 2000, $this->employee, '2026-08-01');
        $receipt = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $collection->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 2000,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'collector_employee_id' => $this->employee->id,
        ], $this->owner);
        $handover = CashHandoverService::request([$receipt->id => 2000], [
            'request_key' => CashHandoverService::newRequestKey(),
        ], $this->owner);
        $sig = CashHandoverService::signatureCodeForDelivery($handover, $this->owner);
        CashHandoverService::confirm($handover, [
            'confirmation_key' => CashHandoverService::newConfirmationKey(),
            'signature_code' => $sig,
            'confirmed_amounts' => [$receipt->id => 2000],
        ], $this->owner);

        FinancialTreasuryService::post(
            companyId: $this->company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 2000,
            description: 'External expense',
        );
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));

        $preview = PayrollRecordDeletionService::preview([$collection->id, $payroll->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(2000.0, $preview['company_impacts'][0]['incoming']);
        $this->assertSame(2000.0, $preview['company_impacts'][0]['outgoing']);
        $this->assertSame(0.0, $preview['company_impacts'][0]['balance_after']);

        PayrollRecordDeletionService::execute([$collection->id, $payroll->id], 'INCOMING before OUTGOING', $this->superAdmin, $preview['fingerprint']);

        $this->assertDatabaseMissing('payroll_records', ['id' => $payroll->id]);
        $this->assertDatabaseMissing('payroll_records', ['id' => $collection->id]);
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));
    }

    public function test_hard_blockers_block_preview_and_execute_without_cross_company_netting(): void
    {
        // 1. Legacy deduction link (metadata.linked_payroll_deductions) on managed record.
        $legacyDed = $this->createManagedRecord('collection', 500, $this->employee, '2026-07-01');
        $meta = $legacyDed->metadata;
        $meta['linked_payroll_deductions'] = [['amount' => 500]];
        $legacyDed->metadata = $meta;
        $legacyDed->saveQuietly();

        $previewLegacy = PayrollRecordDeletionService::preview([$legacyDed->id], $this->superAdmin);
        $this->assertTrue($previewLegacy['has_blockers']);
        $this->assertContains('legacy_deduction_link', array_column($previewLegacy['blockers'], 'code'));

        // 2. Unmanaged legacy record with paid_amount > 0.
        $unmanaged = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-06-01',
            'record_date' => '2026-06-25',
            'net_amount' => 1000,
            'paid_amount' => 500,
            'remaining_amount' => 500,
            'payment_status' => PaymentStatus::PARTIALLY_PAID,
        ]);
        $previewUnmanaged = PayrollRecordDeletionService::preview([$unmanaged->id], $this->superAdmin);
        $this->assertContains('legacy_unsupported_state', array_column($previewUnmanaged['blockers'], 'code'));

        // 3. Linked installment payments.
        $instType = InstallmentType::create(['name' => 'Loan', 'category' => 'advances', 'status' => 'active']);
        $installment = Installment::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'installment_type_id' => $instType->id,
            'total_amount' => 1000,
            'remaining_amount' => 500,
            'monthly_amount' => 500,
            'months_count' => 2,
            'start_due_date' => '2026-05-01',
            'status' => InstallmentStatus::OPEN,
        ]);
        $instRec = $this->createManagedRecord('payroll', 2000, $this->employee, '2026-05-01');
        DB::table('installment_payments')->insert([
            'installment_id' => $installment->id,
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'payroll_record_id' => $instRec->id,
            'payment_source' => 'payroll_deduction',
            'amount' => 500,
            'payment_date' => '2026-05-25',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $previewInst = PayrollRecordDeletionService::preview([$instRec->id], $this->superAdmin);
        $this->assertContains('linked_installment_payments', array_column($previewInst['blockers'], 'code'));

        // 4. Shared handover (partial selection blocked).
        $emp2User = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
        $emp2 = Employee::create([
            'user_id' => $emp2User->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'basic_salary' => 3000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $col1 = $this->createManagedRecord('collection', 400, $this->employee, '2026-04-01');
        $col2 = $this->createManagedRecord('collection', 600, $emp2, '2026-04-01');
        $r1 = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $col1->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 400,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'collector_employee_id' => $this->employee->id,
        ], $this->owner);
        $r2 = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $col2->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 600,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'collector_employee_id' => $this->employee->id,
        ], $this->owner);
        CashHandoverService::request([$r1->id => 400, $r2->id => 600], [
            'request_key' => CashHandoverService::newRequestKey(),
        ], $this->owner);

        $previewShared = PayrollRecordDeletionService::preview([$col1->id], $this->superAdmin);
        $this->assertContains('shared_handover', array_column($previewShared['blockers'], 'code'));

        // Selecting BOTH together clears the shared_handover blocker.
        $previewBoth = PayrollRecordDeletionService::preview([$col1->id, $col2->id], $this->superAdmin);
        $this->assertFalse($previewBoth['has_blockers']);

        // 5. Two companies: Company B has insufficient treasury balance even though Company A has large surplus.
        $companyB = Company::create(['trade_name' => 'Beta Co', 'legal_name' => 'Beta LLC', 'status' => 'active']);
        $empBUser = User::factory()->create(['user_type' => 'owner', 'status' => 'active']);
        Owner::create(['user_id' => $empBUser->id, 'company_id' => $companyB->id]);
        $empB = Employee::create([
            'user_id' => $empBUser->id,
            'company_id' => $companyB->id,
            'basic_salary' => 3000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $empBUser->givePermissionTo(['record_service_receipt', 'confirm_service_receipt']);

        $this->seedTreasury($this->company->id, 50000);
        $colB = $this->createManagedRecord('collection', 1000, $empB, '2026-04-01');
        $bankB = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $colB->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 1000,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
        ], $empBUser);
        FinancialReceiptService::confirm($bankB, [
            'destination_type' => 'company_bank',
            'destination_reference' => 'IBAN-B',
            'reference_number' => 'REF-B-1',
            'proof_path' => 'proofs/b.pdf',
        ], $empBUser);
        FinancialTreasuryService::post(
            companyId: $companyB->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 900,
            description: 'Spend Beta cash',
        );

        $previewNoNetting = PayrollRecordDeletionService::preview([$col1->id, $col2->id, $colB->id], $this->superAdmin);
        $this->assertContains('insufficient_treasury_balance', array_column($previewNoNetting['blockers'], 'code'));
    }

    public function test_fingerprint_tracks_salary_components_even_when_net_and_timestamp_are_unchanged(): void
    {
        $this->freezeTime();
        $record = $this->createManagedRecord('payroll', 5000);
        $original = PayrollRecordDeletionService::preview([$record->id], $this->superAdmin);

        foreach (['basic_salary', 'additional_amount', 'deduction_amount'] as $field) {
            // Change just one stored component to isolate its contribution to the fingerprint.
            DB::table('payroll_records')->where('id', $record->id)->increment($field, 1);
            $changed = PayrollRecordDeletionService::preview([$record->id], $this->superAdmin);
            $this->assertNotSame($original['fingerprint'], $changed['fingerprint'], $field);
            DB::table('payroll_records')->where('id', $record->id)->decrement($field, 1);
        }
        $this->assertSame($original['fingerprint'], PayrollRecordDeletionService::preview([$record->id], $this->superAdmin)['fingerprint']);
    }

    public function test_payment_linked_item_outside_the_selected_records_affects_the_fingerprint(): void
    {
        $this->freezeTime();
        $this->seedTreasury($this->company->id, 5000);
        $payroll = $this->createManagedRecord('payroll', 1000);
        $other = $this->createManagedRecord('payroll', 1000, $this->employee, '2026-10-01');
        $request = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 1000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-11', attemptKey: 'attempt:external-item');
        $reviewed = FinancialApprovalService::approveByTreasury($request, $this->owner);
        FinancialApprovalService::approveByManager($reviewed, $this->owner);

        $external = FinancialApprovalRequestItem::where('request_id', $request->id)->firstOrFail()->replicate();
        $external->payroll_record_id = $other->id;
        $external->idempotency_key = 'external-history';
        $external->status = FinancialApprovalItemStatus::CANCELLED;
        $external->saveOrFail();
        $preview = PayrollRecordDeletionService::preview([$payroll->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);

        $external->update(['proof_path' => 'proofs/updated.pdf']);
        $changed = PayrollRecordDeletionService::preview([$payroll->id], $this->superAdmin);
        $this->assertNotSame($preview['fingerprint'], $changed['fingerprint']);
        $this->assertThrows(
            fn () => PayrollRecordDeletionService::execute([$payroll->id], 'Stale payment link', $this->superAdmin, $preview['fingerprint']),
            ValidationException::class,
        );
        $this->assertModelExists($payroll);
    }

    public function test_batch_size_limit_fingerprint_mismatch_and_record_number_non_reuse(): void
    {
        $this->freezeTime();
        config()->set('payroll.permanent_deletion.max_batch_size', 2);

        $r1 = $this->createManagedRecord('collection', 100, $this->employee, '2026-01-01');
        $r2 = $this->createManagedRecord('collection', 200, $this->employee, '2026-02-01');
        $r3 = $this->createManagedRecord('collection', 300, $this->employee, '2026-03-01');

        // Exceeding batch limit (3 > 2) must reject before loading dependents.
        $this->assertThrows(
            fn () => PayrollRecordDeletionService::preview([$r1->id, $r2->id, $r3->id], $this->superAdmin),
            ValidationException::class,
        );

        // Duplicates collapse to 2 unique IDs -> allowed.
        $preview = PayrollRecordDeletionService::preview([$r1->id, $r1->id, $r2->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);

        // Stale fingerprint after mutation must reject.
        $r1->update(['notes' => 'Changed after preview']);
        $this->assertThrows(
            fn () => PayrollRecordDeletionService::execute([$r1->id, $r2->id], 'Stale attempt', $this->superAdmin, $preview['fingerprint']),
            ValidationException::class,
        );

        // Re-preview and delete, then ensure retired record_number is never reused (even in same transaction/cache).
        $retiredNumber = $r1->record_number;
        $freshPreview = PayrollRecordDeletionService::preview([$r1->id], $this->superAdmin);
        PayrollRecordDeletionService::execute([$r1->id], 'Valid deletion', $this->superAdmin, $freshPreview['fingerprint']);

        $newRecord = $this->createManagedRecord('collection', 150, $this->employee, '2026-01-01');
        $this->assertNotSame($retiredNumber, $newRecord->record_number);
    }

    public function test_plan_1_normal_collection_deletion_remains_isolated_and_parent_company_deletion_protects_archive(): void
    {
        $this->seedTreasury($this->company->id, 5000);
        $payroll = $this->createManagedRecord('payroll', 1000, $this->employee, '2026-03-01');
        $req = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 1000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-03', attemptKey: 'attempt:archive-co');
        $rev = FinancialApprovalService::approveByTreasury($req, $this->owner);
        FinancialApprovalService::approveByManager($rev, $this->owner);

        $preview = PayrollRecordDeletionService::preview([$payroll->id], $this->superAdmin);
        PayrollRecordDeletionService::execute([$payroll->id], 'Archive check', $this->superAdmin, $preview['fingerprint']);

        // CompanyDeletionService must refuse deleting a company that has archived payroll_payments / approval items (Section 2.1).
        $this->assertTrue(CompanyDeletionService::hasLinkedRecords($this->company));
        $this->assertFalse(CompanyDeletionService::deleteIfEmpty($this->company));

        // Plan 1 normal deletion of rejected bank transfer collection continues working independently.
        $col = $this->createManagedRecord('collection', 500, $this->employee, '2026-03-01');
        $pending = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $col->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 500,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
        ], $this->owner);
        FinancialReceiptService::rejectPayrollBankTransfer($col, $pending->id, 'Wrong transfer', $this->owner);

        $this->assertTrue(PayrollCollectionDeletionService::delete($col->fresh(), $this->owner));
        $this->assertDatabaseMissing('payroll_records', ['id' => $col->id]);
        $this->assertSame(0, (int) $pending->fresh()->source_id);
    }

    public function test_migration_down_blocks_rollback_when_archived_null_rows_exist(): void
    {
        $this->seedTreasury($this->company->id, 5000);
        $payroll = $this->createManagedRecord('payroll', 1000, $this->employee, '2026-02-01');
        $req = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 1000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-02', attemptKey: 'attempt:mig-down');
        $rev = FinancialApprovalService::approveByTreasury($req, $this->owner);
        FinancialApprovalService::approveByManager($rev, $this->owner);

        $preview = PayrollRecordDeletionService::preview([$payroll->id], $this->superAdmin);
        PayrollRecordDeletionService::execute([$payroll->id], 'Create archived null row', $this->superAdmin, $preview['fingerprint']);

        $migration = require database_path('migrations/2026_12_29_170000_make_payroll_record_fk_nullable_on_payments_and_approval_items.php');

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_missing_deduction_on_the_selected_side_blocks_deletion_in_both_directions(): void
    {
        $payroll = $this->createManagedRecord('payroll', 5000);
        $collection = $this->createManagedRecord('collection', 1000);
        PayrollDeductionSettlementService::reserve($collection, $payroll, 1000, 'orphan', $this->owner);

        foreach ([[$payroll, 'linked_collection_deductions'], [$collection, 'salary_deduction_allocations']] as [$selected, $map]) {
            $original = $selected->refresh()->metadata;
            $meta = $original;
            unset($meta[$map]);
            $selected->updateQuietly(['metadata' => $meta]);
            $this->assertBlocked($selected, 'invalid_deduction_link');
            $selected->updateQuietly(['metadata' => $original]);
        }

        $preview = PayrollRecordDeletionService::preview([$payroll->id], $this->superAdmin);
        $this->assertSame(1, $preview['counts']['deductions_to_cancel']);
        PayrollRecordDeletionService::execute([$payroll->id], 'Cancel reservation', $this->superAdmin, $preview['fingerprint']);
        $this->assertSame('cancelled', $collection->fresh()->metadata['salary_deduction_allocations']['orphan']['status']);
    }

    public function test_vetoed_archive_and_audit_roll_back_all_documents_balances_and_numbers(): void
    {
        [$collection, $receipt, $handover, $suspenseId] = $this->createHandoverWithSurplus();
        $payroll = $this->createManagedRecord('payroll', 1000);
        $request = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 1000, 'payment_method' => 'cash'],
        ], $this->owner, '2026-11', attemptKey: 'attempt:rollback');
        FinancialApprovalService::approveByManager(FinancialApprovalService::approveByTreasury($request, $this->owner), $this->owner);
        $payment = PayrollPayment::where('payroll_record_id', $payroll->id)->firstOrFail();
        $item = $request->items()->firstOrFail();
        $ids = [$collection->id, $payroll->id];
        $preview = PayrollRecordDeletionService::preview($ids, $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $before = PayrollRecord::deletedRecordNumbersForCompany($this->company->id);
        $movements = TreasuryTransaction::count();
        $stage = null;
        PayrollPayment::saving(static function ($row) use (&$stage) {
            if ($stage === 'payment' && $row->payroll_record_id === null) {
                return false;
            }
        });
        FinancialApprovalRequestItem::saving(static function ($row) use (&$stage) {
            if ($stage === 'item' && $row->payroll_record_id === null) {
                return false;
            }
        });
        PayrollRecord::deleting(static function ($row) use (&$stage, $payroll) {
            if ($stage === 'delete' && $row->is($payroll)) {
                return false;
            }
        });
        FinancialReceipt::saving(static function ($row) use (&$stage) {
            if ($stage === 'receipt' && (int) $row->source_id === 0) {
                return false;
            }
        });
        UnifiedAuditLog::creating(static function ($row) use (&$stage, $payroll) {
            if ($stage === 'audit' && $row->action_type === 'payroll_record_deleted_permanently'
                && (int) $row->auditable_id === (int) $payroll->id) {
                return false;
            }
        });

        foreach (['payment', 'item', 'delete', 'receipt', 'audit'] as $stage) {
            try {
                PayrollRecordDeletionService::execute($ids, 'Test rollback', $this->superAdmin, $preview['fingerprint']);
                $this->fail("The $stage veto was ignored.");
            } catch (ValidationException $e) {
                $key = $stage === 'delete' ? 'delete_failed' : 'write_failed';
                $this->assertSame(__('finance.payroll_records.permanent_deletion.errors.'.$key), $e->getMessage());
            }
            $this->assertModelExists($payroll);
            $this->assertModelExists($collection);
            $this->assertSame($collection->id, (int) $receipt->fresh()->source_id);
            $this->assertSame(FinancialReceiptStatus::CONFIRMED, $receipt->fresh()->status);
            $this->assertSame(FinancialHandoverStatus::CONFIRMED, $handover->fresh()->status);
            $this->assertSame('pending', UnifiedSuspenseAmount::findOrFail($suspenseId)->status);
            $this->assertSame($payroll->id, (int) $payment->fresh()->payroll_record_id);
            $this->assertSame($payroll->id, (int) $item->fresh()->payroll_record_id);
            $this->assertSame($movements, TreasuryTransaction::count());
            $this->assertSame(50.0, FinancialTreasuryService::balance($this->company->id));
            $this->assertDatabaseMissing('unified_audit_logs', ['action_type' => 'payroll_record_deleted_permanently']);
            $this->assertSame($before, PayrollRecord::deletedRecordNumbersForCompany($this->company->id));
            $this->assertFalse(PayrollRecordDeletionService::isAuthorizedDeletionInProgress($payroll->id));
            $this->assertFalse(PayrollRecordDeletionService::isAuthorizedReceiptArchivingInProgress($receipt->id));
        }
        $stage = null;
        $result = PayrollRecordDeletionService::execute($ids, 'Retry', $this->superAdmin, $preview['fingerprint']);
        $this->assertSame(2, $result['deleted_count']);
    }

    public function test_changed_handover_item_and_ledger_balance_require_a_new_preview(): void
    {
        [$collection, , $handover, $suspenseId] = $this->createHandoverWithSurplus();
        $ids = [$collection->id];
        $preview = PayrollRecordDeletionService::preview($ids, $this->superAdmin);
        $handover->items()->update(['updated_at' => now()->addSeconds(10)]);
        $changed = PayrollRecordDeletionService::preview($ids, $this->superAdmin);
        $this->assertNotSame($preview['fingerprint'], $changed['fingerprint']);
        $this->assertThrows(fn () => PayrollRecordDeletionService::execute($ids, 'Stale', $this->superAdmin, $preview['fingerprint']), ValidationException::class);
        $this->seedTreasury($this->company->id, 100);
        $this->assertThrows(fn () => PayrollRecordDeletionService::execute($ids, 'Stale', $this->superAdmin, $changed['fingerprint']), ValidationException::class);
        UnifiedSuspenseAmount::whereKey($suspenseId)->update(['status' => 'allocated']);
        $this->assertBlocked($collection, 'allocated_suspense_amount');
    }

    public function test_previously_reversed_receipt_and_compensation_are_archived_once(): void
    {
        [$collection, $receipt] = $this->createCashCollection();
        FinancialReceiptService::reverse($receipt, 'Prior reversal', $this->owner);
        $payroll = $this->createManagedRecord('payroll', 2000);
        $meta = $payroll->metadata;
        $meta['compensation_allocations'] = [['status' => 'confirmed', 'minutes' => 90]];
        $payroll->updateQuietly(['metadata' => $meta]);
        $ids = [$payroll->id, $collection->id];
        $preview = PayrollRecordDeletionService::preview($ids, $this->superAdmin);
        $this->assertSame(0, $preview['counts']['receipts_to_reverse']);
        PayrollRecordDeletionService::execute($ids, 'Previously reversed', $this->superAdmin, $preview['fingerprint']);
        $this->assertTrue($receipt->fresh()->isArchivedDeletedPayrollSource());
        $this->assertSame(0, TreasuryTransaction::count());
        $payload = UnifiedAuditLog::where('action_type', 'payroll_record_deleted_permanently')
            ->where('auditable_id', $payroll->id)->firstOrFail()->payload;
        $this->assertSame('confirmed', $payload['compensation_allocations_before'][0]['status']);
        $this->assertSame('reversed', $payload['compensation_allocations_after'][0]['status']);
    }

    public function test_blockers_for_inconsistent_transfers_balances_and_missing_fingerprints(): void
    {
        $r = $this->createManagedRecord('payroll', 1000);
        $this->assertThrows(fn () => PayrollRecordDeletionService::execute([$r->id], 'No preview', $this->superAdmin, null), ValidationException::class);
        $this->assertThrows(fn () => PayrollRecordDeletionService::preview([$r->id, 0], $this->superAdmin), ValidationException::class);
        $r->updateQuietly(['paid_amount' => 1]);
        $this->assertBlocked($r, 'paid_amount_mismatch');
        $meta = $r->metadata;
        $meta['pending_bank_transfers'] = ['old' => ['status' => 'pending']];
        $r->updateQuietly(['paid_amount' => 0, 'metadata' => $meta]);
        $this->assertBlocked($r, 'unresolved_payroll_transfer');
    }

    private function assertBlocked(PayrollRecord $record, string $code): void
    {
        $preview = PayrollRecordDeletionService::preview([$record->id], $this->superAdmin);
        $this->assertContains($code, array_column($preview['blockers'], 'code'));
        $this->assertThrows(
            fn () => PayrollRecordDeletionService::execute([$record->id], 'Blocked', $this->superAdmin, $preview['fingerprint']),
            ValidationException::class,
        );
        $this->assertModelExists($record);
    }

    private function createManagedRecord(
        string $operationType,
        float $netAmount,
        ?Employee $employee = null,
        string $month = '2026-11-01',
    ): PayrollRecord {
        $emp = $employee ?? $this->employee;

        $record = PayrollRecord::create([
            'company_id' => $emp->company_id,
            'employee_id' => $emp->id,
            'operation_type' => $operationType,
            'payroll_month' => $month,
            'record_date' => now()->toDateString(),
            'basic_salary' => $operationType === 'payroll' ? $netAmount : 0,
            'net_amount' => $netAmount,
            'paid_amount' => 0,
            'remaining_amount' => $netAmount,
            'payment_status' => PaymentStatus::UNPAID,
        ]);

        return PayrollRecordFinancialService::ensureManaged($record, $this->superAdmin);
    }

    private function seedTreasury(int $companyId, float $amount): TreasuryTransaction
    {
        return FinancialTreasuryService::post(
            companyId: $companyId,
            direction: FinancialCashDirection::INCOMING,
            amount: $amount,
            description: 'Opening balance',
        );
    }
}
