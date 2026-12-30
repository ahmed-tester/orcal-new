<?php

namespace Tests\Feature\Payroll\Deletion;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialPaymentMethod;
use App\Enums\InstallmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Installment;
use App\Models\InstallmentType;
use App\Models\Owner;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Payroll\FinancialApprovalService;
use App\Services\Payroll\PayrollRecordDeletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Payroll\Deletion\Concerns\CreatesPayrollDeletionFixtures;
use Tests\TestCase;

class PayrollDeletionBlockersAndFingerprintTest extends TestCase
{
    use CreatesPayrollDeletionFixtures;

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
}
