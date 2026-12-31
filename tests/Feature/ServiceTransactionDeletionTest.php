<?php

namespace Tests\Feature;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialDisbursementStatus;
use App\Enums\FinancialDisbursementType;
use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Models\Branch;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Employee;
use App\Models\FinancialDisbursement;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedBatchDepositItem;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialDisbursementService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Operations\OperationsSettlementService;
use App\Services\ServiceTransactions\ServiceTransactionDeletionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ServiceTransactionDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $staffUser;

    private Employee $employee;

    private Company $company;

    private Service $service;

    public function createApplication()
    {
        $database = dirname(__DIR__, 2).'/storage/framework/testing/service_transaction_deletion.sqlite';

        if (! is_dir(dirname($database))) {
            mkdir(dirname($database), 0777, true);
        }

        if (! file_exists($database)) {
            touch($database);
        }

        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $database;
        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE='.$database);

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['trade_name' => 'Alpha Co']);
        $branch = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'Main Branch',
            'branch_code' => 'B1',
        ]);

        $this->superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'super@example.test',
            'password' => bcrypt('password'),
            'user_type' => 'super_admin',
            'status' => 'active',
        ]);

        $this->employee = Employee::create([
            'user_id' => $this->superAdmin->id,
            'company_id' => $this->company->id,
            'branch_id' => $branch->id,
        ]);

        $this->staffUser = User::create([
            'name' => 'Staff User',
            'email' => 'staff@example.test',
            'password' => bcrypt('password'),
            'user_type' => 'employee',
            'status' => 'active',
        ]);

        Employee::create([
            'user_id' => $this->staffUser->id,
            'company_id' => $this->company->id,
            'branch_id' => $branch->id,
        ]);

        $deletePerm = Permission::findOrCreate('delete_service_transaction', 'web');
        $this->staffUser->givePermissionTo($deletePerm);

        $this->service = Service::create([
            'company_id' => $this->company->id,
            'name' => 'Gov Renewal',
            'price' => 1000,
            'default_gov_fee' => 1000,
        ]);

        $this->actingAs($this->superAdmin);
    }

    private function createManagedTransaction(float $total = 1000.0, float $govFee = 1000.0): ServiceTransaction
    {
        return ServiceTransaction::create([
            'company_id' => $this->company->id,
            'service_id' => $this->service->id,
            'scope_type' => 'internal',
            'service_target' => 'company',
            'total_amount' => $total,
            'executed_by' => $this->employee->id,
            'metadata' => [
                'cost_bearer' => 'client_paid',
                'gov_fee_expected' => $govFee,
            ],
        ]);
    }

    private function confirmHandover(CashHandover $handover): CashHandover
    {
        $signature = CashHandoverService::signatureCodeForDelivery($handover, $this->superAdmin);

        return CashHandoverService::confirm($handover, [
            'confirmation_key' => CashHandoverService::newConfirmationKey(),
            'signature_code' => $signature,
        ], $this->superAdmin);
    }

    public function test_only_active_super_admin_can_preview_or_execute_permanent_deletion(): void
    {
        $tx = $this->createManagedTransaction(500);

        $this->assertFalse(Gate::forUser($this->staffUser)->allows('deletePermanently', ServiceTransaction::class));

        try {
            ServiceTransactionDeletionService::preview([$tx->id], $this->staffUser);
            $this->fail('Staff user should not be allowed to preview permanent deletion.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $inactiveSuper = User::create([
            'name' => 'Inactive Super',
            'email' => 'inactive-super@example.test',
            'password' => bcrypt('password'),
            'user_type' => 'super_admin',
            'status' => 'inactive',
        ]);

        $this->assertFalse(Gate::forUser($inactiveSuper)->allows('deletePermanently', ServiceTransaction::class));

        // Preview as active super admin, then deactivate before execute.
        $preview = ServiceTransactionDeletionService::preview([$tx->id], $this->superAdmin);
        $this->superAdmin->update(['status' => 'inactive']);

        try {
            ServiceTransactionDeletionService::execute(
                [$tx->id],
                'Test revocation',
                $this->superAdmin,
                $preview['fingerprint'],
            );
            $this->fail('Deactivated super admin should be blocked on execute.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertDatabaseHas('service_transactions', ['id' => $tx->id]);
    }

    public function test_direct_model_delete_still_blocked_when_financial_records_exist(): void
    {
        $tx = $this->createManagedTransaction(1000);

        FinancialReceiptService::record($tx, [
            'amount' => 1000,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'payer_name' => 'Client A',
        ], $this->superAdmin);

        $this->expectException(ValidationException::class);
        $tx->delete();
    }

    public function test_posted_bank_receipt_and_direct_disbursement_reverse_in_safe_order_with_exact_net_delta(): void
    {
        Notification::fake();

        $tx = $this->createManagedTransaction(1000, 1000);

        // Bank receipt +1,000 confirmed -> treasury balance = 1,000.
        $receipt = FinancialReceiptService::record($tx, [
            'amount' => 1000,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'reference_number' => 'BNK-1000-A',
            'proof_path' => 'proofs/bank-1000.pdf',
            'destination_type' => 'company_account',
            'destination_reference' => 'SA001234',
            'confirm' => true,
        ], $this->superAdmin);

        // Direct disbursement -300 -> treasury balance = 700 (tight! Reversing 1,000 first would fail!).
        $disbursement = FinancialDisbursementService::record($tx, [
            'disbursement_type' => FinancialDisbursementType::TREASURY_DIRECT->value,
            'amount' => 300,
            'reference_number' => 'GOV-300',
            'request_key' => FinancialDisbursementService::newRequestKey(),
        ], $this->superAdmin);

        $this->assertSame(700.0, FinancialTreasuryService::balance($this->company->id));

        $preview = ServiceTransactionDeletionService::preview([$tx->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(-700.0, $preview['company_impacts'][$this->company->id]['treasury_delta']);

        Notification::fake();

        $result = ServiceTransactionDeletionService::execute(
            [$tx->id],
            'Duplicate test transaction',
            $this->superAdmin,
            $preview['fingerprint'],
        );

        $this->assertSame(1, $result['deleted_count']);
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));
        $this->assertDatabaseMissing('service_transactions', ['id' => $tx->id]);

        // Reversed financial documents remain preserved with reversal treasury IDs.
        $receipt->refresh();
        $disbursement->refresh();
        $this->assertSame(FinancialReceiptStatus::REVERSED, $receipt->status);
        $this->assertNotEmpty($receipt->metadata['reversal_treasury_transaction_id'] ?? null);
        $this->assertTrue($disbursement->isReversed());
        $this->assertNotEmpty($disbursement->metadata['reversal_treasury_transaction_id'] ?? null);

        // Immutable audit log preserved with full payload even after FK becomes null.
        $auditLog = UnifiedAuditLog::query()->where('action_type', 'service_transaction_deleted_permanently')->first();
        $this->assertNotNull($auditLog);
        $this->assertNull($auditLog->service_transaction_id);
        $this->assertSame($tx->transaction_number, $auditLog->payload['transaction_number']);
        $this->assertSame(-700.0, (float) $auditLog->payload['treasury_delta']);

        // No intermediate notifications sent during bulk deletion.
        Notification::assertNothingSent();

        // Any subsequent financial action on a deleted source is cleanly rejected (ValidationException, not 404).
        $this->expectException(ValidationException::class);
        FinancialReceiptService::sourceTransaction($receipt);
    }

    public function test_unhanded_cash_receipt_has_zero_treasury_delta_and_reduces_custody(): void
    {
        $tx = $this->createManagedTransaction(1000, 0);

        $receipt = FinancialReceiptService::record($tx, [
            'amount' => 1000,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'payer_name' => 'Walk-in Client',
        ], $this->superAdmin);

        $preview = ServiceTransactionDeletionService::preview([$tx->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(0.0, $preview['company_impacts'][$this->company->id]['treasury_delta']);
        $this->assertSame(-1000.0, $preview['company_impacts'][$this->company->id]['custody_delta']);

        ServiceTransactionDeletionService::execute(
            [$tx->id],
            'Entered by mistake',
            $this->superAdmin,
            $preview['fingerprint'],
        );

        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));
        $this->assertSame(FinancialReceiptStatus::REVERSED, $receipt->refresh()->status);
        $this->assertDatabaseMissing('service_transactions', ['id' => $tx->id]);
    }

    public function test_pending_receipt_and_open_personal_claim_and_deficiency_task_are_cancelled_and_closed(): void
    {
        // Seed treasury with 1,000 so reimbursement payment can be made.
        FinancialTreasuryService::post(
            companyId: $this->company->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 1000,
            description: 'Opening balance',
        );

        $tx = $this->createManagedTransaction(1000, 1000);
        $autoDebtId = $tx->metadata['auto_debt_id'] ?? null;

        // Pending unconfirmed bank receipt.
        $pendingReceipt = FinancialReceiptService::record($tx, [
            'amount' => 400,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'reference_number' => 'PEND-400',
        ], $this->superAdmin);

        // Personal claim approved and partially reimbursed (200 of 500).
        $claim = FinancialDisbursementService::record($tx, [
            'disbursement_type' => FinancialDisbursementType::EMPLOYEE_PERSONAL->value,
            'amount' => 500,
            'reference_number' => 'PERS-500',
            'paid_by_employee_id' => $this->employee->id,
            'receipt_proof' => 'proofs/personal.pdf',
            'request_key' => FinancialDisbursementService::newRequestKey(),
        ], $this->superAdmin);

        FinancialDisbursementService::approve($claim, $this->superAdmin);

        $payment = FinancialDisbursementService::pay($claim, [
            'amount' => 200,
            'request_key' => FinancialDisbursementService::newRequestKey('pay'),
        ], $this->superAdmin);

        // Open deficiency task.
        $task = UnifiedDeficiencyTask::create([
            'company_id' => $this->company->id,
            'service_transaction_id' => $tx->id,
            'deficiency_type' => 'missing_proof',
            'title' => 'Missing proof',
            'status' => 'open',
        ]);

        $this->assertSame(800.0, FinancialTreasuryService::balance($this->company->id));

        $preview = ServiceTransactionDeletionService::preview([$tx->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(200.0, $preview['company_impacts'][$this->company->id]['treasury_delta']);

        ServiceTransactionDeletionService::execute(
            [$tx->id],
            'Cancelled service request',
            $this->superAdmin,
            $preview['fingerprint'],
        );

        $this->assertSame(1000.0, FinancialTreasuryService::balance($this->company->id));
        $this->assertSame(FinancialReceiptStatus::CANCELLED, $pendingReceipt->refresh()->status);
        $this->assertTrue($payment->refresh()->isReversed());
        $this->assertSame(FinancialDisbursementStatus::CANCELLED, $claim->refresh()->status);
        $this->assertSame(0, FinancialDisbursement::openClaims()->whereKey($claim->id)->count());
        $this->assertSame('resolved', $task->refresh()->status);

        if ($autoDebtId) {
            $this->assertSame('cancelled', Debt::find($autoDebtId)?->status);
        }
    }

    public function test_partial_shared_handover_is_blocked_while_full_selection_succeeds(): void
    {
        $tx1 = $this->createManagedTransaction(500, 0);
        $tx2 = $this->createManagedTransaction(300, 0);

        $r1 = FinancialReceiptService::record($tx1, [
            'amount' => 500,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'payer_name' => 'Client 1',
        ], $this->superAdmin);

        $r2 = FinancialReceiptService::record($tx2, [
            'amount' => 300,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'payer_name' => 'Client 2',
        ], $this->superAdmin);

        $handover = CashHandoverService::request([
            $r1->id => 500,
            $r2->id => 300,
        ], [
            'request_key' => CashHandoverService::newRequestKey(),
        ], $this->superAdmin);

        $handover = $this->confirmHandover($handover);
        $this->assertSame(800.0, FinancialTreasuryService::balance($this->company->id));

        // Partial selection (tx1 only) must be blocked with handover number & sibling tx2 number.
        $partialPreview = ServiceTransactionDeletionService::preview([$tx1->id], $this->superAdmin);
        $this->assertFalse($partialPreview['can_proceed']);
        $this->assertNotEmpty($partialPreview['blockers']);
        $this->assertStringContainsString($handover->handover_number, $partialPreview['blockers'][0]['message']);
        $this->assertStringContainsString($tx2->transaction_number, $partialPreview['blockers'][0]['message']);

        try {
            ServiceTransactionDeletionService::execute(
                [$tx1->id],
                'Should fail',
                $this->superAdmin,
                $partialPreview['fingerprint'],
            );
            $this->fail('Partial shared handover deletion must be blocked.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('service_transactions', ['id' => $tx1->id]);
        }

        // Full selection (tx1 + tx2) must succeed and reverse handover once.
        $fullPreview = ServiceTransactionDeletionService::preview([$tx1->id, $tx2->id], $this->superAdmin);
        $this->assertTrue($fullPreview['can_proceed']);
        $this->assertSame(-800.0, $fullPreview['company_impacts'][$this->company->id]['treasury_delta']);

        ServiceTransactionDeletionService::execute(
            [$tx1->id, $tx2->id],
            'Reverse entire shared batch',
            $this->superAdmin,
            $fullPreview['fingerprint'],
        );

        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));
        $this->assertSame(FinancialHandoverStatus::REVERSED, $handover->refresh()->status);
        $this->assertSame(FinancialReceiptStatus::REVERSED, $r1->refresh()->status);
        $this->assertSame(FinancialReceiptStatus::REVERSED, $r2->refresh()->status);
        $this->assertDatabaseMissing('service_transactions', ['id' => $tx1->id]);
        $this->assertDatabaseMissing('service_transactions', ['id' => $tx2->id]);
    }

    public function test_stale_fingerprint_blocks_execution_and_insufficient_balance_blocks_preview(): void
    {
        $tx = $this->createManagedTransaction(1000, 0);

        FinancialReceiptService::record($tx, [
            'amount' => 1000,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'reference_number' => 'BNK-STALE-1',
            'proof_path' => 'proofs/stale.pdf',
            'destination_type' => 'company_account',
            'destination_reference' => 'SA999',
            'confirm' => true,
        ], $this->superAdmin);

        $preview = ServiceTransactionDeletionService::preview([$tx->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);

        // Mutate data after preview -> stale fingerprint must fail.
        $tx->update(['notes' => 'Modified concurrently', 'total_amount' => 1200]);

        try {
            ServiceTransactionDeletionService::execute(
                [$tx->id],
                'Stale test',
                $this->superAdmin,
                $preview['fingerprint'],
            );
            $this->fail('Stale fingerprint should be rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('service_transactions', ['id' => $tx->id]);
        }

        // Spend 600 from treasury elsewhere so balance (400) < reversal (1,000).
        FinancialTreasuryService::post(
            companyId: $this->company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 600,
            description: 'Unrelated expense',
        );

        $lowBalancePreview = ServiceTransactionDeletionService::preview([$tx->id], $this->superAdmin);
        $this->assertFalse($lowBalancePreview['can_proceed']);
        $this->assertNotEmpty($lowBalancePreview['blockers']);
    }

    public function test_localization_keys_match_between_arabic_and_english(): void
    {
        $arServices = require base_path('lang/ar/services_tracking.php');
        $enServices = require base_path('lang/en/services_tracking.php');
        $this->assertSame(
            array_keys($arServices['permanent_deletion']),
            array_keys($enServices['permanent_deletion'])
        );

        $arFinancial = require base_path('lang/ar/financial.php');
        $enFinancial = require base_path('lang/en/financial.php');
        $this->assertSame(
            array_keys($arFinancial['receipt_statuses']),
            array_keys($enFinancial['receipt_statuses'])
        );
        $this->assertSame(
            array_keys($arFinancial['disbursement_statuses']),
            array_keys($enFinancial['disbursement_statuses'])
        );
        $this->assertSame(
            array_keys($arFinancial['errors']),
            array_keys($enFinancial['errors'])
        );
    }

    public function test_mirror_invoice_and_debt_link_conflicts_block_deletion_and_protect_other_transaction(): void
    {
        $tx1 = $this->createManagedTransaction(500, 0);
        $tx2 = $this->createManagedTransaction(700, 0);

        $tx2InvoiceId = (int) ($tx2->metadata['auto_invoice_id'] ?? 0);
        $tx2DebtId = (int) ($tx2->metadata['auto_debt_id'] ?? 0);
        $this->assertGreaterThan(0, $tx2InvoiceId);
        $this->assertGreaterThan(0, $tx2DebtId);

        // Corrupt tx1 metadata to point at tx2's auto_invoice_id.
        $meta1 = $tx1->metadata ?? [];
        $meta1['auto_invoice_id'] = $tx2InvoiceId;
        $tx1->metadata = $meta1;
        $tx1->saveQuietly();

        $previewInv = ServiceTransactionDeletionService::preview([$tx1->id], $this->superAdmin);
        $this->assertFalse($previewInv['can_proceed']);
        $this->assertNotEmpty($previewInv['blockers']);

        try {
            ServiceTransactionDeletionService::execute(
                [$tx1->id],
                'Conflict test',
                $this->superAdmin,
                $previewInv['fingerprint'],
            );
            $this->fail('Mismatched auto_invoice_id should block deletion.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('invoices', ['id' => $tx2InvoiceId]);
            $this->assertDatabaseHas('service_transactions', ['id' => $tx1->id]);
        }

        // Restore valid invoice on tx1, then corrupt auto_debt_id to point at tx2's debt.
        $tx1Invoice = Invoice::where('metadata->service_transaction_id', $tx1->id)->firstOrFail();
        $meta1['auto_invoice_id'] = $tx1Invoice->id;
        $meta1['auto_debt_id'] = $tx2DebtId;
        $tx1->metadata = $meta1;
        $tx1->saveQuietly();

        $previewDebt = ServiceTransactionDeletionService::preview([$tx1->id], $this->superAdmin);
        $this->assertFalse($previewDebt['can_proceed']);
        $this->assertNotEmpty($previewDebt['blockers']);

        try {
            ServiceTransactionDeletionService::execute(
                [$tx1->id],
                'Debt conflict test',
                $this->superAdmin,
                $previewDebt['fingerprint'],
            );
            $this->fail('Mismatched auto_debt_id should block deletion.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('debts', ['id' => $tx2DebtId]);
            $this->assertDatabaseHas('service_transactions', ['id' => $tx1->id]);
        }
    }

    public function test_unexplained_paid_amount_mismatch_with_receipts_blocks_deletion(): void
    {
        $tx = $this->createManagedTransaction(1000, 0);

        $receipt = FinancialReceiptService::record($tx, [
            'amount' => 100,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'reference_number' => 'BNK-100-DIFF',
            'proof_path' => 'proofs/diff-100.pdf',
            'destination_type' => 'company_account',
            'destination_reference' => 'SA111',
            'confirm' => true,
        ], $this->superAdmin);

        // Simulate corrupted/legacy paid_amount = 900 while receipt is only 100 (800 unexplained).
        $tx->paid_amount = 900;
        $tx->saveQuietly();

        $preview = ServiceTransactionDeletionService::preview([$tx->id], $this->superAdmin);
        $this->assertFalse($preview['can_proceed']);
        $this->assertNotEmpty($preview['blockers']);

        try {
            ServiceTransactionDeletionService::execute(
                [$tx->id],
                'Mismatch test',
                $this->superAdmin,
                $preview['fingerprint'],
            );
            $this->fail('Unexplained paid_amount mismatch must block deletion.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('service_transactions', ['id' => $tx->id]);
            $this->assertSame(FinancialReceiptStatus::CONFIRMED, $receipt->refresh()->status);
        }
    }

    public function test_standard_delete_blocks_transactions_with_auto_invoice_debt_or_open_task(): void
    {
        $tx = $this->createManagedTransaction(1000, 0);
        $autoInvoiceId = $tx->metadata['auto_invoice_id'] ?? null;
        $this->assertNotNull($autoInvoiceId);

        try {
            $tx->delete();
            $this->fail('Standard delete must be blocked when an auto invoice or debt exists.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('service_transactions', ['id' => $tx->id]);
            $this->assertDatabaseHas('invoices', ['id' => $autoInvoiceId]);
        }

        // Also test a transaction with 0 amount (no auto invoice/debt) but with an open deficiency task.
        $zeroTx = $this->createManagedTransaction(0, 0);
        UnifiedDeficiencyTask::create([
            'company_id' => $this->company->id,
            'service_transaction_id' => $zeroTx->id,
            'deficiency_type' => 'missing_proof',
            'title' => 'Open task',
            'status' => 'open',
        ]);

        $this->expectException(ValidationException::class);
        $zeroTx->delete();
    }

    public function test_shared_batch_deposit_blocks_partial_selection_and_settles_on_full_selection(): void
    {
        $tx1 = $this->createManagedTransaction(10, 0);
        $tx2 = $this->createManagedTransaction(20, 0);

        $deposit = OperationsSettlementService::processBatchDeposit(
            new Collection([$tx1, $tx2]),
            [
                'bank_name' => 'alrajhi',
                'reference_number' => 'BDEP-REF-30',
                'deposit_date' => now()->toDateString(),
                'receipt_path' => 'service-receipts/batch-30.pdf',
            ],
        );

        $this->assertSame(30.0, (float) $deposit->total_amount);

        // Partial selection (tx1 only) must be blocked.
        $partialPreview = ServiceTransactionDeletionService::preview([$tx1->id], $this->superAdmin);
        $this->assertFalse($partialPreview['can_proceed']);
        $this->assertStringContainsString($deposit->deposit_number, $partialPreview['blockers'][0]['message']);
        $this->assertStringContainsString($tx2->transaction_number, $partialPreview['blockers'][0]['message']);

        // Full selection (tx1 + tx2) must succeed and delete the batch deposit & items.
        $fullPreview = ServiceTransactionDeletionService::preview([$tx1->id, $tx2->id], $this->superAdmin);
        $this->assertTrue($fullPreview['can_proceed']);
        $this->assertSame(1, $fullPreview['counts']['batch_deposits']);

        ServiceTransactionDeletionService::execute(
            [$tx1->id, $tx2->id],
            'Delete batch transactions together',
            $this->superAdmin,
            $fullPreview['fingerprint'],
        );

        $this->assertDatabaseMissing('unified_batch_deposits', ['id' => $deposit->id]);
        $this->assertDatabaseMissing('unified_batch_deposit_items', ['batch_deposit_id' => $deposit->id]);
        $this->assertDatabaseMissing('service_transactions', ['id' => $tx1->id]);
        $this->assertDatabaseMissing('service_transactions', ['id' => $tx2->id]);
    }

    public function test_shared_operational_and_financial_proof_files_are_preserved_on_deletion(): void
    {
        Storage::fake('public');

        $sharedGovPath = 'service-receipts/shared-gov.pdf';
        $exclusivePath = 'service-receipts/exclusive-1.pdf';
        $financialProofPath = 'proofs/financial-receipt-1.pdf';

        Storage::disk('public')->put($sharedGovPath, 'shared-gov');
        Storage::disk('public')->put($exclusivePath, 'exclusive');
        Storage::disk('public')->put($financialProofPath, 'financial');

        $tx1 = $this->createManagedTransaction(500, 0);
        $tx2 = $this->createManagedTransaction(500, 0);

        $tx1->update([
            'metadata' => array_merge($tx1->metadata ?? [], [
                'gov_payment_receipt' => $sharedGovPath,
                'escalation_attachment' => $exclusivePath,
                'payment_proof' => $financialProofPath,
            ]),
        ]);

        $tx2->update([
            'metadata' => array_merge($tx2->metadata ?? [], [
                'gov_payment_receipt' => $sharedGovPath,
            ]),
        ]);

        FinancialReceiptService::record($tx1, [
            'amount' => 500,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'reference_number' => 'BNK-PROOF-1',
            'proof_path' => $financialProofPath,
            'destination_type' => 'company_account',
            'destination_reference' => 'SA777',
            'confirm' => true,
        ], $this->superAdmin);

        $preview = ServiceTransactionDeletionService::preview([$tx1->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);

        ServiceTransactionDeletionService::execute(
            [$tx1->id],
            'Delete tx1 only',
            $this->superAdmin,
            $preview['fingerprint'],
        );

        Storage::disk('public')->assertMissing($exclusivePath);
        Storage::disk('public')->assertExists($sharedGovPath);
        Storage::disk('public')->assertExists($financialProofPath);
    }

    public function test_deleted_transaction_number_is_not_reused_for_new_transactions(): void
    {
        $tx1 = $this->createManagedTransaction(100, 0);
        $firstNumber = $tx1->transaction_number;

        $preview = ServiceTransactionDeletionService::preview([$tx1->id], $this->superAdmin);
        ServiceTransactionDeletionService::execute(
            [$tx1->id],
            'Delete first transaction',
            $this->superAdmin,
            $preview['fingerprint'],
        );

        $tx2 = $this->createManagedTransaction(100, 0);
        $this->assertNotSame($firstNumber, $tx2->transaction_number);
        $this->assertStringEndsWith('-0002', $tx2->transaction_number);
    }

    public function test_batch_deposit_and_direct_financial_proofs_are_preserved_and_audited_on_deletion(): void
    {
        Storage::fake('public');

        $batchProofPath = 'service-receipts/batch-deposit-proof-30.pdf';
        $directGovProofPath = 'service-receipts/direct-gov-proof.pdf';
        $directPaymentProofPath = 'service-receipts/direct-payment-proof.pdf';
        $exclusiveEscalationPath = 'service-receipts/exclusive-escalation.pdf';

        Storage::disk('public')->put($batchProofPath, 'batch-proof');
        Storage::disk('public')->put($directGovProofPath, 'gov-proof');
        Storage::disk('public')->put($directPaymentProofPath, 'payment-proof');
        Storage::disk('public')->put($exclusiveEscalationPath, 'escalation');

        $tx1 = $this->createManagedTransaction(10, 0);
        $tx2 = $this->createManagedTransaction(20, 0);

        $deposit = OperationsSettlementService::processBatchDeposit(
            new Collection([$tx1, $tx2]),
            [
                'bank_name' => 'alrajhi',
                'reference_number' => 'BDEP-PROOF-30',
                'deposit_date' => now()->toDateString(),
                'receipt_path' => $batchProofPath,
            ],
        );

        $tx1->refresh();
        $tx1->update([
            'metadata' => array_merge($tx1->metadata ?? [], [
                'gov_payment_receipt' => $directGovProofPath,
                'payment_proof' => $directPaymentProofPath,
                'escalation_attachment' => $exclusiveEscalationPath,
            ]),
        ]);

        $preview = ServiceTransactionDeletionService::preview([$tx1->id, $tx2->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);

        $result = ServiceTransactionDeletionService::execute(
            [$tx1->id, $tx2->id],
            'Delete batch transactions and preserve financial proofs',
            $this->superAdmin,
            $preview['fingerprint'],
        );

        $this->assertDatabaseMissing('unified_batch_deposits', ['id' => $deposit->id]);
        $this->assertDatabaseMissing('service_transactions', ['id' => $tx1->id]);
        $this->assertDatabaseMissing('service_transactions', ['id' => $tx2->id]);

        // All financial proofs (including deleted batch deposit proof) must remain preserved.
        Storage::disk('public')->assertExists($batchProofPath);
        Storage::disk('public')->assertExists($directGovProofPath);
        Storage::disk('public')->assertExists($directPaymentProofPath);
        // Exclusive operational attachment is cleaned up.
        Storage::disk('public')->assertMissing($exclusiveEscalationPath);

        // Audit logs must preserve financial proof references before source deletion.
        $logs = UnifiedAuditLog::query()->whereIn('id', $result['audit_log_ids'])->get()->keyBy('auditable_id');
        $tx1Log = $logs->get($tx1->id);
        $this->assertNotNull($tx1Log);
        $this->assertSame($batchProofPath, $tx1Log->payload['preserved_financial_proofs']['bank_deposit_receipt'] ?? null);
        $this->assertSame($directGovProofPath, $tx1Log->payload['preserved_financial_proofs']['gov_payment_receipt'] ?? null);
        $this->assertSame($directPaymentProofPath, $tx1Log->payload['preserved_financial_proofs']['payment_proof'] ?? null);
        $this->assertContains($batchProofPath, $tx1Log->payload['preserved_financial_proofs']['batch_deposit_receipts'] ?? []);
        $this->assertSame($batchProofPath, $tx1Log->payload['reversals']['settled_batch_deposits'][0]['receipt_path'] ?? null);
        $this->assertSame(10.0, (float) ($tx1Log->payload['reversals']['settled_batch_deposits'][0]['allocated_amount'] ?? 0));
    }

    public function test_batch_deposit_item_redistribution_invalidates_preview_fingerprint(): void
    {
        $tx1 = $this->createManagedTransaction(10, 0);
        $tx2 = $this->createManagedTransaction(20, 0);

        $deposit = OperationsSettlementService::processBatchDeposit(
            new Collection([$tx1, $tx2]),
            [
                'bank_name' => 'alrajhi',
                'reference_number' => 'BDEP-REDIST-30',
                'deposit_date' => now()->toDateString(),
                'receipt_path' => 'service-receipts/batch-redist-30.pdf',
            ],
        );

        $preview = ServiceTransactionDeletionService::preview([$tx1->id, $tx2->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);

        // Redistribute item amounts (10/20 -> 5/25) keeping parent total=30 and items_count=2 unchanged.
        UnifiedBatchDepositItem::query()
            ->where('batch_deposit_id', $deposit->id)
            ->where('service_transaction_id', $tx1->id)
            ->update(['amount' => 5]);
        UnifiedBatchDepositItem::query()
            ->where('batch_deposit_id', $deposit->id)
            ->where('service_transaction_id', $tx2->id)
            ->update(['amount' => 25]);

        try {
            ServiceTransactionDeletionService::execute(
                [$tx1->id, $tx2->id],
                'Attempt with stale distribution fingerprint',
                $this->superAdmin,
                $preview['fingerprint'],
            );
            $this->fail('Redistributing batch deposit item amounts must invalidate the preview fingerprint.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fingerprint', $e->errors());
            $this->assertDatabaseHas('service_transactions', ['id' => $tx1->id]);
            $this->assertDatabaseHas('service_transactions', ['id' => $tx2->id]);
            $this->assertDatabaseHas('unified_batch_deposits', ['id' => $deposit->id]);
        }

        // Re-preview produces a new fingerprint and succeeds.
        $freshPreview = ServiceTransactionDeletionService::preview([$tx1->id, $tx2->id], $this->superAdmin);
        $this->assertNotSame($preview['fingerprint'], $freshPreview['fingerprint']);

        ServiceTransactionDeletionService::execute(
            [$tx1->id, $tx2->id],
            'Execute after refreshed preview',
            $this->superAdmin,
            $freshPreview['fingerprint'],
        );

        $this->assertDatabaseMissing('service_transactions', ['id' => $tx1->id]);
        $this->assertDatabaseMissing('service_transactions', ['id' => $tx2->id]);
    }

    public function test_execute_requires_non_empty_preview_fingerprint(): void
    {
        $tx = $this->createManagedTransaction(100, 0);

        $method = new \ReflectionMethod(ServiceTransactionDeletionService::class, 'execute');
        $fingerprintParam = $method->getParameters()[3] ?? null;
        $this->assertNotNull($fingerprintParam);
        $this->assertSame('expectedFingerprint', $fingerprintParam->getName());
        $this->assertFalse($fingerprintParam->isOptional());
        $this->assertFalse($fingerprintParam->allowsNull());

        foreach (['', '   '] as $emptyValue) {
            try {
                ServiceTransactionDeletionService::execute(
                    [$tx->id],
                    'Attempt without fingerprint',
                    $this->superAdmin,
                    $emptyValue,
                );
                $this->fail('Empty fingerprint must be rejected.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('fingerprint', $e->errors());
                $this->assertDatabaseHas('service_transactions', ['id' => $tx->id]);
            }
        }
    }
}
