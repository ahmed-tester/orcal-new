<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\AI\GeminiProcessorService;
use App\Services\AI\GeminiToolRegistry;
use App\Services\AI\Tools\DisburseSalaryTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DisburseSalaryToolRejectionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $superAdmin;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'trade_name' => 'شركة اختبار الصرف',
            'commercial_register' => '1010101010',
            'is_active' => true,
        ]);

        $this->superAdmin = User::create([
            'name' => 'مدير اختبار',
            'email' => 'admin.disburse.test@example.com',
            'password' => bcrypt('password'),
            'user_type' => UserType::ADMIN,
            'company_id' => $this->company->id,
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $employeeUser = User::create([
            'name' => 'أحمد محمد الاختباري',
            'email' => 'emp.disburse.test@example.com',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);

        $this->employee = Employee::create([
            'user_id' => $employeeUser->id,
            'company_id' => $this->company->id,
            'employee_number' => 'EMP-DISB-001',
            'basic_salary' => 5000,
        ]);

        $this->actingAs($this->superAdmin);
    }

    public function test_direct_disbursement_rejects_without_creating_payroll_record_when_none_exists(): void
    {
        Notification::fake();
        Queue::fake();

        $tool = new DisburseSalaryTool;

        $scenarios = [
            // With explicit payroll_month
            [
                'employee_identifier' => 'EMP-DISB-001',
                'amount' => 5000,
                'payroll_month' => '2026-10',
                'payment_date' => '2026-10-28',
                'payment_method' => 'bank_transfer',
            ],
            // Without payroll_month
            [
                'employee_identifier' => 'EMP-DISB-001',
                'amount' => 5000,
                'payment_date' => '2026-10-28',
                'payment_method' => 'cash',
            ],
            // With malformed date/month (must not throw or leak exception details)
            [
                'employee_identifier' => 'EMP-DISB-001',
                'amount' => 5000,
                'payroll_month' => 'invalid-month',
                'payment_date' => 'not-a-date',
            ],
        ];

        foreach ($scenarios as $arguments) {
            $result = $tool->execute($arguments);

            $this->assertFalse($result['success']);
            $this->assertSame(__('financial.errors.payroll_requires_approval_workflow'), $result['message']);
        }

        $this->assertSame(0, PayrollRecord::count());
        $this->assertSame(0, PayrollPayment::count());
        $this->assertSame(0, FinancialApprovalRequestItem::count());
        $this->assertSame(0, TreasuryTransaction::count());
        $this->assertSame(0, FinancialApprovalRequest::count());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_direct_disbursement_rejects_without_mutating_existing_unpaid_payroll_record(): void
    {
        Notification::fake();
        Queue::fake();

        $record = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'payroll_month' => '2026-10-01',
            'record_date' => '2026-10-25',
            'basic_salary' => 5000,
            'operation_type' => 'payroll',
            'payment_status' => PaymentStatus::UNPAID,
            'paid_amount' => 0,
            'notes' => 'مسير تجريبي قبل المحاولة',
        ]);

        $beforeSnapshot = $record->fresh()->only([
            'id',
            'company_id',
            'employee_id',
            'basic_salary',
            'paid_amount',
            'payment_status',
            'notes',
        ]);

        $tool = new DisburseSalaryTool;

        foreach ([
            [
                'employee_identifier' => 'EMP-DISB-001',
                'amount' => 2500,
                'payroll_month' => '2026-10',
                'payment_date' => '2026-10-28',
            ],
            [
                'employee_identifier' => 'EMP-DISB-001',
                'amount' => 2500,
                'payment_date' => '2026-10-28',
            ],
        ] as $arguments) {
            $result = $tool->execute($arguments);

            $this->assertFalse($result['success']);
            $this->assertSame(__('financial.errors.payroll_requires_approval_workflow'), $result['message']);
        }

        $this->assertSame(1, PayrollRecord::count());
        $this->assertSame($beforeSnapshot, $record->fresh()->only(array_keys($beforeSnapshot)));
        $this->assertSame(0, PayrollPayment::count());
        $this->assertSame(0, FinancialApprovalRequestItem::count());
        $this->assertSame(0, TreasuryTransaction::count());
        $this->assertSame(0, FinancialApprovalRequest::count());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_registry_and_processor_hide_declaration_but_reject_legacy_direct_calls(): void
    {
        Notification::fake();
        Queue::fake();

        $registry = new GeminiToolRegistry;

        $allDeclarations = $registry->getDeclarationsForGemini();
        $declaredNames = array_column($allDeclarations[0]['function_declarations'] ?? [], 'name');
        $this->assertNotContains('disburse_payroll_salary', $declaredNames);

        $explicitDeclarations = $registry->getDeclarationsForGemini(['disburse_payroll_salary']);
        $explicitNames = array_column($explicitDeclarations[0]['function_declarations'] ?? [], 'name');
        $this->assertNotContains('disburse_payroll_salary', $explicitNames);

        $directResult = $registry->executeTool('disburse_payroll_salary', [
            'employee_identifier' => 'EMP-DISB-001',
            'amount' => 5000,
            'payroll_month' => '2026-10',
        ]);

        $this->assertFalse($directResult['success']);
        $this->assertSame(__('financial.errors.payroll_requires_approval_workflow'), $directResult['message']);

        $processor = new GeminiProcessorService($registry);
        $batchResult = $processor->executeExtractedRecords([
            [
                'tool' => 'disburse_payroll_salary',
                'title' => 'صرف راتب تجريبي',
                'arguments' => [
                    'employee_identifier' => 'EMP-DISB-001',
                    'amount' => 5000,
                    'payroll_month' => '2026-10',
                ],
            ],
        ], ['company_id' => $this->company->id]);

        $this->assertFalse($batchResult['success']);
        $this->assertSame(0, $batchResult['success_count']);
        $this->assertSame(1, $batchResult['error_count']);
        $this->assertSame(
            __('financial.errors.payroll_requires_approval_workflow'),
            $batchResult['results'][0]['result']['message'] ?? null
        );

        $this->assertSame(0, PayrollRecord::count());
        $this->assertSame(0, PayrollPayment::count());
        $this->assertSame(0, FinancialApprovalRequestItem::count());
        $this->assertSame(0, TreasuryTransaction::count());
        $this->assertSame(0, FinancialApprovalRequest::count());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_smart_import_ui_targets_exclude_disburse_payroll_salary_in_both_locales(): void
    {
        $arTargets = __('smart_import.targets', [], 'ar');
        $enTargets = __('smart_import.targets', [], 'en');

        $this->assertIsArray($arTargets);
        $this->assertIsArray($enTargets);
        $this->assertArrayNotHasKey('disburse_payroll_salary', $arTargets);
        $this->assertArrayNotHasKey('disburse_payroll_salary', $enTargets);
    }
}
