<?php

namespace Tests\Feature;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Enums\UserType;
use App\Enums\ViolationPaymentStatus;
use App\Enums\ViolationTransactionType;
use App\Filament\Resources\FinancialApprovalRequests\FinancialApprovalRequestResource;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationCategory;
use App\Models\ViolationTransaction;
use App\Models\ViolationType;
use App\Services\AI\Tools\CreateViolationTool;
use App\Services\AI\Tools\CreateViolationTransactionTool;
use App\Services\Financial\Approvals\ApprovalHandlerRegistry;
use App\Services\Financial\Approvals\ApprovalWorkflowService;
use App\Services\Notifications\TargetedNotificationEligibilityService;
use App\Services\Operations\OperationsPermissionService;
use App\Services\Violations\ViolationApprovalScopeService;
use App\Services\Violations\ViolationApprovalService;
use App\Services\Violations\ViolationTransactionFormService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ViolationFundApprovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private User $superAdmin;

    private User $submitter;

    private User $reviewer;

    private User $layer1Manager;

    private User $otherManager;

    private User $treasuryOnlyUser;

    private Department $adminDept;

    private Department $mainDept;

    private Department $subDeptA;

    private ViolationCategory $category;

    private ViolationType $violationType;

    public function createApplication()
    {
        $database = dirname(__DIR__, 2).'/storage/framework/testing/violation_fund_approval_workflow.sqlite';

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

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        foreach ([
            'view_any_violation_transaction',
            'create_violation_transaction',
            'update_violation_transaction',
            'approve_violation_transaction',
            'update_treasury_transaction',
            'view_financial_request',
            'submit_financial_request',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->companyA = Company::create(['trade_name' => 'Company A', 'legal_name' => 'Company A LLC', 'status' => 'active']);
        $this->companyB = Company::create(['trade_name' => 'Company B', 'legal_name' => 'Company B LLC', 'status' => 'active']);

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin',
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
        $this->actingAs($this->superAdmin);

        $this->category = ViolationCategory::create(['name' => 'Municipality', 'is_active' => true]);
        $this->violationType = ViolationType::create([
            'name' => 'License Fine',
            'violation_category_id' => $this->category->id,
            'is_active' => true,
        ]);

        // Layer 1 Manager — intentionally has ZERO separate financial permissions
        $this->layer1Manager = User::factory()->create([
            'name' => 'Layer 1 Manager',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $managerEmp = Employee::create([
            'user_id' => $this->layer1Manager->id,
            'basic_salary' => 10000,
            'status' => 'active',
        ]);

        // Another unrelated Layer 1 Manager
        $this->otherManager = User::factory()->create([
            'name' => 'Other Manager',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $otherManagerEmp = Employee::create([
            'user_id' => $this->otherManager->id,
            'basic_salary' => 9000,
            'status' => 'active',
        ]);

        // Hierarchy: Layer 1 -> Layer 2 -> Layer 3 (assigned to Company A)
        $this->adminDept = Department::create([
            'name' => 'Violations Admin L1',
            'is_global' => true,
            'manager_id' => $managerEmp->id,
            'status' => 'active',
        ]);
        $this->mainDept = Department::create([
            'name' => 'Violations General L2',
            'parent_id' => $this->adminDept->id,
            'is_global' => true,
            'status' => 'active',
        ]);
        $this->subDeptA = Department::create([
            'name' => 'Company A Violations SubDept L3',
            'parent_id' => $this->mainDept->id,
            'company_id' => $this->companyA->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $this->subDeptA->companies()->sync([$this->companyA->id]);

        // Unrelated L1 admin
        Department::create([
            'name' => 'Other Admin L1',
            'is_global' => true,
            'manager_id' => $otherManagerEmp->id,
            'status' => 'active',
        ]);

        // Submitter (only create_violation_transaction, NO submit_financial_request)
        $this->submitter = User::factory()->create([
            'name' => 'Violation Submitter',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->submitter->givePermissionTo(['create_violation_transaction', 'update_violation_transaction']);
        Employee::create([
            'user_id' => $this->submitter->id,
            'company_id' => $this->companyA->id,
            'department_id' => $this->subDeptA->id,
            'basic_salary' => 5000,
            'status' => 'active',
        ]);

        // Reviewer with approve_violation_transaction covering Company A via L2/L3 subtree
        $this->reviewer = User::factory()->create([
            'name' => 'Violation Fund Reviewer',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->reviewer->givePermissionTo(['approve_violation_transaction']);
        Employee::create([
            'user_id' => $this->reviewer->id,
            'department_id' => $this->mainDept->id,
            'basic_salary' => 7000,
            'status' => 'active',
        ]);

        // Treasury-only user (must NOT see or review violation fund requests)
        $this->treasuryOnlyUser = User::factory()->create([
            'name' => 'Treasury Only',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->treasuryOnlyUser->givePermissionTo(['update_treasury_transaction', 'view_financial_request']);
        Employee::create([
            'user_id' => $this->treasuryOnlyUser->id,
            'department_id' => $this->mainDept->id,
            'basic_salary' => 6000,
            'status' => 'active',
        ]);
    }

    private function createViolation(Company $company, float $amount): Violation
    {
        return Violation::create([
            'company_id' => $company->id,
            'violation_category_id' => $this->category->id,
            'violation_type_id' => $this->violationType->id,
            'violation_date' => now()->toDateString(),
            'issuing_authority' => 'Municipality',
            'violation_amount' => $amount,
            'paid_amount' => 0,
            'remaining_amount' => $amount,
            'payment_status' => ViolationPaymentStatus::PENDING,
        ]);
    }

    private function seedFundBalance(Company $company, float $amount): ViolationTransaction
    {
        $req = ViolationApprovalService::submit([
            'company_id' => $company->id,
            'transaction_type' => ViolationTransactionType::INCOMING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => $amount,
            'description' => 'Initial fund deposit',
        ], $this->submitter);

        ViolationApprovalService::approveFirstStage($req, $this->reviewer);
        $executed = ViolationApprovalService::approveManager($req, $this->layer1Manager);

        return $executed->violationTransaction;
    }

    public function test_incoming_free_outgoing_single_and_zero_balance_disbursement_and_direct_creation_blocked(): void
    {
        // Direct creation outside approval context must be blocked
        $directBlocked = false;
        try {
            ViolationTransaction::create([
                'company_id' => $this->companyA->id,
                'transaction_type' => ViolationTransactionType::INCOMING,
                'amount' => 500,
                'transaction_date' => now()->toDateString(),
                'description' => 'Unauthorized direct write',
                'executed_by' => $this->superAdmin->id,
            ]);
        } catch (ValidationException) {
            $directBlocked = true;
        }
        $this->assertTrue($directBlocked, 'Direct ViolationTransaction::create must be blocked.');

        // 1. Seed 8,000 balance
        $this->seedFundBalance($this->companyA, 8000);
        $this->assertSame(0, TreasuryTransaction::count(), 'Violation fund must never write to general treasury.');

        // 2. Incoming 500 stays 8,000 until final manager approval, then 8,500
        $incReq = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::INCOMING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 500,
            'description' => 'Reserve top-up',
        ], $this->submitter);

        $this->assertSame(FinancialApprovalStatus::PENDING_TREASURY, $incReq->status);
        $this->assertSame(1, ViolationTransaction::count());
        $this->assertEquals(8000.0, (float) ViolationTransaction::latest('id')->first()->balance_after);

        // Layer 1 manager with NO financial permissions cannot access before assignment
        $this->assertFalse(ApprovalWorkflowService::canViewRequest($this->layer1Manager, $incReq));
        // Treasury-only user cannot view or review violation requests
        $this->assertFalse(ApprovalWorkflowService::canViewRequest($this->treasuryOnlyUser, $incReq));
        $this->assertFalse(ApprovalWorkflowService::canReviewFirstStage($this->treasuryOnlyUser, $incReq));

        // First-stage review -> still no voucher
        ViolationApprovalService::approveFirstStage($incReq, $this->reviewer);
        $incReq->refresh();
        $this->assertSame(FinancialApprovalStatus::PENDING_MANAGER, $incReq->status);
        $this->assertSame(1, ViolationTransaction::count());

        // Assigned Layer 1 manager can access resource and approve without any separate financial permission
        $this->actingAs($this->layer1Manager);
        $this->assertTrue(FinancialApprovalRequestResource::canAccess());
        $this->assertTrue(ApprovalWorkflowService::canApproveManager($this->layer1Manager, $incReq));
        $this->assertFalse(ApprovalWorkflowService::canApproveManager($this->otherManager, $incReq));

        $executedInc = ViolationApprovalService::approveManager($incReq, $this->layer1Manager);
        $this->assertSame(FinancialApprovalStatus::EXECUTED, $executedInc->status);
        $this->assertEquals(8500.0, (float) $executedInc->violationTransaction->balance_after);

        // Idempotent re-approval does not create a second voucher
        $reapproved = ViolationApprovalService::approveManager($executedInc, $this->layer1Manager);
        $this->assertSame($executedInc->violationTransaction->id, $reapproved->violationTransaction->id);
        $this->assertSame(2, ViolationTransaction::count());

        // 3. Free disbursement 300 from 8,500 -> 8,200
        $freeOut = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::OUTGOING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 300,
            'description' => 'Admin expense from fund',
        ], $this->submitter);
        ViolationApprovalService::approveFirstStage($freeOut, $this->reviewer);
        $executedFreeOut = ViolationApprovalService::approveManager($freeOut, $this->layer1Manager);
        $this->assertEquals(8200.0, (float) $executedFreeOut->violationTransaction->balance_after);

        // 4. Single violation remaining 900, disburse 350 -> remaining 550, partial
        $violation = $this->createViolation($this->companyA, 900);
        $singleOut = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::OUTGOING->value,
            'link_type' => ViolationTransactionFormService::LINK_SINGLE,
            'violation_id' => $violation->id,
            'transaction_date' => now()->toDateString(),
            'amount' => 350,
            'description' => 'Partial settlement',
        ], $this->submitter);
        ViolationApprovalService::approveFirstStage($singleOut, $this->reviewer);
        $executedSingle = ViolationApprovalService::approveManager($singleOut, $this->layer1Manager);

        $violation->refresh();
        $this->assertEquals(350.0, (float) $violation->paid_amount);
        $this->assertEquals(550.0, (float) $violation->remaining_amount);
        $this->assertSame(ViolationPaymentStatus::PARTIAL, $violation->payment_status);
        $this->assertEquals(7850.0, (float) $executedSingle->violationTransaction->balance_after);

        // 5. Full disbursement down to exact 0.00 balance
        $zeroOut = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::OUTGOING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 7850,
            'description' => 'Drain to zero',
        ], $this->submitter);
        ViolationApprovalService::approveFirstStage($zeroOut, $this->reviewer);
        $executedZero = ViolationApprovalService::approveManager($zeroOut, $this->layer1Manager);
        $this->assertSame('0.00', (string) $executedZero->violationTransaction->balance_after);
        $this->assertSame(0, TreasuryTransaction::count());
    }

    public function test_multiple_settlement_stops_if_one_violation_changes_and_insufficient_balance_blocks_second_request(): void
    {
        $this->seedFundBalance($this->companyA, 1000);

        // Two requests each disbursing 700 from 1,000 -> only first executes, second fails with insufficient balance
        $req1 = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::OUTGOING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 700,
            'description' => 'First 700',
        ], $this->submitter);
        $req2 = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::OUTGOING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 700,
            'description' => 'Second 700',
        ], $this->submitter);

        ViolationApprovalService::approveFirstStage($req1, $this->reviewer);
        ViolationApprovalService::approveFirstStage($req2, $this->reviewer);

        $exec1 = ViolationApprovalService::approveManager($req1, $this->layer1Manager);
        $this->assertEquals(300.0, (float) $exec1->violationTransaction->balance_after);

        $blockedNegative = false;
        try {
            ViolationApprovalService::approveManager($req2, $this->layer1Manager);
        } catch (ValidationException) {
            $blockedNegative = true;
        }
        $this->assertTrue($blockedNegative);
        $req2->refresh();
        $this->assertSame(FinancialApprovalStatus::PENDING_MANAGER, $req2->status);
        $this->assertNotNull($req2->last_error);

        // Multiple violations 400 + 600: fund 1,000 more, change one violation before execution -> whole batch stops
        $this->seedFundBalance($this->companyA, 1000);
        $v1 = $this->createViolation($this->companyA, 400);
        $v2 = $this->createViolation($this->companyA, 600);

        $multiReq = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::OUTGOING->value,
            'link_type' => ViolationTransactionFormService::LINK_MULTIPLE,
            'metadata' => ['selected_violation_ids' => [$v1->id, $v2->id]],
            'transaction_date' => now()->toDateString(),
            'amount' => 1000,
            'description' => 'Batch settlement',
        ], $this->submitter);

        ViolationApprovalService::approveFirstStage($multiReq, $this->reviewer);

        // Mutate v1 remaining amount while pending
        DB::table('violations')->where('id', $v1->id)->update(['paid_amount' => 100, 'remaining_amount' => 300]);

        $batchBlocked = false;
        try {
            ViolationApprovalService::approveManager($multiReq, $this->layer1Manager);
        } catch (ValidationException) {
            $batchBlocked = true;
        }
        $this->assertTrue($batchBlocked);
        $this->assertNull($multiReq->fresh()->violationTransaction);
        $this->assertEquals(600.0, (float) $v2->fresh()->remaining_amount);
    }

    public function test_submitter_exclusion_and_reviewer_as_layer1_manager_two_explicit_steps(): void
    {
        $this->seedFundBalance($this->companyA, 2000);

        // Give submitter approve_violation_transaction as well -> must still be excluded from reviewing own request
        $this->submitter->givePermissionTo(['approve_violation_transaction']);

        $req = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::OUTGOING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 200,
            'description' => 'Self-review check',
        ], $this->submitter);

        $this->assertFalse(ApprovalWorkflowService::canReviewFirstStage($this->submitter, $req));

        $selfReviewBlocked = false;
        try {
            ViolationApprovalService::approveFirstStage($req, $this->submitter);
        } catch (AuthorizationException) {
            $selfReviewBlocked = true;
        }
        $this->assertTrue($selfReviewBlocked);

        // Make reviewer also the Layer 1 manager -> requires two explicit steps, NO auto-execution
        $this->adminDept->update(['manager_id' => $this->reviewer->employee->id]);

        $afterReview = ViolationApprovalService::approveFirstStage($req, $this->reviewer);
        $this->assertSame(FinancialApprovalStatus::PENDING_MANAGER, $afterReview->status);
        $this->assertNull($afterReview->violationTransaction);

        $afterManager = ViolationApprovalService::approveManager($afterReview, $this->reviewer);
        $this->assertSame(FinancialApprovalStatus::EXECUTED, $afterManager->status);
        $this->assertNotNull($afterManager->violationTransaction);

        $logActions = $afterManager->logs()->pluck('action')->all();
        $this->assertContains('violation_reviewed', $logActions);
        $this->assertContains('manager_approved', $logActions);
    }

    public function test_description_only_edit_reroute_resubmit_cash_evidence_ai_block_and_permission_sync(): void
    {
        $voucher = $this->seedFundBalance($this->companyA, 1500);

        // Audited description-only edit works without recalculating balance
        $updated = ViolationApprovalService::updateDescription($voucher, 'Corrected description', $this->submitter);
        $this->assertSame('Corrected description', $updated->description);
        $this->assertCount(1, $updated->metadata['description_audit']);
        $this->assertEquals(1500.0, (float) $updated->balance_after);

        // Direct financial mutation on posted voucher must fail
        $financialEditBlocked = false;
        try {
            $updated->update(['amount' => 9999]);
        } catch (ValidationException) {
            $financialEditBlocked = true;
        }
        $this->assertTrue($financialEditBlocked);

        // Incoming with cash receipt evidence: return preserves evidence, resubmit creates child version
        $cashReq = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::INCOMING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 450,
            'description' => 'Cash deposit',
            'receipt_evidence' => [
                'received_cash' => true,
                'collector_name' => 'Ahmad Collector',
                'received_at' => now()->toDateTimeString(),
                'reference_number' => 'RCV-991',
            ],
        ], $this->submitter);

        $returned = ViolationApprovalService::returnRequest($cashReq, $this->reviewer, 'Fix description');
        $this->assertSame(FinancialApprovalStatus::RETURNED, $returned->status);
        $this->assertSame('Ahmad Collector', $returned->metadata['violation']['receipt_evidence']['collector_name']);

        $resubmitted = ViolationApprovalService::resubmitReturned($returned, [
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::INCOMING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 450,
            'description' => 'Cash deposit — fixed',
            'receipt_evidence' => $returned->metadata['violation']['receipt_evidence'],
        ], $this->submitter);

        $this->assertSame($returned->id, $resubmitted->parent_request_id);
        $this->assertSame(2, $resubmitted->version);

        // Second active child from same returned parent must be blocked
        $secondChildBlocked = false;
        try {
            ViolationApprovalService::resubmitReturned($returned, [
                'company_id' => $this->companyA->id,
                'transaction_type' => ViolationTransactionType::INCOMING->value,
                'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
                'transaction_date' => now()->toDateString(),
                'amount' => 450,
                'description' => 'Duplicate child',
            ], $this->submitter);
        } catch (ValidationException) {
            $secondChildBlocked = true;
        }
        $this->assertTrue($secondChildBlocked);

        // Reroute violation request without payroll items
        ViolationApprovalService::approveFirstStage($resubmitted, $this->reviewer);
        $rerouted = ViolationApprovalService::reroute($resubmitted, $this->submitter, 'Manager path changed');
        $this->assertSame(FinancialApprovalStatus::PENDING_TREASURY, $rerouted->status);
        $this->assertSame(3, $rerouted->version);
        $this->assertNull($rerouted->manager_user_id);

        // Unknown approval source must be rejected with no fallback to payroll
        $unknownBlocked = false;
        try {
            ApprovalHandlerRegistry::for('unknown_source');
        } catch (ValidationException) {
            $unknownBlocked = true;
        }
        $this->assertTrue($unknownBlocked);

        // AI tool direct write is blocked; CreateViolationTool ignores paid_amount
        $aiResult = (new CreateViolationTransactionTool)->execute(['amount' => 100]);
        $this->assertFalse($aiResult['success']);

        $this->actingAs($this->superAdmin);
        $createViolResult = (new CreateViolationTool)->execute([
            'company_id' => $this->companyA->id,
            'violation_amount' => 600,
            'paid_amount' => 600,
            'issuing_authority' => 'Traffic',
        ]);
        $this->assertTrue($createViolResult['success']);
        $createdViolation = Violation::latest('id')->first();
        $this->assertEquals(0.0, (float) $createdViolation->paid_amount);
        $this->assertEquals(600.0, (float) $createdViolation->remaining_amount);

        // Permission sync removes retired approve_financial_request and does not auto-grant approve_violation_transaction to accountant role
        Permission::firstOrCreate(['name' => 'approve_financial_request', 'guard_name' => 'web']);
        $accountantRole = Role::firstOrCreate(['name' => 'محاسب', 'guard_name' => 'web']);
        OperationsPermissionService::syncPermissions();

        $this->assertFalse(Permission::where('name', 'approve_financial_request')->where('guard_name', 'web')->exists());
        $this->assertTrue(Permission::where('name', 'approve_violation_transaction')->where('guard_name', 'web')->exists());
        $this->assertFalse($accountantRole->fresh()->hasPermissionTo('approve_violation_transaction'));
    }

    public function test_review_fixes_remaining_amount_notification_eligibility_resubmit_branching_stale_version_and_n_plus_1(): void
    {
        // 1. Creating a violation WITHOUT passing remaining_amount (like ViolationForm) computes 1000.00
        $autoRemainingViolation = Violation::create([
            'company_id' => $this->companyA->id,
            'violation_category_id' => $this->category->id,
            'violation_type_id' => $this->violationType->id,
            'violation_date' => now()->toDateString(),
            'issuing_authority' => 'Municipality',
            'violation_amount' => 1000,
        ]);
        $this->assertSame('1000.00', (string) $autoRemainingViolation->fresh()->remaining_amount);

        // 2. Real notification eligibility check for violation_reviewer, manager, executed, and returned
        $req = ViolationApprovalService::submit([
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::INCOMING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 500,
            'description' => 'Notification & branching test',
        ], $this->submitter);

        $denial = null;
        $this->assertTrue(TargetedNotificationEligibilityService::isEligibleForFinancialApproval(
            $this->reviewer,
            $req,
            ['approval_stage' => 'violation_reviewer', 'approval_version' => 1],
            $denial,
        ), 'Reviewer must be eligible for violation_reviewer stage; got denial: '.($denial ?? 'none'));

        $this->assertFalse(TargetedNotificationEligibilityService::isEligibleForFinancialApproval(
            $this->treasuryOnlyUser,
            $req,
            ['approval_stage' => 'violation_reviewer', 'approval_version' => 1],
            $denial,
        ));

        // 3. Double-return branching attack & non-submitter resubmission must both be blocked
        $v1Returned = ViolationApprovalService::returnRequest($req, $this->reviewer, 'Return v1');
        $this->assertTrue(TargetedNotificationEligibilityService::isEligibleForFinancialApproval(
            $this->submitter,
            $v1Returned,
            ['approval_stage' => 'returned', 'approval_version' => 1],
            $denial,
        ));

        // Non-submitter cannot resubmit v1
        $nonSubmitterBlocked = false;
        try {
            ViolationApprovalService::resubmitReturned($v1Returned, [
                'company_id' => $this->companyA->id,
                'transaction_type' => ViolationTransactionType::INCOMING->value,
                'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
                'transaction_date' => now()->toDateString(),
                'amount' => 500,
                'description' => 'Hijack attempt',
            ], $this->reviewer);
        } catch (AuthorizationException) {
            $nonSubmitterBlocked = true;
        }
        $this->assertTrue($nonSubmitterBlocked);

        $v2 = ViolationApprovalService::resubmitReturned($v1Returned, [
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::INCOMING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 500,
            'description' => 'Resubmit v2',
        ], $this->submitter);

        $v2Returned = ViolationApprovalService::returnRequest($v2, $this->reviewer, 'Return v2');

        // Attempting to branch again from v1 after v2 was returned MUST be blocked
        $branchingBlocked = false;
        try {
            ViolationApprovalService::resubmitReturned($v1Returned, [
                'company_id' => $this->companyA->id,
                'transaction_type' => ViolationTransactionType::INCOMING->value,
                'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
                'transaction_date' => now()->toDateString(),
                'amount' => 500,
                'description' => 'Branch from v1',
            ], $this->submitter);
        } catch (ValidationException) {
            $branchingBlocked = true;
        }
        $this->assertTrue($branchingBlocked, 'Branching from superseded returned v1 must be blocked.');

        // Resubmitting from latest returned leaf (v2 -> v3) succeeds
        $v3 = ViolationApprovalService::resubmitReturned($v2Returned, [
            'company_id' => $this->companyA->id,
            'transaction_type' => ViolationTransactionType::INCOMING->value,
            'link_type' => ViolationTransactionFormService::LINK_UNLINKED,
            'transaction_date' => now()->toDateString(),
            'amount' => 500,
            'description' => 'Resubmit v3',
        ], $this->submitter);

        // 4. Stale expectedVersion after reroute must be blocked
        ViolationApprovalService::approveFirstStage($v3, $this->reviewer, null, 3);
        $this->assertTrue(TargetedNotificationEligibilityService::isEligibleForFinancialApproval(
            $this->layer1Manager,
            $v3->fresh(),
            ['approval_stage' => 'manager', 'approval_version' => 3],
            $denial,
        ));

        $rerouted = ViolationApprovalService::reroute($v3, $this->submitter, 'Route refresh', 3);
        $this->assertSame(4, $rerouted->version);

        $staleVersionBlocked = false;
        try {
            ViolationApprovalService::approveFirstStage($rerouted, $this->reviewer, null, 3);
        } catch (ValidationException) {
            $staleVersionBlocked = true;
        }
        $this->assertTrue($staleVersionBlocked, 'Stale expectedVersion must be rejected under lock.');

        // Approve with current version (4) -> manager approves -> executed notification eligible
        ViolationApprovalService::approveFirstStage($rerouted, $this->reviewer, null, 4);
        $executed = ViolationApprovalService::approveManager($rerouted, $this->layer1Manager, null, 4);
        $this->assertTrue(TargetedNotificationEligibilityService::isEligibleForFinancialApproval(
            $this->submitter,
            $executed,
            ['approval_stage' => 'executed', 'approval_version' => 4],
            $denial,
        ));

        // 5. SQL pre-filtering in findEligibleReviewers avoids scanning unrelated users
        for ($i = 0; $i < 15; $i++) {
            $u = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
            Employee::create(['user_id' => $u->id, 'department_id' => $this->subDeptA->id, 'basic_salary' => 4000, 'status' => 'active']);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $found = ViolationApprovalScopeService::findEligibleReviewers($this->companyA->id, $this->submitter->id);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame([$this->reviewer->id], $found->pluck('id')->all());
        $this->assertLessThanOrEqual(15, $queryCount, 'Reviewer lookup must not scale N+1 with unrelated active users.');

        // 6. Retiring approve_financial_request logs affected roles & direct grants before deleting
        $legacyPerm = Permission::firstOrCreate(['name' => 'approve_financial_request', 'guard_name' => 'web']);
        $legacyRole = Role::firstOrCreate(['name' => 'Legacy Manager Role', 'guard_name' => 'web']);
        $legacyRole->givePermissionTo($legacyPerm);
        $this->otherManager->givePermissionTo($legacyPerm);

        $syncResult = OperationsPermissionService::syncPermissions();
        $this->assertCount(1, $syncResult['retired_permissions']);
        $this->assertContains('Legacy Manager Role', $syncResult['retired_permissions'][0]['affected_roles']);
        $this->assertNotEmpty($syncResult['retired_permissions'][0]['direct_grants']);
    }
}
