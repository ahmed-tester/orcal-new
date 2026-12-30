<?php

namespace Tests\Feature;

use App\Enums\FinancialCashDirection;
use App\Enums\PaymentItemCategory;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\Financial\Approvals\ApprovalWorkflowService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Installments\InstallmentApprovalService;
use App\Services\Notifications\TargetedNotificationEligibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InstallmentApprovalNotificationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private User $superAdmin;

    private User $inactiveSuperAdmin;

    private User $submitter;

    private User $reviewer;

    private User $layer1Manager;

    private User $unrelatedUser;

    private Employee $beneficiaryEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'view_any_installment',
            'create_installment',
            'update_installment',
            'view_any_installment_payment',
            'create_installment_payment',
            'update_installment_payment',
            'update_treasury_transaction',
            'view_financial_request',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        Role::findOrCreate('Super Admin', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->companyA = Company::create(['trade_name' => 'Alpha Co', 'status' => 'active']);

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin',
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
        $this->superAdmin->assignRole('Super Admin');
        $this->actingAs($this->superAdmin);

        $this->inactiveSuperAdmin = User::factory()->create([
            'name' => 'Inactive Super Admin',
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'inactive',
        ]);

        $this->layer1Manager = User::factory()->create([
            'name' => 'Layer 1 Manager',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $mgrEmp = Employee::create([
            'user_id' => $this->layer1Manager->id,
            'company_id' => $this->companyA->id,
            'employee_number' => 'EMP-MGR-N1',
            'status' => 'active',
        ]);

        $layer1Dept = Department::create([
            'name' => 'Group Admin',
            'is_global' => true,
            'status' => 'active',
            'manager_id' => $mgrEmp->id,
        ]);
        $layer2Dept = Department::create([
            'name' => 'Finance Division',
            'parent_id' => $layer1Dept->id,
            'is_global' => true,
            'status' => 'active',
        ]);
        $layer3Dept = Department::create([
            'name' => 'Alpha Treasury',
            'parent_id' => $layer2Dept->id,
            'company_id' => $this->companyA->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $layer3Dept->companies()->sync([$this->companyA->id]);

        $this->reviewer = User::factory()->create([
            'name' => 'Treasury Reviewer',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->reviewer->givePermissionTo(['update_treasury_transaction']);
        Employee::create([
            'user_id' => $this->reviewer->id,
            'company_id' => $this->companyA->id,
            'department_id' => $layer3Dept->id,
            'employee_number' => 'EMP-REV-N1',
            'status' => 'active',
        ]);

        $this->submitter = User::factory()->create([
            'name' => 'Installment Submitter',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->submitter->givePermissionTo([
            'view_any_installment',
            'create_installment',
            'view_any_installment_payment',
            'create_installment_payment',
        ]);
        Employee::create([
            'user_id' => $this->submitter->id,
            'company_id' => $this->companyA->id,
            'department_id' => $layer3Dept->id,
            'employee_number' => 'EMP-SUB-N1',
            'status' => 'active',
        ]);

        $this->unrelatedUser = User::factory()->create([
            'name' => 'Unrelated User',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        $beneficiaryUser = User::factory()->create([
            'name' => 'Beneficiary User',
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);
        $this->beneficiaryEmployee = Employee::create([
            'user_id' => $beneficiaryUser->id,
            'company_id' => $this->companyA->id,
            'employee_number' => 'EMP-BEN-N1',
            'status' => 'active',
        ]);

        FinancialTreasuryService::post(
            companyId: $this->companyA->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 50000,
            description: 'Opening balance',
            category: PaymentItemCategory::OTHER,
        );
    }

    public function test_real_database_notifications_deliver_to_treasury_reviewer_super_admin_and_manager_with_valid_action_url(): void
    {
        // 1. Submit advance disbursement -> both Treasury Reviewer and active Super Admin receive real DB notifications
        $request = InstallmentApprovalService::submitAdvanceDisbursement([
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 3000,
            'down_payment' => 0,
            'months_count' => 3,
            'payment_method' => 'cash',
        ], $this->submitter);

        $this->assertNotificationDelivered($this->reviewer, 'InstallmentApprovalSubmitted', $request->id);
        $this->assertNotificationDelivered($this->superAdmin, 'InstallmentApprovalSubmitted', $request->id);
        $this->assertDatabaseMissing('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $this->inactiveSuperAdmin->id,
        ]);
        $this->assertDatabaseMissing('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $this->unrelatedUser->id,
        ]);

        // Legacy stage alias 'treasury_reviewer' remains accepted for already-queued notifications
        $denial = null;
        $this->assertTrue(TargetedNotificationEligibilityService::isEligibleForFinancialApproval(
            $this->reviewer,
            $request,
            ['approval_stage' => 'treasury_reviewer', 'approval_version' => 1],
            $denial,
        ), 'Legacy treasury_reviewer stage must remain eligible; got denial: '.($denial ?? 'none'));

        // 2. First stage treasury approval -> Layer 1 Manager and active Super Admin receive real DB notifications
        $reviewed = ApprovalWorkflowService::approveFirstStage($request, $this->reviewer);

        $this->assertNotificationDelivered($this->layer1Manager, 'InstallmentApprovalManagerPending', $reviewed->id);
        $this->assertNotificationDelivered($this->superAdmin, 'InstallmentApprovalManagerPending', $reviewed->id);

        // 3. Final manager approval -> Submitter, Treasury Reviewer, and active Super Admin receive real DB notifications
        $executed = ApprovalWorkflowService::approveManager($reviewed, $this->layer1Manager);

        $this->assertNotificationDelivered($this->submitter, 'InstallmentApprovalExecuted', $executed->id);
        $this->assertNotificationDelivered($this->reviewer, 'InstallmentApprovalExecuted', $executed->id);
        $this->assertNotificationDelivered($this->superAdmin, 'InstallmentApprovalExecuted', $executed->id);
    }

    public function test_reroute_and_return_deliver_real_database_notifications_to_super_admin_and_workflow_actors(): void
    {
        $request = InstallmentApprovalService::submitAdvanceDisbursement([
            'beneficiary_type' => 'internal',
            'company_id' => $this->companyA->id,
            'employee_id' => $this->beneficiaryEmployee->id,
            'total_amount' => 2000,
            'down_payment' => 0,
            'months_count' => 2,
            'payment_method' => 'cash',
        ], $this->submitter);

        // Reroute by submitter -> reviewer and active super admin get notified for version 2
        $rerouted = ApprovalWorkflowService::reroute($request, $this->submitter, 'Refresh treasury routing');

        $this->assertNotificationDelivered($this->reviewer, 'InstallmentApprovalRerouted', $rerouted->id);
        $this->assertNotificationDelivered($this->superAdmin, 'InstallmentApprovalRerouted', $rerouted->id);

        // Return by reviewer -> submitter and active super admin get notified
        $returned = ApprovalWorkflowService::returnRequest($rerouted, $this->reviewer, 'Missing justification');

        $this->assertNotificationDelivered($this->submitter, 'InstallmentApprovalReturned', $returned->id);
        $this->assertNotificationDelivered($this->superAdmin, 'InstallmentApprovalReturned', $returned->id);
    }

    private function assertNotificationDelivered(User $recipient, string $eventKey, int $requestId): void
    {
        $rows = DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $recipient->id)
            ->get();

        $matched = $rows->first(function ($row) use ($eventKey, $requestId): bool {
            $data = json_decode((string) $row->data, true);

            return is_array($data)
                && ($data['event_key'] ?? null) === $eventKey
                && (int) ($data['record_id'] ?? 0) === $requestId;
        });

        $this->assertNotNull(
            $matched,
            "Expected notification [{$eventKey}] for user [{$recipient->name}] on request #{$requestId}, but none was saved.",
        );

        $payload = json_decode((string) $matched->data, true);
        $this->assertNotEmpty(
            $payload['action_url'] ?? null,
            "Expected non-empty action_url in notification [{$eventKey}] for user [{$recipient->name}].",
        );
        $this->assertStringContainsString(
            '/'.$requestId,
            (string) ($payload['action_url'] ?? ''),
        );
    }
}
