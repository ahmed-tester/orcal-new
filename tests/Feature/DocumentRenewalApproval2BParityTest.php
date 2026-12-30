<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialCashDirection;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\TaskAssignmentItem;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Tasks\Renewals\DocumentRenewalApprovalService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DocumentRenewalApproval2BParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RenewalDocumentRegistry::syncPermissionDefinitions();
        Permission::firstOrCreate(['name' => 'update_treasury_transaction', 'guard_name' => 'web']);
    }

    private function createSuperAdmin(): User
    {
        return User::query()->firstOrCreate(
            ['email' => 'super-2b-parity@test.local'],
            [
                'name' => 'Super Admin',
                'password' => bcrypt('password'),
                'user_type' => UserType::SUPER_ADMIN,
                'status' => GeneralStatus::ACTIVE,
            ]
        );
    }

    private function createCompany(string $name): Company
    {
        return Company::query()->create([
            'trade_name' => $name,
            'status' => GeneralStatus::ACTIVE,
        ]);
    }

    private function createUser(string $name, string $email, UserType $type = UserType::SAUDI_EMPLOYEE): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'user_type' => $type,
            'status' => GeneralStatus::ACTIVE,
        ]);
    }

    private function createEmployee(User $user, Company $company, array $overrides = []): Employee
    {
        return Employee::query()->create(array_merge([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ], $overrides));
    }

    /**
     * @param  list<int>  $companyIds
     * @return array{l1: Department, l2: Department, l3: Department}
     */
    private function createDepartmentChain(array $companyIds, ?int $l1ManagerId = null): array
    {
        $previous = auth()->user();
        $this->actingAs($this->createSuperAdmin());

        $l1 = Department::query()->create([
            'name' => 'L1 '.uniqid(),
            'parent_id' => null,
            'manager_id' => $l1ManagerId,
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $l2 = Department::query()->create([
            'name' => 'L2 '.uniqid(),
            'parent_id' => $l1->id,
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $l3 = Department::query()->create([
            'name' => 'L3 '.uniqid(),
            'parent_id' => $l2->id,
            'is_global' => count($companyIds) > 1,
            'company_id' => count($companyIds) > 1 ? null : ($companyIds[0] ?? null),
            'status' => GeneralStatus::ACTIVE,
        ]);

        if ($companyIds !== []) {
            $l3->companies()->sync($companyIds);
        }

        if ($previous) {
            $this->actingAs($previous);
        } else {
            auth()->logout();
        }

        return ['l1' => $l1, 'l2' => $l2, 'l3' => $l3];
    }

    public function test_v2_treasury_review_and_manager_finalization_with_new_disbursement_and_no_fee(): void
    {
        $company = $this->createCompany('2B V2 Flow Co');
        FinancialTreasuryService::post($company->id, FinancialCashDirection::INCOMING, 20000.00, 'Fund');

        $mgrUser = $this->createUser('2B Mgr', '2b-mgr@test.local');
        $mgrEmp = $this->createEmployee($mgrUser, $company);
        $chain = $this->createDepartmentChain([$company->id], $mgrEmp->id);

        $supUser = $this->createUser('2B Sup', '2b-sup@test.local');
        $this->createEmployee($supUser, $company, ['department_id' => $chain['l3']->id]);

        $trUser = $this->createUser('2B Tr', '2b-tr@test.local');
        $trUser->givePermissionTo('update_treasury_transaction');
        $this->createEmployee($trUser, $company, ['department_id' => $chain['l3']->id]);

        // 1. V2 with_fee (new disbursement)
        $fUser1 = $this->createUser('Foreign 1', '2b-f1@test.local', UserType::FOREIGN_EMPLOYEE);
        $fEmp1 = $this->createEmployee($fUser1, $company);
        $detail1 = EmployeeDetail::query()->create(['employee_id' => $fEmp1->id, 'iqama_expiry' => '2026-12-30', 'nationality' => 'مصري']);

        $req1 = DocumentRenewalRequestService::ensureRequest(RenewalDocumentRegistry::TYPE_IQAMA, $detail1, $company->id, null, '2026-12-30', 'Foreign 1')['request']->fresh();
        if ($req1->status === UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE) {
            DocumentRenewalClaimService::claim($supUser, $req1);
            $req1 = $req1->fresh();
        }

        $sub1 = DocumentRenewalApprovalService::submitForTreasury($supUser, $req1, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 600.00,
            'new_expiry_date' => '2028-06-30',
        ]);

        // V2 direct approve() MUST be rejected
        $v2DirectBlocked = false;
        try {
            DocumentRenewalApprovalService::approve($trUser, $sub1, 1);
        } catch (ValidationException $e) {
            $v2DirectBlocked = array_key_exists('request', $e->errors());
        }
        $this->assertTrue($v2DirectBlocked);

        // Treasury review does NOT deduct treasury or change source expiry
        $outgoingBefore = TreasuryTransaction::query()->where('company_id', $company->id)->where('transaction_type', 'outgoing')->count();
        $reviewed1 = DocumentRenewalApprovalService::approveTreasuryReview($trUser, $sub1, 1, 'Treasury verified');
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $reviewed1->status);
        $this->assertSame($outgoingBefore, TreasuryTransaction::query()->where('company_id', $company->id)->where('transaction_type', 'outgoing')->count());
        $this->assertSame('2026-12-30', $detail1->fresh()->iqama_expiry->toDateString());

        // Manager final approval posts 1 outgoing tx, updates source expiry, and completes
        $completed1 = DocumentRenewalApprovalService::approveByManager($mgrUser, $reviewed1, 1, 'Approved');
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $completed1->status);
        $this->assertSame($outgoingBefore + 1, TreasuryTransaction::query()->where('company_id', $company->id)->where('transaction_type', 'outgoing')->count());
        $this->assertSame('2028-06-30', $detail1->fresh()->iqama_expiry->toDateString());
        $invoice1 = Invoice::query()->findOrFail((int) $completed1->metadata['invoice_id']);
        $this->assertSame(600.0, (float) $invoice1->paid_amount);
        $this->assertSame('approved_paid', $invoice1->metadata['renewal_workflow_status']);

        // 2. V2 no_fee closes with zero treasury movement
        $fUser2 = $this->createUser('Foreign 2', '2b-f2@test.local', UserType::FOREIGN_EMPLOYEE);
        $fEmp2 = $this->createEmployee($fUser2, $company);
        $detail2 = EmployeeDetail::query()->create(['employee_id' => $fEmp2->id, 'iqama_expiry' => '2026-12-30', 'nationality' => 'مصري']);

        $req2 = DocumentRenewalRequestService::ensureRequest(RenewalDocumentRegistry::TYPE_IQAMA, $detail2, $company->id, null, '2026-12-30', 'Foreign 2')['request']->fresh();
        if ($req2->status === UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE) {
            DocumentRenewalClaimService::claim($supUser, $req2);
            $req2 = $req2->fresh();
        }

        $sub2 = DocumentRenewalApprovalService::submitForTreasury($supUser, $req2, [
            'fee_mode' => Invoice::RENEWAL_FEE_NO_FEE,
            'amount' => 0,
            'new_expiry_date' => '2028-07-01',
        ]);
        $reviewed2 = DocumentRenewalApprovalService::approveTreasuryReview($trUser, $sub2, 1);
        $outgoingBeforeNoFee = TreasuryTransaction::query()->where('company_id', $company->id)->where('transaction_type', 'outgoing')->count();
        $completed2 = DocumentRenewalApprovalService::approveByManager($mgrUser, $reviewed2, 1);

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $completed2->status);
        $this->assertSame($outgoingBeforeNoFee, TreasuryTransaction::query()->where('company_id', $company->id)->where('transaction_type', 'outgoing')->count());
        $this->assertSame('2028-07-01', $detail2->fresh()->iqama_expiry->toDateString());
        $this->assertNull($completed2->metadata['treasury_transaction_id']);
    }

    public function test_v1_approve_links_previous_payment_without_v2_reservation_requirement(): void
    {
        config(['document_renewals.workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1]);

        $company = $this->createCompany('2B V1 Co');
        FinancialTreasuryService::post($company->id, FinancialCashDirection::INCOMING, 10000.00, 'Fund');
        $prevTx = FinancialTreasuryService::post($company->id, FinancialCashDirection::OUTGOING, 350.00, 'V1 Prev Tx');

        $iqamaPerm = RenewalDocumentRegistry::permissionFor(RenewalDocumentRegistry::TYPE_IQAMA);
        Permission::firstOrCreate(['name' => $iqamaPerm, 'guard_name' => 'web']);

        $v1MgrUser = $this->createUser('V1 Mgr', '2b-v1mgr@test.local');
        $v1MgrUser->givePermissionTo($iqamaPerm);
        $v1MgrEmp = $this->createEmployee($v1MgrUser, $company);
        $chain = $this->createDepartmentChain([$company->id], $v1MgrEmp->id);

        $trUser = $this->createUser('V1 Tr', '2b-v1tr@test.local');
        $trUser->givePermissionTo('update_treasury_transaction');
        $this->createEmployee($trUser, $company, ['department_id' => $chain['l3']->id]);

        $fUser = $this->createUser('V1 Foreign', '2b-v1f@test.local', UserType::FOREIGN_EMPLOYEE);
        $fEmp = $this->createEmployee($fUser, $company);
        $detail = EmployeeDetail::query()->create(['employee_id' => $fEmp->id, 'iqama_expiry' => '2026-12-30', 'nationality' => 'مصري']);

        $req = DocumentRenewalRequestService::ensureRequest(RenewalDocumentRegistry::TYPE_IQAMA, $detail, $company->id, null, '2026-12-30', 'V1 Target')['request']->fresh();
        DocumentRenewalClaimService::claim($v1MgrUser, $req);

        $submitted = DocumentRenewalApprovalService::submitForTreasury($v1MgrUser, $req->fresh(), [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 350.00,
            'new_expiry_date' => '2028-08-01',
            'already_paid_treasury_transaction_id' => $prevTx->id,
        ]);

        // V1 does NOT set reserved_by_renewal_request_id at submission
        $this->assertNull($prevTx->fresh()->metadata['reserved_by_renewal_request_id'] ?? null);

        // V1 approve() succeeds directly and links $prevTx without requiring V2 reservation metadata
        $approved = DocumentRenewalApprovalService::approve($trUser, $submitted, 1, 'V1 approved');
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $approved->status);
        $this->assertSame($prevTx->id, (int) $approved->metadata['treasury_transaction_id']);
        $this->assertSame('2028-08-01', $detail->fresh()->iqama_expiry->toDateString());
    }

    public function test_mid_finalization_failure_rolls_back_all_writes_and_sends_no_notifications(): void
    {
        Notification::fake();

        $company = $this->createCompany('2B Rollback Co');
        FinancialTreasuryService::post($company->id, FinancialCashDirection::INCOMING, 10000.00, 'Fund');
        $tx = FinancialTreasuryService::post($company->id, FinancialCashDirection::OUTGOING, 500.00, 'Reserved Tx');

        $mgrUser = $this->createUser('2B RB Mgr', '2b-rbmgr@test.local');
        $mgrEmp = $this->createEmployee($mgrUser, $company);
        $chain = $this->createDepartmentChain([$company->id], $mgrEmp->id);

        $supUser = $this->createUser('2B RB Sup', '2b-rbsup@test.local');
        $this->createEmployee($supUser, $company, ['department_id' => $chain['l3']->id]);

        $trUser = $this->createUser('2B RB Tr', '2b-rbtr@test.local');
        $trUser->givePermissionTo('update_treasury_transaction');
        $this->createEmployee($trUser, $company, ['department_id' => $chain['l3']->id]);

        $fUser = $this->createUser('2B RB Foreign', '2b-rbf@test.local', UserType::FOREIGN_EMPLOYEE);
        $fEmp = $this->createEmployee($fUser, $company);
        $detail = EmployeeDetail::query()->create(['employee_id' => $fEmp->id, 'iqama_expiry' => '2026-12-30', 'nationality' => 'مصري']);

        $req = DocumentRenewalRequestService::ensureRequest(RenewalDocumentRegistry::TYPE_IQAMA, $detail, $company->id, null, '2026-12-30', 'RB Target')['request']->fresh();
        if ($req->status === UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE) {
            DocumentRenewalClaimService::claim($supUser, $req);
            $req = $req->fresh();
        }

        $submitted = DocumentRenewalApprovalService::submitForTreasury($supUser, $req, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 500.00,
            'new_expiry_date' => '2028-09-01',
            'already_paid_treasury_transaction_id' => $tx->id,
        ]);
        $pendingMgr = DocumentRenewalApprovalService::approveTreasuryReview($trUser, $submitted, 1);

        // Corrupt reservation version on tx to force failure inside settleApprovedPayment()
        $tx->update(['metadata' => array_merge($tx->metadata ?? [], ['reserved_by_renewal_version' => 99])]);

        Notification::fake(); // reset notifications before failing manager approval
        $caughtErrors = [];
        try {
            DocumentRenewalApprovalService::approveByManager($mgrUser, $pendingMgr->fresh(), 1);
        } catch (ValidationException $e) {
            $caughtErrors = $e->errors();
        }

        $this->assertArrayHasKey('treasury_transaction_id', $caughtErrors);
        // Verify full rollback: request still PENDING_MANAGER, source unchanged, invoice unpaid, zero notifications sent
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $pendingMgr->fresh()->status);
        $this->assertSame('2026-12-30', $detail->fresh()->iqama_expiry->toDateString());
        $invoice = Invoice::query()->findOrFail((int) $pendingMgr->metadata['invoice_id']);
        $this->assertSame(0.0, (float) $invoice->paid_amount);
        $item = TaskAssignmentItem::query()->where('renewal_request_id', $pendingMgr->id)->firstOrFail();
        $this->assertNull($item->approved_at);
        Notification::assertNothingSent();
    }

    public function test_failure_after_treasury_disbursement_rolls_back_balance_transaction_invoice_and_notifications(): void
    {
        Notification::fake();

        $company = $this->createCompany('2B PostDisburse RB Co');
        FinancialTreasuryService::post($company->id, FinancialCashDirection::INCOMING, 10000.00, 'Fund');

        $mgrUser = $this->createUser('2B PostRB Mgr', '2b-postrb-mgr@test.local');
        $mgrEmp = $this->createEmployee($mgrUser, $company);
        $chain = $this->createDepartmentChain([$company->id], $mgrEmp->id);

        $supUser = $this->createUser('2B PostRB Sup', '2b-postrb-sup@test.local');
        $this->createEmployee($supUser, $company, ['department_id' => $chain['l3']->id]);

        $trUser = $this->createUser('2B PostRB Tr', '2b-postrb-tr@test.local');
        $trUser->givePermissionTo('update_treasury_transaction');
        $this->createEmployee($trUser, $company, ['department_id' => $chain['l3']->id]);

        $fUser = $this->createUser('2B PostRB Foreign', '2b-postrb-f@test.local', UserType::FOREIGN_EMPLOYEE);
        $fEmp = $this->createEmployee($fUser, $company);
        $detail = EmployeeDetail::query()->create(['employee_id' => $fEmp->id, 'iqama_expiry' => '2026-12-30', 'nationality' => 'مصري']);

        $req = DocumentRenewalRequestService::ensureRequest(RenewalDocumentRegistry::TYPE_IQAMA, $detail, $company->id, null, '2026-12-30', 'PostRB Target')['request']->fresh();
        if ($req->status === UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE) {
            DocumentRenewalClaimService::claim($supUser, $req);
            $req = $req->fresh();
        }

        // Submit with_fee (new disbursement, no previous tx) -> approve treasury review
        $submitted = DocumentRenewalApprovalService::submitForTreasury($supUser, $req, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 600.00,
            'new_expiry_date' => '2028-10-01',
        ]);
        $pendingMgr = DocumentRenewalApprovalService::approveTreasuryReview($trUser, $submitted, 1);

        $balanceBefore = FinancialTreasuryService::balance($company->id);
        $outgoingCountBefore = TreasuryTransaction::query()->where('company_id', $company->id)->where('transaction_type', 'outgoing')->count();

        // Force a failure AFTER RenewalPaymentService::settleApprovedPayment() posts the new disbursement
        // and updates the invoice, right when applyNewExpiryToSource() saves EmployeeDetail.
        $shouldFailSourceSave = true;
        $disbursementExistedBeforeThrow = false;
        EmployeeDetail::saving(function (EmployeeDetail $model) use (&$shouldFailSourceSave, &$disbursementExistedBeforeThrow, $company, $outgoingCountBefore): void {
            if (! $shouldFailSourceSave) {
                return;
            }
            $disbursementExistedBeforeThrow = TreasuryTransaction::query()
                ->where('company_id', $company->id)
                ->where('transaction_type', 'outgoing')
                ->count() === $outgoingCountBefore + 1;

            throw new \RuntimeException('Simulated failure after treasury disbursement');
        });

        Notification::fake();
        $thrownMessage = null;
        try {
            DocumentRenewalApprovalService::approveByManager($mgrUser, $pendingMgr->fresh(), 1);
        } catch (\RuntimeException $e) {
            $thrownMessage = $e->getMessage();
        } finally {
            $shouldFailSourceSave = false;
        }

        // 1. Confirm disbursement HAD ALREADY been written inside the transaction right before the failure
        $this->assertSame('Simulated failure after treasury disbursement', $thrownMessage);
        $this->assertTrue($disbursementExistedBeforeThrow, 'Disbursement must have been posted before the simulated failure');

        // 2. Confirm full atomic rollback of treasury balance, outgoing tx, invoice, source date, request, and notifications
        $this->assertSame($balanceBefore, FinancialTreasuryService::balance($company->id));
        $this->assertSame(
            $outgoingCountBefore,
            TreasuryTransaction::query()->where('company_id', $company->id)->where('transaction_type', 'outgoing')->count()
        );
        $invoice = Invoice::query()->findOrFail((int) $pendingMgr->metadata['invoice_id']);
        $this->assertSame(0.0, (float) $invoice->paid_amount);
        $this->assertSame(600.0, (float) $invoice->remaining_amount);
        $this->assertSame('pending_manager', $invoice->metadata['renewal_workflow_status']);
        $this->assertSame('2026-12-30', $detail->fresh()->iqama_expiry->toDateString());
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $pendingMgr->fresh()->status);
        $item = TaskAssignmentItem::query()->where('renewal_request_id', $pendingMgr->id)->firstOrFail();
        $this->assertNull($item->approved_at);
        Notification::assertNothingSent();
    }
}
