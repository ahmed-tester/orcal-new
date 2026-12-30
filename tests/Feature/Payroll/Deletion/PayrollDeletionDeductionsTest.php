<?php

namespace Tests\Feature\Payroll\Deletion;

use App\Enums\FinancialPaymentMethod;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Payroll\FinancialApprovalService;
use App\Services\Payroll\PayrollDeductionSettlementService;
use App\Services\Payroll\PayrollRecordDeletionService;
use Tests\Feature\Payroll\Deletion\Concerns\CreatesPayrollDeletionFixtures;
use Tests\TestCase;

class PayrollDeletionDeductionsTest extends TestCase
{
    use CreatesPayrollDeletionFixtures;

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
}
