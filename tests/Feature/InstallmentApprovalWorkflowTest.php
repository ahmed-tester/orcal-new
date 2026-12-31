<?php

namespace Tests\Feature;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\InstallmentPaymentSource;
use App\Enums\InstallmentStatus;
use App\Enums\PaymentItemCategory;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Enums\UserType;
use App\Filament\Resources\FinancialApprovalRequests\Pages\ViewFinancialApprovalRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\InstallmentSchedule;
use App\Models\InstallmentType;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\AI\Tools\CreateInstallmentPaymentTool;
use App\Services\AI\Tools\CreateInstallmentTool;
use App\Services\Financial\Approvals\ApprovalWorkflowService;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Installments\InstallmentApprovalData;
use App\Services\Installments\InstallmentApprovalReservationService;
use App\Services\Installments\InstallmentApprovalScopeService;
use App\Services\Installments\InstallmentApprovalService;
use App\Services\Installments\InstallmentApprovalSubmissionService;
use App\Services\Installments\InstallmentDirectCashService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class InstallmentApprovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private User $superAdmin;

    private User $submitter;

    private User $reviewer;

    private User $layer1Manager;

    private User $otherCompanyUser;

    private Employee $beneficiaryEmployee;

    private Employee $submitterEmployee;

    private InstallmentType $advanceType;

    private Department $adminDept;

    private Department $subDeptA;

    public function createApplication()
    {
        $database = dirname(__DIR__, 2).'/storage/framework/testing/installment_approval_workflow.sqlite';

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
            'view_any_installment',
            'create_installment',
            'update_installment',
            'delete_installment',
            'view_any_installment_payment',
            'create_installment_payment',
            'update_installment_payment',
            'delete_installment_payment',
            'update_treasury_transaction',
            'request_cash_handover',
            'confirm_cash_handover',
            'reverse_financial_transaction',
            'view_financial_request',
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

        // Layer 1 Admin Dept -> Layer 2 Main Dept -> Layer 3 Sub Dept A (assigned to Company A)
        $this->layer1Manager = User::factory()->create([
            'name' => 'Layer 1 Manager',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $managerEmp = Employee::create([
            'user_id' => $this->layer1Manager->id,
            'company_id' => $this->companyA->id,
            'employee_number' => 'EMP-MGR-1',
            'status' => 'active',
        ]);

        $this->adminDept = Department::create([
            'name' => 'General Admin',
            'is_global' => true,
            'manager_id' => $managerEmp->id,
            'status' => 'active',
        ]);

        $mainDept = Department::create([
            'name' => 'Finance Main',
            'parent_id' => $this->adminDept->id,
            'is_global' => true,
            'status' => 'active',
        ]);

        $this->subDeptA = Department::create([
            'name' => 'Treasury Sub A',
            'parent_id' => $mainDept->id,
            'company_id' => $this->companyA->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $this->subDeptA->companies()->sync([$this->companyA->id]);

        $this->reviewer = User::factory()->create([
            'name' => 'Treasury Reviewer',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->reviewer->givePermissionTo(['update_treasury_transaction', 'confirm_cash_handover', 'reverse_financial_transaction']);
        Employee::create([
            'user_id' => $this->reviewer->id,
            'company_id' => $this->companyA->id,
            'department_id' => $this->subDeptA->id,
            'employee_number' => 'EMP-REV-1',
            'status' => 'active',
        ]);

        $this->submitter = User::factory()->create([
            'name' => 'Installment Submitter',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->submitter->givePermissionTo([
            'create_installment',
            'view_any_installment',
            'create_installment_payment',
            'view_any_installment_payment',
            'request_cash_handover',
        ]);
        $this->submitterEmployee = Employee::create([
            'user_id' => $this->submitter->id,
            'company_id' => $this->companyA->id,
            'department_id' => $this->subDeptA->id,
            'employee_number' => 'EMP-SUB-1',
            'status' => 'active',
        ]);

        $beneficiaryUser = User::factory()->create([
            'name' => 'Ahmed Beneficiary',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->beneficiaryEmployee = Employee::create([
            'user_id' => $beneficiaryUser->id,
            'company_id' => $this->companyA->id,
            'employee_number' => 'EMP-BEN-1',
            'status' => 'active',
        ]);

        $this->otherCompanyUser = User::factory()->create([
            'name' => 'Company B Staff',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->otherCompanyUser->givePermissionTo(['create_installment', 'create_installment_payment', 'update_treasury_transaction']);
        $subDeptB = Department::create([
            'name' => 'Treasury Sub B',
            'parent_id' => $mainDept->id,
            'company_id' => $this->companyB->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $subDeptB->companies()->sync([$this->companyB->id]);
        Employee::create([
            'user_id' => $this->otherCompanyUser->id,
            'company_id' => $this->companyB->id,
            'department_id' => $subDeptB->id,
            'employee_number' => 'EMP-B-1',
            'status' => 'active',
        ]);

        $this->advanceType = InstallmentType::create([
            'company_id' => $this->companyA->id,
            'name' => 'Personal Advance',
            'category' => 'advances',
            'status' => 'active',
        ]);

        // Seed initial treasury balance for Company A (20,000 SAR)
        FinancialTreasuryService::post(
            companyId: $this->companyA->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 20000.00,
            description: 'Opening treasury balance',
            category: PaymentItemCategory::OTHER,
        );
    }

    public function test_prior_obligation_down_payment_and_new_advance_disbursement_with_rounding_and_rollback(): void
    {
        // 1. Prior obligation 5000 (direct save, no treasury movement, no approval request)
        $prior = Installment::create([
            'transaction_type' => 'installment',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'installment_type_id' => $this->advanceType->id,
            'total_amount' => 5000,
            'down_payment' => 0,
            'months_count' => 5,
            'status' => InstallmentStatus::OPEN,
        ]);
        $this->assertEquals(5000.00, (float) $prior->remaining_amount);
        $this->assertNull($prior->financial_approval_request_id);
        $this->assertNull($prior->treasury_transaction_id);
        $this->assertEquals(20000.00, FinancialTreasuryService::balance($this->companyA->id));

        // 2. New advance with non-zero down_payment is rejected on server
        try {
            InstallmentApprovalService::submitAdvanceDisbursement([
                'beneficiary_type' => 'internal',
                'company_id' => $this->companyA->id,
                'employee_id' => $this->beneficiaryEmployee->id,
                'total_amount' => 5000,
                'down_payment' => 500,
                'months_count' => 10,
                'payment_method' => 'cash',
            ], $this->submitter);
            $this->fail('Expected ValidationException for down_payment on new advance.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('down_payment', $e->errors());
        }

        // 3. Valid advance 5000 over 10 months: before manager approval, no debt & no treasury deduction
        $req = InstallmentApprovalService::submitAdvanceDisbursement([
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'installment_type_id' => $this->advanceType->id,
            'total_amount' => 5000,
            'down_payment' => 0,
            'months_count' => 10,
            'payment_method' => 'cash',
            'description' => 'Advance 5000',
        ], $this->submitter, 'Advance 5000', 'adv-key-1');

        $this->assertEquals(FinancialApprovalStatus::PENDING_TREASURY, $req->status);
        $this->assertNull($req->installment_id);
        $this->assertEquals(20000.00, FinancialTreasuryService::balance($this->companyA->id));

        // Idempotent retry returns same request
        $sameReq = InstallmentApprovalService::submitAdvanceDisbursement([
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'installment_type_id' => $this->advanceType->id,
            'total_amount' => 5000,
            'down_payment' => 0,
            'months_count' => 10,
            'payment_method' => 'cash',
            'description' => 'Advance 5000',
        ], $this->submitter, 'Advance 5000', 'adv-key-1');
        $this->assertEquals($req->id, $sameReq->id);

        // Stage 1: Treasury reviewer approves
        $reviewed = ApprovalWorkflowService::approveFirstStage($req, $this->reviewer, 'Reviewed', 1);
        $this->assertEquals(FinancialApprovalStatus::PENDING_MANAGER, $reviewed->status);
        $this->assertEquals(20000.00, FinancialTreasuryService::balance($this->companyA->id));

        // Stage 2: Layer 1 Manager approves -> atomic disbursement
        $executed = ApprovalWorkflowService::approveManager($reviewed, $this->layer1Manager, 'Approved', 1);
        $this->assertEquals(FinancialApprovalStatus::EXECUTED, $executed->status);
        $this->assertEquals(15000.00, FinancialTreasuryService::balance($this->companyA->id));

        $disbursed = $executed->disbursedInstallment()->with('schedules')->firstOrFail();
        $this->assertEquals(5000.00, (float) $disbursed->total_amount);
        $this->assertEquals(5000.00, (float) $disbursed->remaining_amount);
        $this->assertEquals($executed->id, $disbursed->financial_approval_request_id);
        $this->assertEquals($disbursed->id, $executed->installment_id);
        $this->assertCount(10, $disbursed->schedules);
        $this->assertEquals(500.00, (float) $disbursed->schedules->first()->amount);
        $this->assertEquals(0, InstallmentPayment::where('installment_id', $disbursed->id)->count());

        // Verify treasury tx is linked and blocked from relinking
        $tx = TreasuryTransaction::findOrFail($disbursed->treasury_transaction_id);
        $this->assertTrue(FinancialTreasuryService::isAlreadyLinked($tx));
        $this->assertEquals(PaymentItemCategory::INSTALLMENTS, $tx->paymentCollectionItem->main_item);

        // 4. Rounding check: 1000 / 3 -> 333.33, 333.33, 333.34
        $roundReq = InstallmentApprovalService::submitAdvanceDisbursement([
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 1000,
            'down_payment' => 0,
            'months_count' => 3,
            'payment_method' => 'cash',
        ], $this->submitter);
        $roundReq = ApprovalWorkflowService::approveFirstStage($roundReq, $this->reviewer);
        $roundReq = ApprovalWorkflowService::approveManager($roundReq, $this->layer1Manager);
        $amounts = $roundReq->disbursedInstallment->schedules()->orderBy('installment_order')->pluck('amount')->map(fn ($v) => (float) $v)->all();
        $this->assertSame([333.33, 333.33, 333.34], $amounts);

        // 5. Insufficient treasury balance rolls back completely (no installment, schedule, or treasury tx)
        $bigReq = InstallmentApprovalService::submitAdvanceDisbursement([
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 50000,
            'down_payment' => 0,
            'months_count' => 5,
            'payment_method' => 'cash',
        ], $this->submitter);
        $bigReq = ApprovalWorkflowService::approveFirstStage($bigReq, $this->reviewer);
        $countBefore = Installment::count();
        try {
            ApprovalWorkflowService::approveManager($bigReq, $this->layer1Manager);
            $this->fail('Expected ValidationException for insufficient treasury balance.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
        $this->assertEquals($countBefore, Installment::count());
        $this->assertEquals(FinancialApprovalStatus::PENDING_MANAGER, $bigReq->fresh()->status);
    }

    public function test_external_beneficiary_schedule_nullable_employee_and_legacy_missing_company_guard(): void
    {
        // External advance disbursement succeeds with company_id and employee_id = null on schedules
        $extReq = InstallmentApprovalService::submitAdvanceDisbursement([
            'beneficiary_type' => 'external',
            'company_id' => $this->companyA->id,
            'external_name' => 'External Client',
            'external_national_id' => '1099887766',
            'external_phone' => '0551234567',
            'total_amount' => 3000,
            'down_payment' => 0,
            'months_count' => 3,
            'payment_method' => 'cash',
        ], $this->submitter);

        $extReq = ApprovalWorkflowService::approveFirstStage($extReq, $this->reviewer);
        $extReq = ApprovalWorkflowService::approveManager($extReq, $this->layer1Manager);

        $extInstallment = $extReq->disbursedInstallment()->with('schedules')->firstOrFail();
        $this->assertNull($extInstallment->employee_id);
        $this->assertEquals($this->companyA->id, $extInstallment->company_id);
        $this->assertCount(3, $extInstallment->schedules);
        $this->assertNull($extInstallment->schedules->first()->employee_id);

        // Legacy external contract without company_id blocks repayment until company is set administratively
        $legacyNoCompany = Installment::create([
            'transaction_type' => 'installment',
            'beneficiary_type' => 'external',
            'company_id' => null,
            'external_name' => 'Legacy External',
            'external_national_id' => '1000000001',
            'external_phone' => '0500000001',
            'total_amount' => 2000,
            'months_count' => 1,
            'status' => InstallmentStatus::OPEN,
        ]);

        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $legacyNoCompany->id,
                'amount' => 500,
                'payment_source' => 'cash',
                'payer_name' => 'Legacy External',
            ], $this->submitter);
            $this->fail('Expected ValidationException for legacy contract missing company.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
        }

        // Attempting to override company on repayment is rejected
        $legacyNoCompany->update(['company_id' => $this->companyA->id]);
        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $legacyNoCompany->id,
                'company_id' => $this->companyB->id,
                'amount' => 500,
                'payment_source' => 'cash',
                'payer_name' => 'Legacy External',
            ], $this->submitter);
            $this->fail('Expected ValidationException for company override.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('company_id', $e->errors());
        }
    }

    private function legacyRequest(array $input)
    {
        $contract = Installment::findOrFail($input['installment_id']);
        $payload = InstallmentApprovalData::fromRepaymentSubmission($input, $contract, null,
            InstallmentApprovalData::toHalalas($contract->remaining_amount), null, legacyCash: true);

        return (new class extends InstallmentApprovalSubmissionService
        {
            public function seedRequest($payload, $user)
            {
                $request = self::persistSubmittedRequest($payload, $user, null, null, null, 1);
                self::recordInitialReceiptForRequest($request, $payload, $user, null);

                return $request;
            }
        })->seedRequest($payload, $this->submitter);
    }

    private function directInput(): array
    {
        $contract = Installment::create([
            'transaction_type' => 'installment', 'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id, 'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 2222, 'months_count' => 1, 'status' => InstallmentStatus::OPEN,
        ]);

        return ['installment_id' => $contract->id, 'payment_source' => 'cash', 'amount' => 555.50, 'payer_name' => 'Payer'];
    }

    public function test_direct_cash_rolls_back_failed_payment_and_retries_on_external_schedule(): void
    {
        $contract = Installment::create([
            'transaction_type' => 'advance', 'beneficiary_type' => 'external',
            'external_name' => 'External payer', 'company_id' => $this->companyA->id,
            'total_amount' => 300, 'months_count' => 1, 'status' => InstallmentStatus::OPEN,
        ]);
        $schedule = InstallmentSchedule::create([
            'installment_id' => $contract->id, 'company_id' => $this->companyA->id,
            'installment_order' => 1, 'due_date' => today(), 'amount' => 300,
            'remaining_amount' => 300, 'paid_amount' => 0, 'status' => 'pending',
        ]);
        $request = InstallmentApprovalService::submitRepayment([
            'installment_id' => $contract->id, 'installment_schedule_id' => $schedule->id,
            'amount' => 300, 'payment_source' => 'cash',
        ], $this->submitter);
        $reviewed = ApprovalWorkflowService::approveFirstStage($request, $this->reviewer, cashReceived: true);
        DB::statement("CREATE TEMP TRIGGER fail_saving_payment BEFORE INSERT ON installment_payments BEGIN SELECT RAISE(ABORT, 'payment failure'); END");
        try {
            ApprovalWorkflowService::approveManager($reviewed, $this->layer1Manager);
            $this->fail('Simulated payment failure did not roll back');
        } catch (QueryException $e) {
            $this->assertStringContainsString('payment failure', $e->getMessage());
        } finally {
            DB::statement('DROP TRIGGER fail_saving_payment');
        }
        $this->assertEquals(20000, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertSame('held', $reviewed->fresh()->metadata['direct_cash']['state']);
        $this->assertEquals(300, $schedule->fresh()->remaining_amount);
        ApprovalWorkflowService::approveManager($reviewed->fresh(), $this->layer1Manager);
        $this->assertEquals(20300, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertEquals(0, $schedule->fresh()->remaining_amount);
        $this->assertEquals(0, $contract->fresh()->remaining_amount);
    }

    public function test_return_before_receipt_and_legacy_reservations_share_one_balance(): void
    {
        $input = $this->directInput();
        $legacy = $this->legacyRequest(['collector_employee_id' => $this->submitterEmployee->id] + $input);
        $new = InstallmentApprovalService::submitRepayment($input, $this->submitter);
        $reserved = fn () => InstallmentApprovalReservationService::reservedForInstallmentHalalas($input['installment_id']);
        $this->assertSame(111100, $reserved());
        $returned = ApprovalWorkflowService::returnRequest($new, $this->reviewer, 'Check payer');
        $this->assertSame(55550, $reserved());
        $this->assertArrayNotHasKey('direct_cash', $returned->metadata);
        $this->assertTrue(InstallmentApprovalData::fromRequest($returned)->isDirectCash());
        $this->assertFalse(InstallmentApprovalData::fromRequest($legacy)->isDirectCash());
        $this->expectException(ValidationException::class);
        InstallmentApprovalService::submitRepayment(['amount' => 1666.51] + $input, $this->submitter);
    }

    public function test_direct_cash_review_screen_requires_acknowledgment(): void
    {
        $request = InstallmentApprovalService::submitRepayment($this->directInput(), $this->submitter);
        $this->actingAs($this->reviewer);
        Livewire::test(ViewFinancialApprovalRequest::class, ['record' => $request->id])
            ->assertSee(__('direct_cash.waiting'))
            ->callAction('approve_treasury', ['cash_received' => false])
            ->assertHasActionErrors(['cash_received']);
        $this->assertSame(FinancialApprovalStatus::PENDING_TREASURY, $request->fresh()->status);
        Livewire::test(ViewFinancialApprovalRequest::class, ['record' => $request->id])
            ->callAction('approve_treasury', ['cash_received' => true])
            ->assertHasNoActionErrors()
            ->assertSee(__('direct_cash.held'));
        $this->assertSame('held', $request->fresh()->metadata['direct_cash']['state']);
        $this->actingAs($this->layer1Manager);
        Livewire::test(ViewFinancialApprovalRequest::class, ['record' => $request->id])
            ->callAction('approve_manager')
            ->assertHasNoActionErrors()
            ->assertSee(__('direct_cash.posted'));
    }

    public function test_direct_cash_requires_explicit_receipt_and_posts_once(): void
    {
        $input = $this->directInput();
        $submit = fn () => InstallmentApprovalService::submitRepayment($input, $this->submitter, attemptKey: 'direct-1');
        $request = $submit();
        $this->assertEquals($request->id, $submit()->id);
        $this->assertSame(55550, InstallmentApprovalReservationService::reservedForInstallmentHalalas($input['installment_id']));
        try {
            ApprovalWorkflowService::approveFirstStage($request, $this->reviewer);
            $this->fail('Missing acknowledgment');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cash_received', $e->errors());
        }
        $reviewed = ApprovalWorkflowService::approveFirstStage($request, $this->reviewer, cashReceived: true);
        $this->assertSame('held', $reviewed->metadata['direct_cash']['state']);
        $this->assertEquals(20000, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertEquals(2222, $reviewed->installment->remaining_amount);
        $done = ApprovalWorkflowService::approveManager($reviewed, $this->layer1Manager);
        ApprovalWorkflowService::approveManager($reviewed, $this->layer1Manager);
        $this->assertEquals($done->id, $submit()->id);
        $this->assertSame('posted', $done->metadata['direct_cash']['state']);
        $this->assertEquals(20555.50, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertEquals(1666.50, $done->installment->remaining_amount);
        $this->assertSame(0, InstallmentApprovalReservationService::reservedForInstallmentHalalas($input['installment_id']));
        $this->assertEquals(1, InstallmentPayment::where('financial_approval_request_id', $done->id)->count());
        $this->assertNull($done->installmentPayment->financial_receipt_id);
        $this->assertNotNull($done->installmentPayment->treasury_transaction_id);
        $this->assertEquals(0, FinancialReceipt::forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $done->id)->count());
        $this->assertDatabaseCount('cash_handovers', 0);
    }

    public function test_received_cash_survives_return_until_documented_refund(): void
    {
        $input = $this->directInput();
        $request = InstallmentApprovalService::submitRepayment($input, $this->submitter);
        $reviewed = ApprovalWorkflowService::approveFirstStage($request, $this->reviewer, cashReceived: true);
        $returned = ApprovalWorkflowService::returnRequest($reviewed, $this->layer1Manager, 'Correct notes');
        $reserved = fn () => InstallmentApprovalReservationService::reservedForInstallmentHalalas($input['installment_id']);
        $this->assertSame(55550, $reserved());
        try {
            InstallmentApprovalService::resubmitReturned($returned, ['amount' => 1] + $input, $this->submitter);
            $this->fail('Must not change received amount');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cash', $e->errors());
        }
        $child = InstallmentApprovalService::resubmitReturned($returned, ['description' => 'Fixed'] + $input, $this->submitter);
        $this->assertSame('transferred', $returned->fresh()->metadata['direct_cash']['state']);
        $this->assertSame(55550, $reserved());
        $reviewed = ApprovalWorkflowService::approveFirstStage($child, $this->reviewer, cashReceived: true);
        $this->assertSame($request->id, $reviewed->metadata['direct_cash']['origin_request_id']);
        $rejected = ApprovalWorkflowService::rejectRequest($reviewed, $this->layer1Manager, 'Return cash');
        $this->assertSame(55550, $reserved());
        Storage::fake('local');
        $path = 'private/installment-refund-proofs/test.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 test');
        $refund = fn () => InstallmentDirectCashService::refund($rejected, $this->reviewer, 'Cash returned', 'Payer', $path);
        $refund();
        $this->assertSame(0, $reserved());
        $this->assertEquals(20000, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertEquals(2222, $rejected->installment->remaining_amount);
        $this->expectException(AuthorizationException::class);
        $refund();
    }

    public function test_cash_repayment_custody_early_handover_block_and_partial_handover_after_execution(): void
    {
        // Contract with down_payment 2000 out of 10000 -> remaining 8000; then cash repayment 500 -> remaining 7500
        $contract = Installment::create([
            'transaction_type' => 'installment',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 10000,
            'down_payment' => 2000,
            'months_count' => 1,
            'status' => InstallmentStatus::OPEN,
        ]);
        $this->assertEquals(8000.00, (float) $contract->remaining_amount);

        // Direct InstallmentPayment creation is blocked
        try {
            InstallmentPayment::create([
                'company_id' => $this->companyA->id,
                'employee_id' => $this->beneficiaryEmployee->id,
                'installment_id' => $contract->id,
                'amount' => 500,
                'payment_source' => InstallmentPaymentSource::CASH,
            ]);
            $this->fail('Direct InstallmentPayment creation should be blocked.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('financial_approval_request_id', $e->errors());
        }

        // Payroll deduction is rejected
        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $contract->id,
                'amount' => 500,
                'payment_source' => 'payroll_deduction',
            ], $this->submitter);
            $this->fail('payroll_deduction must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment_source', $e->errors());
        }

        // Submit cash repayment 500 -> custody recorded immediately, contract still 8000, treasury still 20000
        $req = $this->legacyRequest([
            'installment_id' => $contract->id,
            'amount' => 500,
            'payment_source' => 'cash',
            'collector_employee_id' => $this->submitterEmployee->id,
            'payer_name' => 'Ahmed Beneficiary',
        ]);

        $receipt = FinancialReceipt::forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $req->id)->firstOrFail();
        $this->assertEquals(FinancialReceiptStatus::CONFIRMED, $receipt->status);
        $this->assertEquals(8000.00, (float) $contract->fresh()->remaining_amount);
        $this->assertEquals(20000.00, FinancialTreasuryService::balance($this->companyA->id));

        // Early handover is blocked from both availableForSource and CashHandoverService::request
        $this->assertCount(0, FinancialReceiptService::availableForSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $req->id));
        try {
            CashHandoverService::request([$receipt->id => 500], ['request_key' => 'early-hnd-1'], $this->submitter);
            $this->fail('Early handover before execution must be blocked.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }

        // Approve Stage 1 & Stage 2 -> remaining becomes 7500, treasury STILL 20000 until handover
        $req = ApprovalWorkflowService::approveFirstStage($req, $this->reviewer);
        $req = ApprovalWorkflowService::approveManager($req, $this->layer1Manager);

        $this->assertEquals(7500.00, (float) $contract->fresh()->remaining_amount);
        $this->assertEquals(500.00, (float) $contract->fresh()->paid_amount);
        $this->assertEquals(20000.00, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertEquals(1, InstallmentPayment::where('installment_id', $contract->id)->count());

        // Now handover is allowed (test partial 300 then remaining 200)
        $this->assertCount(1, FinancialReceiptService::availableForSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $req->id));
        $hnd1 = CashHandoverService::request([$receipt->id => 300], ['request_key' => 'hnd-part-1'], $this->submitter);
        $sig1 = CashHandoverService::signatureCodeForDelivery($hnd1, $this->submitter);
        CashHandoverService::confirm($hnd1, ['confirmation_key' => 'conf-1', 'signature_code' => $sig1], $this->reviewer);
        $this->assertEquals(20300.00, FinancialTreasuryService::balance($this->companyA->id));

        $hnd2 = CashHandoverService::request([$receipt->id => 200], ['request_key' => 'hnd-part-2'], $this->submitter);
        $sig2 = CashHandoverService::signatureCodeForDelivery($hnd2, $this->submitter);
        CashHandoverService::confirm($hnd2, ['confirmation_key' => 'conf-2', 'signature_code' => $sig2], $this->reviewer);
        $this->assertEquals(20500.00, FinancialTreasuryService::balance($this->companyA->id));

        // Exceeding custody is rejected
        try {
            CashHandoverService::request([$receipt->id => 1], ['request_key' => 'hnd-part-3'], $this->submitter);
            $this->fail('Handover exceeding receipt amount must fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }
    }

    public function test_bank_repayment_early_confirm_block_duplicate_reference_and_pending_bank_cancellation_on_rejection(): void
    {
        $contract = Installment::create([
            'transaction_type' => 'installment',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 5000,
            'months_count' => 1,
            'status' => InstallmentStatus::OPEN,
        ]);

        // Submit bank repayment 500
        $req1 = InstallmentApprovalService::submitRepayment([
            'installment_id' => $contract->id,
            'amount' => 500,
            'payment_source' => 'bank',
            'reference_number' => '00991234',
            'destination_type' => 'company_bank',
            'destination_reference' => 'SA-IBAN-01',
            'proof_path' => 'private/proofs/bank1.pdf',
        ], $this->submitter);

        $receipt1 = FinancialReceipt::forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $req1->id)->firstOrFail();
        $this->assertEquals(FinancialReceiptStatus::PENDING_CONFIRMATION, $receipt1->status);
        $this->assertEquals('00991234', $receipt1->reference_number);

        // Early bank confirmation outside manager execution is strictly blocked
        try {
            FinancialReceiptService::confirm($receipt1, [], $this->reviewer);
            $this->fail('Early bank confirmation must be blocked.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Duplicate reference within same company is rejected
        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $contract->id,
                'amount' => 500,
                'payment_source' => 'bank',
                'reference_number' => '  00991234 ',
                'destination_type' => 'company_bank',
                'destination_reference' => 'SA-IBAN-01',
                'proof_path' => 'private/proofs/bank2.pdf',
            ], $this->submitter);
            $this->fail('Duplicate bank reference in same company must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reference_number', $e->errors());
        }

        // Reject req1 -> receipt stays PENDING_CONFIRMATION, general FinancialReceiptService::reverse() STILL rejects PENDING_CONFIRMATION!
        $req1 = ApprovalWorkflowService::rejectRequest($req1, $this->reviewer, 'Wrong contract selected');
        $this->assertEquals(FinancialApprovalStatus::REJECTED, $req1->status);
        $this->assertEquals(FinancialReceiptStatus::PENDING_CONFIRMATION, $receipt1->fresh()->status);

        // Reference is STILL locked by rejection alone
        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $contract->id,
                'amount' => 500,
                'payment_source' => 'bank',
                'reference_number' => '00991234',
                'destination_type' => 'company_bank',
                'destination_reference' => 'SA-IBAN-01',
                'proof_path' => 'private/proofs/bank3.pdf',
            ], $this->submitter);
            $this->fail('Rejection alone must not free bank reference.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reference_number', $e->errors());
        }

        // General reverse() remains guarded (only confirmed receipts)
        try {
            FinancialReceiptService::reverse($receipt1->fresh(), 'Try direct reverse', $this->reviewer);
            $this->fail('Direct reverse() on pending bank receipt must fail.');
        } catch (AuthorizationException|ValidationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Explicit audited cancellation of pending bank receipt on rejected request succeeds!
        $cancelled = InstallmentApprovalService::cancelRejectedPendingBankReceipt($req1, $this->reviewer, 'Verified unused bank slip');
        $this->assertEquals(FinancialReceiptStatus::REVERSED, $cancelled->status);
        $this->assertEquals(20000.00, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertDatabaseHas('financial_approval_request_logs', [
            'request_id' => $req1->id,
            'action' => 'rejected_bank_receipt_cancelled',
        ]);

        // Double cancellation is rejected
        try {
            InstallmentApprovalService::cancelRejectedPendingBankReceipt($req1, $this->reviewer, 'Second attempt');
            $this->fail('Double cancellation must fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('receipt', $e->errors());
        }

        // Now the bank reference 00991234 is freed and can be submitted & executed cleanly
        $req2 = InstallmentApprovalService::submitRepayment([
            'installment_id' => $contract->id,
            'amount' => 500,
            'payment_source' => 'bank',
            'reference_number' => '00991234',
            'destination_type' => 'company_bank',
            'destination_reference' => 'SA-IBAN-01',
            'proof_path' => 'private/proofs/bank1.pdf',
        ], $this->submitter);

        $req2 = ApprovalWorkflowService::approveFirstStage($req2, $this->reviewer);
        $req2 = ApprovalWorkflowService::approveManager($req2, $this->layer1Manager);

        $this->assertEquals(FinancialApprovalStatus::EXECUTED, $req2->status);
        $this->assertEquals(4500.00, (float) $contract->fresh()->remaining_amount);
        $this->assertEquals(20500.00, FinancialTreasuryService::balance($this->companyA->id));
        $receipt2 = FinancialReceipt::forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $req2->id)->firstOrFail();
        $this->assertEquals(FinancialReceiptStatus::CONFIRMED, $receipt2->status);
        $this->assertNotNull($req2->installmentPayment->treasury_transaction_id);
        $this->assertEquals($receipt2->id, $req2->installmentPayment->financial_receipt_id);
    }

    public function test_return_resubmit_custody_transfer_and_rejected_cash_settlement(): void
    {
        $contract = Installment::create([
            'transaction_type' => 'installment',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 3000,
            'months_count' => 1,
            'status' => InstallmentStatus::OPEN,
        ]);

        // Submit cash 500 -> Return -> Resubmit transfers the SAME receipt without creating a second one
        $req1 = $this->legacyRequest([
            'installment_id' => $contract->id,
            'amount' => 500,
            'payment_source' => 'cash',
            'collector_employee_id' => $this->submitterEmployee->id,
            'payer_name' => 'Ahmed Beneficiary',
            'description' => 'Initial note',
        ]);

        $receiptId = FinancialReceipt::forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $req1->id)->value('id');
        $req1 = ApprovalWorkflowService::returnRequest($req1, $this->reviewer, 'Fix description');
        $this->assertEquals(FinancialApprovalStatus::RETURNED, $req1->status);
        $this->assertEquals(3000.00, (float) $contract->fresh()->remaining_amount);

        $req2 = InstallmentApprovalService::resubmitReturned($req1, [
            'installment_id' => $contract->id,
            'amount' => 500,
            'payment_source' => 'cash',
            'collector_employee_id' => $this->submitterEmployee->id,
            'payer_name' => 'Ahmed Beneficiary',
            'description' => 'Corrected note',
        ], $this->submitter, 'Corrected note');

        $this->assertEquals($req1->id, $req2->parent_request_id);
        $this->assertEquals(2, $req2->version);
        $this->assertEquals(1, FinancialReceipt::where('source_type', FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL)->count());
        $this->assertEquals($req2->id, FinancialReceipt::findOrFail($receiptId)->source_id);

        // Second resubmit on same parent is blocked
        try {
            InstallmentApprovalService::resubmitReturned($req1, [
                'installment_id' => $contract->id,
                'amount' => 500,
                'payment_source' => 'cash',
                'collector_employee_id' => $this->submitterEmployee->id,
                'payer_name' => 'Ahmed Beneficiary',
            ], $this->submitter);
            $this->fail('Duplicate resubmission must fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parent_request_id', $e->errors());
        }

        // Now reject req2 and settle cash custody with documented refund
        $req2 = ApprovalWorkflowService::rejectRequest($req2, $this->reviewer, 'Duplicate collection');
        $settled = InstallmentApprovalService::settleRejectedCashReceipt(
            request: $req2,
            actor: $this->reviewer,
            reason: 'Returned cash to employee',
            recipientName: 'Ahmed Beneficiary',
            proofPath: 'private/refunds/signed-1.pdf',
        );

        $this->assertEquals(FinancialReceiptStatus::REVERSED, $settled->status);
        $this->assertEquals(3000.00, (float) $contract->fresh()->remaining_amount);
        $this->assertEquals(20000.00, FinancialTreasuryService::balance($this->companyA->id));
    }

    public function test_reservations_schedule_limits_ledger_mismatch_submitter_exclusion_and_ai_tools(): void
    {
        // 1. Reservation limit: remaining 500 -> 400 accepted, 400 rejected, 100 accepted
        $c500 = Installment::create([
            'transaction_type' => 'installment',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 500,
            'months_count' => 1,
            'status' => InstallmentStatus::OPEN,
        ]);

        InstallmentApprovalService::submitRepayment([
            'installment_id' => $c500->id,
            'amount' => 400,
            'payment_source' => 'cash',
            'collector_employee_id' => $this->submitterEmployee->id,
            'payer_name' => 'Ahmed Beneficiary',
        ], $this->submitter);

        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $c500->id,
                'amount' => 400,
                'payment_source' => 'cash',
                'collector_employee_id' => $this->submitterEmployee->id,
                'payer_name' => 'Ahmed Beneficiary',
            ], $this->submitter);
            $this->fail('Over-reservation should be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $req100 = InstallmentApprovalService::submitRepayment([
            'installment_id' => $c500->id,
            'amount' => 100,
            'payment_source' => 'cash',
            'collector_employee_id' => $this->submitterEmployee->id,
            'payer_name' => 'Ahmed Beneficiary',
        ], $this->submitter);
        $this->assertEquals(100.00, (float) $req100->total_amount);

        // 2. Scheduled contract: remaining 1000, schedule remaining 200 -> 201 rejected, empty schedule rejected
        $cSched = Installment::create([
            'transaction_type' => 'advance',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 1000,
            'months_count' => 5,
            'status' => InstallmentStatus::OPEN,
        ]);
        $sched = InstallmentSchedule::create([
            'installment_id' => $cSched->id,
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'installment_order' => 1,
            'due_date' => now()->toDateString(),
            'amount' => 200,
            'paid_amount' => 0,
            'remaining_amount' => 200,
            'status' => 'pending',
        ]);

        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $cSched->id,
                'installment_schedule_id' => $sched->id,
                'amount' => 201,
                'payment_source' => 'cash',
                'collector_employee_id' => $this->submitterEmployee->id,
                'payer_name' => 'Ahmed Beneficiary',
            ], $this->submitter);
            $this->fail('Amount exceeding schedule remaining must fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $cSched->id,
                'amount' => 100,
                'payment_source' => 'cash',
                'collector_employee_id' => $this->submitterEmployee->id,
                'payer_name' => 'Ahmed Beneficiary',
            ], $this->submitter);
            $this->fail('Omitting schedule_id on scheduled contract must fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('installment_schedule_id', $e->errors());
        }

        // 3. Legacy ledger mismatch (paid_amount != sum(payments)) blocks repayment
        $cMismatch = Installment::create([
            'transaction_type' => 'installment',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 1000,
            'months_count' => 1,
            'status' => InstallmentStatus::OPEN,
        ]);
        DB::table('installments')->where('id', $cMismatch->id)->update(['paid_amount' => 200, 'remaining_amount' => 800]);

        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $cMismatch->id,
                'amount' => 100,
                'payment_source' => 'cash',
                'collector_employee_id' => $this->submitterEmployee->id,
                'payer_name' => 'Ahmed Beneficiary',
            ], $this->submitter);
            $this->fail('Ledger mismatch must block repayment.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('installment_id', $e->errors());
        }

        // 4. Submitter cannot review own request even if given reviewer permission
        $this->submitter->givePermissionTo('update_treasury_transaction');
        try {
            ApprovalWorkflowService::approveFirstStage($req100, $this->submitter);
            $this->fail('Submitter must not review own request.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // 5. AI Tool CreateInstallmentPaymentTool submits approval request instead of executing directly, rejects overpaid
        $this->actingAs($this->submitter);
        $paymentTool = new CreateInstallmentPaymentTool;
        $overRes = $paymentTool->execute([
            'employee_identifier' => 'Ahmed Beneficiary',
            'installment_number' => $cSched->installment_number,
            'installment_schedule_id' => $sched->id,
            'amount' => 250,
            'payment_source' => 'cash',
        ]);
        $this->assertFalse($overRes['success']);

        $okRes = $paymentTool->execute([
            'employee_identifier' => 'Ahmed Beneficiary',
            'installment_number' => $cSched->installment_number,
            'installment_schedule_id' => $sched->id,
            'amount' => 150,
            'payment_source' => 'cash',
        ]);
        $this->assertTrue($okRes['success']);
        $this->assertEquals(FinancialApprovalStatus::PENDING_TREASURY->value, $okRes['details']['status']);
        $this->assertEquals(0, InstallmentPayment::where('installment_id', $cSched->id)->count());

        // AI Tool CreateInstallmentTool blocks unauthorized company
        $this->actingAs($this->otherCompanyUser);
        $instTool = new CreateInstallmentTool;
        $denied = $instTool->execute([
            'employee_identifier' => 'Ahmed Beneficiary',
            'company_id' => $this->companyA->id,
            'total_amount' => 1000,
        ]);
        $this->assertFalse($denied['success']);
    }

    public function test_review_fixes_beneficiary_transfer_collector_validation_proof_preview_and_no_overflow_dates(): void
    {
        // Finding #5: 2026-01-31 + 3 months -> 2026-01-31, 2026-02-28, 2026-03-31 (no Feb skip) + final_due_date matches
        $janReq = InstallmentApprovalService::submitAdvanceDisbursement([
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 3000,
            'down_payment' => 0,
            'months_count' => 3,
            'installment_date' => '2026-01-31',
            'start_due_date' => '2026-01-31',
            'payment_method' => 'cash',
        ], $this->submitter);
        $janReq = ApprovalWorkflowService::approveFirstStage($janReq, $this->reviewer);
        $janReq = ApprovalWorkflowService::approveManager($janReq, $this->layer1Manager);

        $janInst = $janReq->disbursedInstallment()->with('schedules')->firstOrFail();
        $dueDates = $janInst->schedules()->orderBy('installment_order')->pluck('due_date')->map(fn ($d) => $d->toDateString())->all();
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], $dueDates);
        $this->assertEquals('2026-03-31', $janInst->final_due_date->toDateString());

        // Finding #2: Beneficiary employee transferred from Company A to Company B before final approval aborts disbursement
        $transferReq = InstallmentApprovalService::submitAdvanceDisbursement([
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 1500,
            'down_payment' => 0,
            'months_count' => 3,
            'payment_method' => 'cash',
        ], $this->submitter);
        $transferReq = ApprovalWorkflowService::approveFirstStage($transferReq, $this->reviewer);

        $balanceBefore = FinancialTreasuryService::balance($this->companyA->id);
        $this->beneficiaryEmployee->update(['company_id' => $this->companyB->id]);

        try {
            ApprovalWorkflowService::approveManager($transferReq, $this->layer1Manager);
            $this->fail('Disbursement must abort when beneficiary moved to another company.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('employee_id', $e->errors());
        }
        $this->assertEquals($balanceBefore, FinancialTreasuryService::balance($this->companyA->id));
        $this->assertEquals(FinancialApprovalStatus::PENDING_MANAGER, $transferReq->fresh()->status);

        // Restore beneficiary to Company A for remaining checks
        $this->beneficiaryEmployee->update(['company_id' => $this->companyA->id]);

        // Finding #3: Collector validation rejects inactive, wrong-company, and unauthorized other collector
        $contract = Installment::create([
            'transaction_type' => 'installment',
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 2000,
            'months_count' => 1,
            'status' => InstallmentStatus::OPEN,
        ]);

        // Non-privileged staff (no company supervision) cannot assign custody to another employee
        $plainStaff = User::factory()->create(['name' => 'Plain Staff', 'user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'active']);
        $plainStaff->givePermissionTo(['create_installment_payment']);
        Employee::create(['user_id' => $plainStaff->id, 'company_id' => $this->companyA->id, 'employee_number' => 'EMP-PLAIN', 'status' => 'active']);
        try {
            InstallmentApprovalScopeService::validateCollectorForRepayment(
                $plainStaff, (int) $contract->company_id, $this->beneficiaryEmployee->id);
            $this->fail('Non-privileged submitter must not assign custody to another collector.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('collector_employee_id', $e->errors());
        }

        // Super admin assigning an inactive collector is rejected
        $inactiveUser = User::factory()->create(['name' => 'Inactive Col', 'user_type' => UserType::SAUDI_EMPLOYEE, 'status' => 'inactive']);
        $inactiveEmp = Employee::create(['user_id' => $inactiveUser->id, 'company_id' => $this->companyA->id, 'employee_number' => 'EMP-INACT', 'status' => 'inactive']);
        try {
            InstallmentApprovalScopeService::validateCollectorForRepayment(
                $this->superAdmin, (int) $contract->company_id, $inactiveEmp->id);
            $this->fail('Inactive collector must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('collector_employee_id', $e->errors());
        }

        // Super admin assigning a collector from Company B is rejected
        $empB = Employee::where('company_id', $this->companyB->id)->firstOrFail();
        try {
            InstallmentApprovalScopeService::validateCollectorForRepayment(
                $this->superAdmin, (int) $contract->company_id, $empB->id);
            $this->fail('Collector from another company must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('collector_employee_id', $e->errors());
        }

        // Finding #4: Secure proof preview/download authorized for reviewer & blocked (403) for unauthorized user
        Storage::fake('local');
        $proofPath = 'private/installment-repayment-proofs/slip-test.pdf';
        Storage::disk('local')->put($proofPath, '%PDF-1.4 test proof content');

        $bankReq = InstallmentApprovalService::submitRepayment([
            'installment_id' => $contract->id,
            'amount' => 300,
            'payment_source' => 'bank',
            'reference_number' => 'REF-PROOF-001',
            'destination_type' => 'company_bank',
            'destination_reference' => 'SA-IBAN-99',
            'proof_path' => $proofPath,
        ], $this->submitter);

        $this->actingAs($this->reviewer)
            ->get(route('financial-approvals.proof', ['financialApprovalRequest' => $bankReq, 'kind' => 'request']))
            ->assertOk();

        $this->actingAs($this->otherCompanyUser)
            ->get(route('financial-approvals.proof', ['financialApprovalRequest' => $bankReq, 'kind' => 'request']))
            ->assertForbidden();

        // Finding #6: Indexed normalized bank reference catches case + repeated internal whitespace (including legacy un-normalized rows)
        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $contract->id,
                'amount' => 300,
                'payment_source' => 'bank',
                'reference_number' => '  ref-proof-001 ',
                'destination_type' => 'company_bank',
                'destination_reference' => 'SA-IBAN-99',
                'proof_path' => $proofPath,
            ], $this->submitter);
            $this->fail('Case/whitespace duplicate bank reference must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reference_number', $e->errors());
        }

        // Legacy row with repeated internal spaces and NULL normalized_reference_number is also caught
        DB::table('financial_receipts')->insert([
            'company_id' => $this->companyA->id,
            'source_type' => FinancialReceipt::SOURCE_INVOICE,
            'source_id' => 9999,
            'receipt_number' => 'RCP-LEGACY-SPACES',
            'request_key' => 'legacy-spaces-key',
            'amount' => 100,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            'status' => FinancialReceiptStatus::CONFIRMED->value,
            'reference_number' => '  001   234  ',
            'normalized_reference_number' => null,
            'received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            InstallmentApprovalService::submitRepayment([
                'installment_id' => $contract->id,
                'amount' => 300,
                'payment_source' => 'bank',
                'reference_number' => '001 234',
                'destination_type' => 'company_bank',
                'destination_reference' => 'SA-IBAN-99',
                'proof_path' => $proofPath,
            ], $this->submitter);
            $this->fail('Legacy bank reference with repeated internal spaces must be caught.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reference_number', $e->errors());
        }

        // Finding #4 hardening: HTML proof is forced to attachment download (never inline), and paths outside private installment dirs return 404
        $htmlPath = 'private/installment-repayment-proofs/unsafe.html';
        Storage::disk('local')->put($htmlPath, '<html><script>alert(1)</script></html>');
        FinancialReceipt::forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $bankReq->id)->update(['proof_path' => $htmlPath]);

        $htmlResp = $this->actingAs($this->reviewer)
            ->get(route('financial-approvals.proof', ['financialApprovalRequest' => $bankReq, 'kind' => 'request']));
        $htmlResp->assertOk();
        $this->assertStringContainsString('attachment', strtolower((string) $htmlResp->headers->get('content-disposition')));

        Storage::disk('local')->put('other-dir/secret.pdf', '%PDF-1.4 secret');
        FinancialReceipt::forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, $bankReq->id)->update(['proof_path' => 'other-dir/secret.pdf']);
        $this->actingAs($this->reviewer)
            ->get(route('financial-approvals.proof', ['financialApprovalRequest' => $bankReq, 'kind' => 'request']))
            ->assertNotFound();
    }
}
