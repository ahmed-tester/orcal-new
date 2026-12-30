<?php

namespace Tests\Feature\Payroll\Deletion;

use App\Enums\FinancialPaymentMethod;
use App\Filament\Components\PayrollRecordDeletionActions;
use App\Models\Company;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\CompanyDeletionService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\FinancialApprovalService;
use App\Services\Payroll\PayrollCollectionDeletionService;
use App\Services\Payroll\PayrollRecordDeletionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Feature\Payroll\Deletion\Concerns\CreatesPayrollDeletionFixtures;
use Tests\TestCase;

class PayrollDeletionAuthorizationAndUiTest extends TestCase
{
    use CreatesPayrollDeletionFixtures;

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
}
