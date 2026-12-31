<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserType;
use App\Filament\Components\PayrollFinancialActions;
use App\Filament\Resources\PayrollRecords\Pages\ListPayrollRecords;
use App\Filament\Resources\PayrollRecords\Tables\PayrollRecordsTable;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\FinancialReceipt;
use App\Models\Owner;
use App\Models\Payroll\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Payroll\PayrollRecordFinancialService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollCollectionCollectorScopeTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private Company $companyC;

    private Branch $branchA1;

    private Branch $branchA2;

    private Branch $branchB1;

    private Branch $branchC1;

    private Department $layer3AB;

    public function createApplication()
    {
        $database = dirname(__DIR__, 2).'/storage/framework/testing/payroll_collection_collector_scope.sqlite';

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

        Notification::fake();

        foreach ([
            'view_any_payroll_record',
            'create_payroll_record',
            'update_payroll_record',
            'delete_payroll_record',
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'reverse_financial_transaction',
            'view_any_branch',
            'submit_financial_request',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $this->companyA = Company::create(['trade_name' => 'Company A', 'legal_name' => 'Company A LLC', 'status' => 'active']);
        $this->companyB = Company::create(['trade_name' => 'Company B', 'legal_name' => 'Company B LLC', 'status' => 'active']);
        $this->companyC = Company::create(['trade_name' => 'Company C', 'legal_name' => 'Company C LLC', 'status' => 'active']);

        $this->branchA1 = Branch::create(['company_id' => $this->companyA->id, 'name' => 'Branch A1', 'status' => 'active']);
        $this->branchA2 = Branch::create(['company_id' => $this->companyA->id, 'name' => 'Branch A2', 'status' => 'active']);
        $this->branchB1 = Branch::create(['company_id' => $this->companyB->id, 'name' => 'Branch B1', 'status' => 'active']);
        $this->branchC1 = Branch::create(['company_id' => $this->companyC->id, 'name' => 'Branch C1', 'status' => 'active']);

        $layer1 = Department::create(['name' => 'Group Admin', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'Operations Main', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $this->layer3AB = Department::create(['name' => 'Shared Ops A+B', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $this->layer3AB->companies()->sync([$this->companyA->id, $this->companyB->id]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_supervisor_across_companies_a_and_b_collects_under_own_employee_and_rejects_company_c(): void
    {
        [$supervisor, $supEmp] = $this->makeEmployee($this->companyA, $this->branchA1, 'Supervisor AB', $this->layer3AB);
        [, $debtorA] = $this->makeEmployee($this->companyA, $this->branchA1, 'Debtor A');
        [, $debtorB] = $this->makeEmployee($this->companyB, $this->branchB1, 'Debtor B');
        [, $debtorC] = $this->makeEmployee($this->companyC, $this->branchC1, 'Debtor C');

        $recA = $this->makeCollectionRecord($this->companyA, $debtorA, 100.0);
        $recB = $this->makeCollectionRecord($this->companyB, $debtorB, 100.0);
        $recC = $this->makeCollectionRecord($this->companyC, $debtorC, 100.0);

        $rA = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $recA->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 100.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $supervisor);

        $rB = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $recB->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 100.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $supervisor);

        $this->assertSame($supEmp->id, (int) $rA->collector_employee_id);
        $this->assertSame($this->companyA->id, (int) $rA->company_id);
        $this->assertSame($supEmp->id, (int) $rB->collector_employee_id);
        $this->assertSame($this->companyB->id, (int) $rB->company_id);
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->companyB->id));

        // Company C is outside scope -> rejected with zero financial impact.
        try {
            FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $recC->id, [
                'request_key' => FinancialReceiptService::newRequestKey(),
                'amount' => 100.0,
                'payment_method' => FinancialPaymentMethod::CASH->value,
            ], $supervisor);
            $this->fail('Expected AuthorizationException for out-of-scope company C.');
        } catch (AuthorizationException) {
            $this->assertSame(0, FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $recC->id)->count());
        }

        // Separate handovers for A and B: confirming A increases treasury A only; rejecting B leaves treasury B at 0.
        $hA = CashHandoverService::request([$rA->id => 100.0], ['request_key' => CashHandoverService::newRequestKey()], $supervisor);
        $hB = CashHandoverService::request([$rB->id => 100.0], ['request_key' => CashHandoverService::newRequestKey()], $supervisor);

        CashHandoverService::confirm($hA, [
            'confirmation_key' => CashHandoverService::newConfirmationKey(),
            'signature_code' => CashHandoverService::signatureCodeForDelivery($hA, $supervisor),
            'confirmed_amounts' => [$rA->id => 100.0],
        ], $supervisor);

        CashHandoverService::reject($hB, 'Count postponed', $supervisor);

        $this->assertSame(100.0, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->companyB->id));
    }

    public function test_alternate_collector_is_rejected_for_everyone_including_super_admin_and_unlinked_user_blocked_for_cash(): void
    {
        $superAdminNoEmp = User::factory()->create(['user_type' => UserType::SUPER_ADMIN->value, 'status' => 'active']);
        $superAdminWithEmp = User::factory()->create(['user_type' => UserType::SUPER_ADMIN->value, 'status' => 'active']);
        $saEmp = Employee::create([
            'user_id' => $superAdminWithEmp->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA1->id,
            'basic_salary' => 5000,
            'status' => 'active',
        ]);

        [, $otherEmp] = $this->makeEmployee($this->companyB, $this->branchB1, 'Other Emp');
        $recB = $this->makeCollectionRecord($this->companyB, $otherEmp, 300.0);

        // SuperAdmin with active employee can collect across company B under own employee.
        $r1 = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $recB->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 100.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $superAdminWithEmp);
        $this->assertSame($saEmp->id, (int) $r1->collector_employee_id);

        // Passing another employee as collector_employee_id is rejected even for SuperAdmin.
        try {
            FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $recB->id, [
                'request_key' => FinancialReceiptService::newRequestKey(),
                'amount' => 50.0,
                'payment_method' => FinancialPaymentMethod::CASH->value,
                'collector_employee_id' => $otherEmp->id,
            ], $superAdminWithEmp);
            $this->fail('Expected ValidationException when SuperAdmin passes alternate collector.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('collector_employee_id', $e->errors());
        }

        // SuperAdmin without linked employee is blocked from cash collection with dedicated message.
        try {
            FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $recB->id, [
                'request_key' => FinancialReceiptService::newRequestKey(),
                'amount' => 50.0,
                'payment_method' => FinancialPaymentMethod::CASH->value,
            ], $superAdminNoEmp);
            $this->fail('Expected ValidationException for unlinked SuperAdmin cash collection.');
        } catch (ValidationException $e) {
            $this->assertSame(
                __('financial.errors.payroll_collector_active_employee_required'),
                $e->errors()['collector_employee_id'][0] ?? null
            );
        }

        // Non-cash bank transfer is NOT blocked by missing linked employee.
        $bankReceipt = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $recB->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 100.0,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            'reference_number' => 'BANK-UNLINKED-001',
        ], $superAdminNoEmp);
        $this->assertSame(FinancialReceiptStatus::PENDING_CONFIRMATION, $bankReceipt->status);
        $this->assertNull($bankReceipt->collector_employee_id);
    }

    public function test_branch_snapshot_integrity_and_corrupt_snapshot_rejected_even_for_super_admin(): void
    {
        $superAdmin = User::factory()->create(['user_type' => UserType::SUPER_ADMIN->value, 'status' => 'active']);
        Employee::create(['user_id' => $superAdmin->id, 'company_id' => $this->companyA->id, 'branch_id' => $this->branchA1->id, 'status' => 'active']);

        [$staffA1, $staffA1Emp] = $this->makeEmployee($this->companyA, $this->branchA1, 'Staff A1');
        $staffA1->givePermissionTo(['view_any_payroll_record', 'record_service_receipt']);

        [, $debtor] = $this->makeEmployee($this->companyA, $this->branchA1, 'Debtor Moved');
        $record = $this->makeCollectionRecord($this->companyA, $debtor, 200.0);
        PayrollRecordFinancialService::activate($record);
        $this->assertSame($this->branchA1->id, (int) ($record->refresh()->metadata['branch_id_snapshot'] ?? 0));

        // Employee moves to Branch A2 after snapshot was recorded -> historical snapshot Branch A1 still governs.
        $debtor->update(['branch_id' => $this->branchA2->id]);

        $receipt = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $record->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 100.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $staffA1);
        $this->assertSame($this->branchA1->id, (int) $receipt->branch_id);
        $this->assertSame($staffA1Emp->id, (int) $receipt->collector_employee_id);

        // Corrupt snapshot pointing to another company's branch is rejected even for SuperAdmin.
        $corruptRecord = $this->makeCollectionRecord($this->companyA, $debtor, 150.0, [
            'branch_id_snapshot' => $this->branchB1->id,
        ], '2026-11-01');

        try {
            FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $corruptRecord->id, [
                'request_key' => FinancialReceiptService::newRequestKey(),
                'amount' => 50.0,
                'payment_method' => FinancialPaymentMethod::CASH->value,
            ], $superAdmin);
            $this->fail('Expected ValidationException for cross-company branch snapshot even for SuperAdmin.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('branch_id', $e->errors());
        }
    }

    public function test_branchless_payroll_receipt_does_not_infer_collector_branch_while_non_payroll_is_unchanged(): void
    {
        [$supervisorAB, $supEmp] = $this->makeEmployee($this->companyA, $this->branchA1, 'Supervisor AB', $this->layer3AB);

        // Debtor in company B with NULL branch.
        [, $debtorB] = $this->makeEmployee($this->companyB, null, 'Debtor B NoBranch');
        $recB = $this->makeCollectionRecord($this->companyB, $debtorB, 250.0);

        $receipt = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $recB->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 250.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $supervisorAB);

        $this->assertNull($receipt->branch_id);
        $this->assertSame($supEmp->id, (int) $receipt->collector_employee_id);

        // Company-wide staff in B (no branch restriction) can confirm handover; branch-restricted staff in B1 is rejected.
        [$companyWideB] = $this->makeEmployee($this->companyB, null, 'Treasury B Wide');
        $companyWideB->givePermissionTo(['request_cash_handover', 'confirm_cash_handover']);

        [$branchRestrictedB] = $this->makeEmployee($this->companyB, $this->branchB1, 'Treasury B1 Restricted');
        $branchRestrictedB->givePermissionTo(['request_cash_handover', 'confirm_cash_handover']);

        $auth = app(CompanyAuthorizationService::class);
        $this->assertTrue($auth->can($companyWideB, 'request_cash_handover', $receipt, fresh: true));
        $this->assertFalse($auth->can($branchRestrictedB, 'request_cash_handover', $receipt, fresh: true));

        $handover = CashHandoverService::request([$receipt->id => 250.0], [
            'request_key' => CashHandoverService::newRequestKey(),
        ], $supervisorAB);
        $this->assertNull($handover->branch_id);

        $this->assertFalse($auth->can($branchRestrictedB, 'confirm_cash_handover', $handover, fresh: true));
        $this->assertTrue($auth->can($companyWideB, 'confirm_cash_handover', $handover, fresh: true));

        CashHandoverService::confirm($handover, [
            'confirmation_key' => CashHandoverService::newConfirmationKey(),
            'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $supervisorAB),
            'confirmed_amounts' => [$receipt->id => 250.0],
        ], $companyWideB);
        $this->assertSame(250.0, FinancialTreasuryService::balance($this->companyB->id));

        // Non-payroll (service_transaction) receipt still infers collector's branch as before.
        $tx = ServiceTransaction::create([
            'company_id' => $this->companyA->id,
            'employee_id' => $supEmp->id,
            'transaction_date' => now()->toDateString(),
            'total_amount' => 100,
        ]);
        $serviceReceipt = FinancialReceipt::create([
            'company_id' => $this->companyA->id,
            'branch_id' => null,
            'source_type' => FinancialReceipt::SOURCE_SERVICE_TRANSACTION,
            'source_id' => $tx->id,
            'request_key' => 'srv-branch-check-1',
            'collector_employee_id' => $supEmp->id,
            'amount' => 100,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'status' => FinancialReceiptStatus::CONFIRMED->value,
        ]);
        $this->assertSame($this->branchA1->id, $auth->resolveBranchId($serviceReceipt, fresh: true));
    }

    public function test_delegated_handover_for_soft_deleted_collector_deliverer_validation_and_mixed_branches(): void
    {
        $ownerB = User::factory()->create(['name' => 'Owner B', 'user_type' => UserType::OWNER->value, 'status' => 'active']);
        Owner::create(['user_id' => $ownerB->id, 'company_id' => $this->companyB->id, 'status' => 'active']);

        $superAdminNoEmp = User::factory()->create(['name' => 'SA NoEmp', 'user_type' => UserType::SUPER_ADMIN->value, 'status' => 'active']);

        [$oldCollector, $oldCollectorEmp] = $this->makeEmployee($this->companyB, $this->branchB1, 'Old Collector');
        $oldCollector->givePermissionTo(['view_any_payroll_record', 'record_service_receipt', 'request_cash_handover']);

        [$activeCollector, $activeCollectorEmp] = $this->makeEmployee($this->companyB, $this->branchB1, 'Active Collector');
        $activeCollector->givePermissionTo(['view_any_payroll_record', 'record_service_receipt', 'request_cash_handover']);

        // Deliverer from Company A (authorized for supervisorAB, NOT receipt company B, no collection permission).
        [$supervisorAB] = $this->makeEmployee($this->companyA, $this->branchA1, 'Supervisor AB', $this->layer3AB);
        [, $delivererInA] = $this->makeEmployee($this->companyA, $this->branchA1, 'Deliverer A');
        [, $delivererInC] = $this->makeEmployee($this->companyC, $this->branchC1, 'Deliverer C');
        [, $inactiveDeliverer] = $this->makeEmployee($this->companyA, $this->branchA1, 'Inactive Deliverer', status: 'inactive');

        [, $debtorB] = $this->makeEmployee($this->companyB, $this->branchB1, 'Debtor B');
        $record = $this->makeCollectionRecord($this->companyB, $debtorB, 500.0);

        $rOld = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $record->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 200.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $oldCollector);

        $rActive = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $record->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 150.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $activeCollector);

        // Soft-delete the old collector employee and deactivate user.
        $oldCollector->update(['status' => 'inactive']);
        $oldCollectorEmp->delete();

        // Ordinary collector sees ONLY their own receipts and cannot request old collector's receipts or pass alternate deliverer.
        $activeAvailable = PayrollFinancialActions::availableHandoverReceipts($record, null, $activeCollector);
        $this->assertSame([$rActive->id], $activeAvailable->pluck('id')->all());

        try {
            CashHandoverService::request([$rOld->id => 200.0], ['request_key' => CashHandoverService::newRequestKey()], $activeCollector);
            $this->fail('Ordinary collector must not request another collector custody.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        try {
            CashHandoverService::request([$rActive->id => 150.0], [
                'request_key' => CashHandoverService::newRequestKey(),
                'delivered_by_employee_id' => $delivererInA->id,
            ], $activeCollector);
            $this->fail('Ordinary collector must not assign alternate deliverer.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('delivered_by_employee_id', $e->errors());
        }

        // Manager sees both collector groups with soft-deleted collector's historical name preserved.
        $groups = PayrollFinancialActions::availableHandoverCollectorGroups($record, $supervisorAB);
        $this->assertCount(2, $groups);
        $oldGroup = $oldCollectorEmp->id.':'.$this->branchB1->id;
        $activeGroup = $activeCollectorEmp->id.':'.$this->branchB1->id;
        $this->assertSame('Old Collector', $groups[$oldGroup]['name']);
        $this->assertSame(200.0, $groups[$oldGroup]['total']);
        $this->assertSame(150.0, $groups[$activeGroup]['total']);

        // Delegated request without explicit deliverer -> rejected (no fallback to absent collector).
        try {
            CashHandoverService::request([$rOld->id => 200.0], [
                'request_key' => CashHandoverService::newRequestKey(),
            ], $supervisorAB);
            $this->fail('Delegated handover without deliverer must fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('delivered_by_employee_id', $e->errors());
        }

        // Inactive or out-of-scope deliverer -> rejected.
        foreach ([$inactiveDeliverer->id, $delivererInC->id] as $badDelivererId) {
            try {
                CashHandoverService::request([$rOld->id => 200.0], [
                    'request_key' => CashHandoverService::newRequestKey(),
                    'delivered_by_employee_id' => $badDelivererId,
                ], $supervisorAB);
                $this->fail('Ineligible deliverer must fail.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('delivered_by_employee_id', $e->errors());
            }
        }

        // Valid delegated handover by SuperAdmin (no linked employee) using active deliverer from Company A.
        $delegatedKey = CashHandoverService::newRequestKey();
        $handover = PayrollFinancialActions::submitCollectionHandover($record, [
            'request_key' => $delegatedKey,
            'custody_group' => $oldGroup,
            'delivered_by_employee_id' => $delivererInA->id,
            'notes' => 'Delegated handover for departed collector',
        ], $superAdminNoEmp);

        $this->assertSame($oldCollectorEmp->id, (int) $handover->collector_employee_id);
        $this->assertSame($superAdminNoEmp->id, (int) $handover->requested_by);
        $this->assertSame($delivererInA->id, (int) $handover->delivered_by_employee_id);
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->companyB->id));

        // A retried form restores the original reserved receipts, not the remaining custody.
        $replayed = PayrollFinancialActions::submitCollectionHandover($record, [
            'request_key' => $delegatedKey,
            'custody_group' => $oldGroup,
            'delivered_by_employee_id' => $delivererInA->id,
        ], $superAdminNoEmp);
        $this->assertSame($handover->id, $replayed->id);
        $this->assertCount(1, $replayed->items);

        // QR visibility & signature code: requester and deliverer get code, unrelated viewer gets null.
        $this->assertNotNull(CashHandoverService::signatureCodeForDelivery($handover, $superAdminNoEmp));
        $this->assertNotNull(CashHandoverService::signatureCodeForDelivery($handover, $delivererInA->user));
        $this->assertNull(CashHandoverService::signatureCodeForDelivery($handover, $ownerB));
        $this->assertSame([$handover->id], PayrollFinancialActions::submittedHandovers($record, $ownerB)->pluck('id')->all());

        // A historical voucher with a wrong branch must not create a treasury movement, even for SuperAdmin.
        $handover->update(['branch_id' => $this->branchA1->id]);
        try {
            CashHandoverService::confirm($handover, [
                'confirmation_key' => CashHandoverService::newConfirmationKey(),
                'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $delivererInA->user),
                'confirmed_amounts' => [$rOld->id => 200.0],
            ], $superAdminNoEmp);
            $this->fail('Invalid stored branch must block confirmation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->companyB->id));
        $handover->update(['branch_id' => $this->branchB1->id]);

        // Confirming handover uses historical soft-deleted collector name on treasury movement.
        $confirmed = CashHandoverService::confirm($handover, [
            'confirmation_key' => CashHandoverService::newConfirmationKey(),
            'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $delivererInA->user),
            'confirmed_amounts' => [$rOld->id => 200.0],
        ], $ownerB);

        $this->assertSame(200.0, FinancialTreasuryService::balance($this->companyB->id));
        $this->assertSame('Old Collector', $confirmed->treasuryTransaction->recipient_or_payer);
        $this->assertSame($delivererInA->id, (int) $confirmed->treasuryTransaction->executed_by);

        $confirmed->update(['branch_id' => $this->branchA1->id]);
        try {
            CashHandoverService::reverse($confirmed, 'Invalid branch regression', $superAdminNoEmp);
            $this->fail('Invalid stored branch must block reversal.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }
        $this->assertSame(200.0, FinancialTreasuryService::balance($this->companyB->id));
        $confirmed->update(['branch_id' => $this->branchB1->id]);

        // Mixed branches (branched + branchless) in a single handover must be rejected.
        $rBranchless = FinancialReceipt::create([
            'company_id' => $this->companyB->id,
            'branch_id' => null,
            'source_type' => FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
            'source_id' => $record->id,
            'request_key' => 'rcp-branchless-mix',
            'collector_employee_id' => $activeCollectorEmp->id,
            'amount' => 50.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'status' => FinancialReceiptStatus::CONFIRMED->value,
        ]);

        try {
            CashHandoverService::request([$rActive->id => 150.0, $rBranchless->id => 50.0], [
                'request_key' => CashHandoverService::newRequestKey(),
                'delivered_by_employee_id' => $activeCollectorEmp->id,
            ], $ownerB);
            $this->fail('Mixing branched and branchless receipts must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }

        $branchlessGroup = $activeCollectorEmp->id.':none';
        $groups = PayrollFinancialActions::availableHandoverCollectorGroups($record, $superAdminNoEmp);
        $this->assertSame(150.0, $groups[$activeGroup]['total']);
        $this->assertSame(50.0, $groups[$branchlessGroup]['total']);

        foreach ([$activeGroup => $rActive, $branchlessGroup => $rBranchless] as $group => $receipt) {
            $separate = PayrollFinancialActions::submitCollectionHandover($record, [
                'request_key' => CashHandoverService::newRequestKey(),
                'custody_group' => $group,
                'delivered_by_employee_id' => $activeCollectorEmp->id,
            ], $superAdminNoEmp);
            $this->assertSame([$receipt->id], $separate->items->pluck('financial_receipt_id')->all());
            $this->assertEquals($receipt->branch_id, $separate->branch_id);
        }
    }

    public function test_payroll_handover_replay_reauthorizes_and_supports_legacy_fingerprint(): void
    {
        [$staff, $staffEmp] = $this->makeEmployee($this->companyA, $this->branchA1, 'Staff Replay');
        $staff->givePermissionTo(['view_any_payroll_record', 'record_service_receipt', 'request_cash_handover']);
        [$ownerA, $ownerEmp] = $this->makeEmployee($this->companyA, $this->branchA1, 'Owner A');
        Owner::create(['user_id' => $ownerA->id, 'company_id' => $this->companyA->id, 'status' => 'active']);

        [, $debtor] = $this->makeEmployee($this->companyA, $this->branchA1, 'Debtor Replay');
        $record = $this->makeCollectionRecord($this->companyA, $debtor, 300.0);

        $receipt = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $record->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 100.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $staff);

        $key = 'hnd:replay-test-1';
        $first = CashHandoverService::request([$receipt->id => 100.0], ['request_key' => $key], $staff);

        // Identical replay succeeds without duplicate handover.
        $replay = CashHandoverService::request([$receipt->id => 100.0], ['request_key' => $key], $staff);
        $this->assertSame($first->id, $replay->id);

        // Replay by different actor or different deliverer is rejected.
        try {
            CashHandoverService::request([$receipt->id => 100.0], [
                'request_key' => $key,
                'delivered_by_employee_id' => $ownerEmp->id,
            ], $ownerA);
            $this->fail('Replay by another actor must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('request_key', $e->errors());
        }

        // Revoking permission before replay rejects even with identical request_key.
        $staff->revokePermissionTo('request_cash_handover');
        app(CompanyAuthorizationService::class)->invalidateCache($staff->id);

        try {
            CashHandoverService::request([$receipt->id => 100.0], ['request_key' => $key], $staff);
            $this->fail('Replay after revoking permission must be rejected.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // Legacy payroll handover (without payroll_request_fingerprint) replays cleanly without rewriting metadata.
        $staff->givePermissionTo('request_cash_handover');
        app(CompanyAuthorizationService::class)->invalidateCache($staff->id);
        $meta = $first->metadata;
        unset($meta['payroll_request_fingerprint']);
        $first->update(['metadata' => $meta]);

        $legacyReplay = CashHandoverService::request([$receipt->id => 100.0], ['request_key' => $key], $staff);
        $this->assertSame($first->id, $legacyReplay->id);
        $this->assertArrayNotHasKey('payroll_request_fingerprint', $legacyReplay->refresh()->metadata);
    }

    public function test_sheet_guard_allows_collector_only_without_edit_permission_and_bulk_action_reports_failures(): void
    {
        [$collectorOnly, $colEmp] = $this->makeEmployee($this->companyA, $this->branchA1, 'Collector Only');
        $collectorOnly->givePermissionTo(['view_any_payroll_record', 'record_service_receipt']);

        [, $debtorA] = $this->makeEmployee($this->companyA, $this->branchA1, 'Debtor Sheet');
        $savedRec = $this->makeCollectionRecord($this->companyA, $debtorA, 400.0);

        $this->actingAs($collectorOnly);

        $sheet = Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->companyA->id)
            ->set('payrollMonth', '2026-12')
            ->call('setOperationType', 'collection')
            ->call('toggleEmployeeCheck', $debtorA->id)
            ->call('savePayrollSheet');

        $this->assertNotEmpty($sheet->get('collectionPreview.id'));
        $sheet->call('confirmCollectionMethods', $sheet->get('collectionPreview.id'), [$debtorA->id => 'cash'])
            ->assertHasNoErrors();

        $receipt = FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $savedRec->id)->first();
        $this->assertNotNull($receipt);
        $this->assertSame($colEmp->id, (int) $receipt->collector_employee_id);
        $this->assertSame(400.0, (float) $receipt->amount);

        // Bulk collection action reports skipped, succeeded, and failed accurately without silent zero success.
        $rec2 = $this->makeCollectionRecord($this->companyA, $debtorA, 200.0, [], '2026-11-01');
        $recOtherBranch = $this->makeCollectionRecord($this->companyA, $this->makeEmployee($this->companyA, $this->branchA2, 'Debtor A2')[1], 200.0);
        $paidRec = $this->makeCollectionRecord($this->companyA, $debtorA, 100.0, [], '2026-10-01');
        $paidRec->update(['payment_status' => PaymentStatus::PAID, 'paid_amount' => 100.0, 'remaining_amount' => 0.0]);

        $outcome = PayrollRecordsTable::executeBulkCollection(
            collect([$rec2, $recOtherBranch, $paidRec]),
            ['payment_method' => 'cash', 'request_key' => 'bulk-test-1']
        );

        $this->assertSame(1, $outcome['succeeded']);
        $this->assertSame(1, $outcome['skipped']);
        $this->assertCount(1, $outcome['failed']);
        $this->assertSame($recOtherBranch->id, $outcome['failed'][0]['record_id']);
    }

    public function test_self_collection_preserves_existing_behavior_and_supervisor_without_spatie_grants_collects_from_sheet(): void
    {
        [$supervisorAB, $supEmp] = $this->makeEmployee($this->companyA, $this->branchA1, 'Supervisor Sheet', $this->layer3AB);
        // No direct Spatie create/update/record permissions: relies on Layer 3 management delegation.
        $selfRecord = $this->makeCollectionRecord($this->companyA, $supEmp, 150.0);

        $this->actingAs($supervisorAB);

        $sheet = Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->companyA->id)
            ->set('payrollMonth', '2026-12')
            ->call('setOperationType', 'collection')
            ->call('toggleEmployeeCheck', $supEmp->id)
            ->call('savePayrollSheet');

        $this->assertNotEmpty($sheet->get('collectionPreview.id'));
        $sheet->call('confirmCollectionMethods', $sheet->get('collectionPreview.id'), [$supEmp->id => 'cash'])
            ->assertHasNoErrors();

        $receipt = FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $selfRecord->id)->first();
        $this->assertNotNull($receipt);
        $this->assertSame($supEmp->id, (int) $receipt->collector_employee_id);
        $this->assertSame(150.0, (float) $receipt->amount);
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    private function makeEmployee(
        Company $company,
        ?Branch $branch,
        string $name,
        ?Department $department = null,
        string $status = 'active',
    ): array {
        $user = User::factory()->create([
            'name' => $name,
            'user_type' => UserType::SAUDI_EMPLOYEE->value,
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'department_id' => $department?->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'basic_salary' => 3000,
            'daily_work_hours' => 8,
            'status' => $status,
        ]);

        EmployeeDetail::create([
            'employee_id' => $employee->id,
            'nationality' => 'سعودي',
        ]);

        return [$user, $employee];
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function makeCollectionRecord(
        Company $company,
        Employee $employee,
        float $amount,
        array $metadata = [],
        string $month = '2026-12-01',
    ): PayrollRecord {
        return PayrollRecord::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'operation_type' => 'collection',
            'payroll_month' => $month,
            'record_date' => '2026-12-28',
            'basic_salary' => 0,
            'net_amount' => $amount,
            'paid_amount' => 0,
            'remaining_amount' => $amount,
            'payment_status' => PaymentStatus::UNPAID,
            'metadata' => $metadata,
        ]);
    }
}
