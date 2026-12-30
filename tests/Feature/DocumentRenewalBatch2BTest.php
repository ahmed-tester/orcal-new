<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialCashDirection;
use App\Enums\GeneralStatus;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\FinancialDisbursement;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\ServiceTransaction;
use App\Models\TaskAssignmentItem;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use App\Services\Financial\FinancialDisbursementService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Notifications\TargetedNotificationEligibilityService;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalApprovalService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DocumentRenewalBatch2BTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RenewalDocumentRegistry::syncPermissionDefinitions();
        Permission::firstOrCreate(['name' => 'update_treasury_transaction', 'guard_name' => 'web']);
    }

    private function createSuperAdmin(string $email = 'super-2b@test.local'): User
    {
        return User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => 'Super Admin 2B',
                'password' => bcrypt('password'),
                'user_type' => UserType::SUPER_ADMIN,
                'status' => GeneralStatus::ACTIVE,
            ]
        );
    }

    private function createCompany(string $name, array $overrides = []): Company
    {
        return Company::query()->create(array_merge([
            'trade_name' => $name,
            'status' => GeneralStatus::ACTIVE,
        ], $overrides));
    }

    private function createSaudiEmployee(
        Company $company,
        string $name,
        string $email,
        array $employeeOverrides = [],
        array $userOverrides = [],
    ): Employee {
        $user = User::query()->create(array_merge([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => GeneralStatus::ACTIVE,
        ], $userOverrides));

        return Employee::query()->create(array_merge([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ], $employeeOverrides));
    }

    /**
     * @param  array<int, int>  $companyIds
     * @return array{root: Department, layer2: Department, layer3: Department}
     */
    private function createHierarchy(array $companyIds, ?Employee $manager = null, string $prefix = 'H1'): array
    {
        $prevUser = auth()->user();
        $this->actingAs($this->createSuperAdmin());

        $root = Department::query()->create([
            'name' => "{$prefix} Administration",
            'department_code' => "DEP1-{$prefix}-".uniqid(),
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE->value,
            'manager_id' => $manager?->id,
        ]);

        $layer2 = Department::query()->create([
            'name' => "{$prefix} Main Dept",
            'department_code' => "DEP2-{$prefix}-".uniqid(),
            'parent_id' => $root->id,
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $layer3 = Department::query()->create([
            'name' => "{$prefix} Sub Dept",
            'department_code' => "DEP3-{$prefix}-".uniqid(),
            'parent_id' => $layer2->id,
            'company_id' => count($companyIds) === 1 ? $companyIds[0] : null,
            'is_global' => false,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $layer3->companies()->sync($companyIds);

        if ($prevUser) {
            $this->actingAs($prevUser);
        } else {
            auth()->logout();
        }

        return ['root' => $root, 'layer2' => $layer2, 'layer3' => $layer3];
    }

    private function fundTreasury(Company $company, float $amount = 10000.0): TreasuryTransaction
    {
        return FinancialTreasuryService::post(
            companyId: (int) $company->id,
            direction: FinancialCashDirection::INCOMING,
            amount: $amount,
            description: 'Initial balance for test',
        );
    }

    private function createTreasuryReviewer(Company $company, string $email = 'treasury-2b@test.local'): User
    {
        $emp = $this->createSaudiEmployee($company, 'Treasury Reviewer', $email);
        $emp->user->givePermissionTo('update_treasury_transaction');

        return $emp->user->fresh();
    }

    public function test_v2_manager_without_any_of_the_9_permissions_can_view_notify_and_approve_all_11_types(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('شركة الاختبار 2B', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
            'municipality_license_expiry' => now()->subDays(5)->toDateString(),
            'civil_defense_license_expiry' => now()->subDays(5)->toDateString(),
            'metadata' => [
                'subscriptions' => [
                    'qiwa' => ['expiry_date' => now()->subDays(5)->toDateString()],
                    'absher' => ['expiry_date' => now()->subDays(5)->toDateString()],
                    'spl' => ['expiry_date' => now()->subDays(5)->toDateString()],
                ],
            ],
        ]);
        $this->fundTreasury($company, 5000.0);

        $managerEmp = $this->createSaudiEmployee($company, 'مدير الطبقة الأولى', 'l1-mgr@test.local');
        $hierarchy = $this->createHierarchy([$company->id], $managerEmp, 'MAIN');

        $supervisorEmp = $this->createSaudiEmployee($company, 'مشرف الطبقة الثالثة', 'l3-sup@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);
        $treasuryUser = $this->createTreasuryReviewer($company);

        // Confirm Layer 1 manager has ZERO of the 9 legacy renewal permissions
        $this->assertSame([], DocumentRenewalAccessService::directRenewalPermissions($managerEmp->user));
        $this->assertSame([], DocumentRenewalAccessService::roleInheritedRenewalPermissions($managerEmp->user));

        // Create an employee with all employee-level document expiries too
        $targetEmp = $this->createSaudiEmployee($company, 'موظف مستندات', 'target-emp@test.local', [
            'contract_end_date' => now()->subDays(5)->toDateString(),
        ]);
        EmployeeDetail::query()->create([
            'employee_id' => $targetEmp->id,
            'nationality' => 'سعودي',
            'iqama_expiry' => now()->subDays(5)->toDateString(),
            'insurance_expiry' => now()->subDays(5)->toDateString(),
            'work_permit_expiry' => now()->subDays(5)->toDateString(),
            'passport_expiry' => now()->subDays(5)->toDateString(),
        ]);

        DocumentRenewalRequestService::scan();

        $allRequests = UnifiedDeficiencyTask::query()->documentRenewals()->get();
        $this->assertCount(11, $allRequests);

        // Test full with_fee lifecycle on Commercial Registration
        $crRequest = $allRequests->first(fn ($r) => ($r->metadata['document_type'] ?? null) === 'commercial_registration');
        $this->assertNotNull($crRequest);
        // Sole candidate auto-assigned to supervisorEmp
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $crRequest->status);
        $this->assertSame($supervisorEmp->id, $crRequest->responsible_employee_id);

        $newExpiry = now()->addYear()->toDateString();
        $crRequest = DocumentRenewalApprovalService::submitForTreasury($supervisorEmp->user, $crRequest, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 750.00,
            'new_expiry_date' => $newExpiry,
            'payment_method' => 'bank_transfer',
            'reference_number' => 'REF-2B-001',
            'notes' => 'تجديد السجل التجاري',
        ]);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY, $crRequest->status);

        // Treasury approves review (Stage 2) -> NO deduction, NO source mutation, NO closing
        $balanceBefore = FinancialTreasuryService::balance($company->id);
        $txCountBefore = TreasuryTransaction::query()->where('company_id', $company->id)->count();

        $crRequest = DocumentRenewalApprovalService::approveTreasuryReview(
            reviewer: $treasuryUser,
            request: $crRequest,
            expectedVersion: 1,
            note: 'مراجعة مالية سليمة',
        );

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $crRequest->status);
        $this->assertSame($balanceBefore, FinancialTreasuryService::balance($company->id));
        $this->assertSame($txCountBefore, TreasuryTransaction::query()->where('company_id', $company->id)->count());
        $this->assertNotSame($newExpiry, $company->fresh()->commercial_registration_expiry?->toDateString());

        $item = TaskAssignmentItem::query()->where('renewal_request_id', $crRequest->id)->firstOrFail();
        $this->assertSame(TaskStatus::PENDING_REVIEW, $item->status);

        // Layer 1 manager WITHOUT any of the 9 permissions can view, appears in query scope, and can approve
        $this->assertTrue(DocumentRenewalAccessService::canAccessPage($managerEmp->user));
        $this->assertTrue(DocumentRenewalAccessService::canViewRequest($managerEmp->user, $crRequest));
        $this->assertTrue(DocumentRenewalAccessService::canApproveManager($managerEmp->user, $crRequest));
        $visibleIds = DocumentRenewalAccessService::scopeVisibleRequestsQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $managerEmp->user
        )->pluck('id')->all();
        $this->assertContains($crRequest->id, $visibleIds);

        // Pending manager notification was delivered to managerEmp->user
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $managerEmp->user->id,
            'notifiable_type' => User::class,
        ]);

        // Stage 3: Layer 1 manager approves -> single disbursement, source updated, task closed & scored
        $crRequest = DocumentRenewalApprovalService::approveByManager(
            manager: $managerEmp->user,
            request: $crRequest,
            expectedVersion: 1,
            note: 'اعتماد نهائي',
        );

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $crRequest->status);
        $this->assertSame($balanceBefore - 750.00, FinancialTreasuryService::balance($company->id));
        $this->assertSame($txCountBefore + 1, TreasuryTransaction::query()->where('company_id', $company->id)->count());
        $this->assertSame($newExpiry, $company->fresh()->commercial_registration_expiry?->toDateString());
        $this->assertSame(TaskStatus::COMPLETED, $item->fresh()->status);
        $this->assertGreaterThan(0.0, (float) $item->fresh()->score);

        // Verify all remaining 10 types also allow this permissionless Layer 1 manager to approve (including no_fee)
        $noFeeChecked = false;
        foreach ($allRequests as $req) {
            if ($req->id === $crRequest->id) {
                continue;
            }
            $req = DocumentRenewalApprovalService::submitForTreasury($supervisorEmp->user, $req, [
                'fee_mode' => Invoice::RENEWAL_FEE_NO_FEE,
                'amount' => 0,
                'new_expiry_date' => $newExpiry,
            ]);
            $req = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $req, 1);
            $this->assertTrue(DocumentRenewalAccessService::canApproveManager($managerEmp->user, $req));

            if (! $noFeeChecked) {
                $txBeforeNoFee = TreasuryTransaction::query()->where('company_id', $company->id)->count();
                $req = DocumentRenewalApprovalService::approveByManager($managerEmp->user, $req, 1);
                $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $req->status);
                $this->assertSame($txBeforeNoFee, TreasuryTransaction::query()->where('company_id', $company->id)->count());
                $noFeeChecked = true;
            }
        }
        $this->assertTrue($noFeeChecked);
    }

    public function test_v2_rejects_other_manager_replaced_manager_temporary_manager_self_approval_and_super_admin(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $superAdmin = $this->createSuperAdmin();
        $company = $this->createCompany('شركة الحماية 2B', [
            'commercial_registration_expiry' => now()->subDays(3)->toDateString(),
        ]);
        $this->fundTreasury($company, 5000.0);

        $managerA = $this->createSaudiEmployee($company, 'المدير الأول', 'mgr-a@test.local');
        $managerB = $this->createSaudiEmployee($company, 'المدير البديل', 'mgr-b@test.local');
        $otherManager = $this->createSaudiEmployee($company, 'مدير إدارة أخرى', 'mgr-other@test.local');
        // Give otherManager ALL 9 legacy renewal permissions — must STILL be rejected!
        $otherManager->user->givePermissionTo(RenewalDocumentRegistry::allPermissionKeys());

        $hierarchyA = $this->createHierarchy([$company->id], $managerA, 'ADM_A');
        $this->createHierarchy([$company->id], $otherManager, 'ADM_OTHER');

        $supervisorEmp = $this->createSaudiEmployee($company, 'مشرف التنفيذ', 'sup-exec@test.local', [
            'department_id' => $hierarchyA['layer3']->id,
        ]);
        $treasuryUser = $this->createTreasuryReviewer($company, 'treasury-guard@test.local');

        DocumentRenewalRequestService::scan();
        $request = UnifiedDeficiencyTask::query()->documentRenewals()->firstOrFail();

        $request = DocumentRenewalApprovalService::submitForTreasury($supervisorEmp->user, $request, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 300.00,
            'new_expiry_date' => now()->addYear()->toDateString(),
        ]);

        // Manager cannot approve before treasury review
        try {
            DocumentRenewalApprovalService::approveByManager($managerA->user, $request, 1);
            $this->fail('Manager approval before treasury review should fail.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $request = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $request, 1);

        // 1. Other administration manager (even with all 9 permissions) is rejected
        $this->assertFalse(DocumentRenewalAccessService::canApproveManager($otherManager->user, $request));
        $this->assertFalse(DocumentRenewalAccessService::canViewRequest($otherManager->user, $request));
        try {
            DocumentRenewalApprovalService::approveByManager($otherManager->user, $request, 1);
            $this->fail('Other admin manager should be rejected.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // 2. Super admin cannot bypass Layer 1 manager approval
        $this->assertFalse(DocumentRenewalAccessService::canApproveManager($superAdmin, $request));
        try {
            DocumentRenewalApprovalService::approveByManager($superAdmin, $request, 1);
            $this->fail('Super admin bypass on manager approval should be rejected.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // 3. Replace managerA with managerB between page load and decision
        $this->actingAs($superAdmin);
        $hierarchyA['root']->update(['manager_id' => $managerB->id]);
        auth()->logout();

        // Old managerA is rejected immediately & queued notification is denied
        $this->assertFalse(DocumentRenewalAccessService::canApproveManager($managerA->user, $request));
        try {
            DocumentRenewalApprovalService::approveByManager($managerA->user, $request, 1);
            $this->fail('Replaced former manager should be rejected.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $denialReason = null;
        $this->assertFalse(TargetedNotificationEligibilityService::isEligibleForDocumentRenewal(
            $managerA->user,
            $request->fresh(),
            [
                'routing_mode' => 'document_renewal_targeted',
                'renewal_event' => 'pending_manager',
                'submission_version' => 1,
                'dedup_key' => 'stale-test-key',
            ],
            $denialReason,
        ));
        $this->assertSame('renewal_manager_not_eligible', $denialReason);

        $staleNotification = new BaseSystemNotification(
            eventKey: 'document_renewal_pending_manager',
            customTitle: 'Pending',
            customMessage: 'Pending',
            recordType: UnifiedDeficiencyTask::class,
            recordId: $request->id,
            context: [
                'routing_mode' => 'document_renewal_targeted',
                'renewal_event' => 'pending_manager',
                'submission_version' => 1,
                'dedup_key' => 'stale-test-key',
            ],
        );
        $this->assertFalse($staleNotification->shouldSend($managerA->user, 'database'));

        // 4. Temporary manager is rejected
        $managerB->update(['employment_type' => EmploymentType::TEMPORARY->value]);
        $this->assertFalse(DocumentRenewalAccessService::canApproveManager($managerB->user, $request));
        try {
            DocumentRenewalApprovalService::approveByManager($managerB->user, $request, 1);
            $this->fail('Temporary manager should be rejected.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Restore managerB to full-time -> now succeeds!
        $managerB->update(['employment_type' => EmploymentType::FULL_TIME->value]);
        $this->assertTrue(DocumentRenewalAccessService::canApproveManager($managerB->user, $request));
        $approved = DocumentRenewalApprovalService::approveByManager($managerB->user, $request, 1);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $approved->status);

        // 5. Self-approval check: assignee IS the Layer 1 manager -> blocked cleanly, super admin notified
        $company2 = $this->createCompany('شركة الاعتماد الذاتي', [
            'commercial_registration_expiry' => now()->subDays(2)->toDateString(),
        ]);
        $selfEmp = $this->createSaudiEmployee($company2, 'منفذ ومدير', 'self-mgr@test.local');
        $selfHierarchy = $this->createHierarchy([$company2->id], $selfEmp, 'SELF');
        $selfEmp->update(['department_id' => $selfHierarchy['layer3']->id]);
        $treasury2 = $this->createTreasuryReviewer($company2, 'treasury-self@test.local');

        DocumentRenewalRequestService::scan();
        $selfReq = UnifiedDeficiencyTask::query()->documentRenewals()->where('company_id', $company2->id)->firstOrFail();
        $selfReq = DocumentRenewalApprovalService::submitForTreasury($selfEmp->user, $selfReq, [
            'fee_mode' => Invoice::RENEWAL_FEE_NO_FEE,
            'amount' => 0,
            'new_expiry_date' => now()->addYear()->toDateString(),
        ]);
        $selfReq = DocumentRenewalApprovalService::approveTreasuryReview($treasury2, $selfReq, 1);

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $selfReq->status);
        $this->assertSame('manager_is_assignee_self_approval', $selfReq->metadata['manager_blocker_reason'] ?? null);
        $this->assertFalse(DocumentRenewalAccessService::canApproveManager($selfEmp->user, $selfReq));
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $superAdmin->id,
            'notifiable_type' => User::class,
        ]);
    }

    public function test_v2_return_by_treasury_and_manager_preserves_due_date_and_requires_fresh_treasury_review(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('شركة الإرجاع 2B', [
            'commercial_registration_expiry' => now()->subDays(4)->toDateString(),
        ]);
        $this->fundTreasury($company, 5000.0);

        $managerEmp = $this->createSaudiEmployee($company, 'مدير الإرجاع', 'mgr-ret@test.local');
        $hierarchy = $this->createHierarchy([$company->id], $managerEmp, 'RET');
        $supervisorEmp = $this->createSaudiEmployee($company, 'مشرف الإرجاع', 'sup-ret@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);
        $treasuryUser = $this->createTreasuryReviewer($company, 'treasury-ret@test.local');

        DocumentRenewalRequestService::scan();
        $request = UnifiedDeficiencyTask::query()->documentRenewals()->firstOrFail();
        $originalDueDate = $request->due_date->toDateString();

        // v1 submit -> treasury returns
        $request = DocumentRenewalApprovalService::submitForTreasury($supervisorEmp->user, $request, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 400.00,
            'new_expiry_date' => now()->addYear()->toDateString(),
        ]);
        $request = DocumentRenewalApprovalService::returnForCorrection($treasuryUser, $request, 'نقص مرفق السداد', 1);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED, $request->status);
        $this->assertSame('treasury', $request->metadata['latest_return_stage'] ?? null);
        $this->assertSame($originalDueDate, $request->due_date->toDateString());

        // v2 submit -> treasury approves -> manager returns
        $request = DocumentRenewalApprovalService::submitForTreasury($supervisorEmp->user, $request, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 450.00,
            'new_expiry_date' => now()->addYear()->toDateString(),
        ]);
        $request = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $request, 2);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $request->status);

        $balanceBeforeReturn = FinancialTreasuryService::balance($company->id);
        $request = DocumentRenewalApprovalService::returnForCorrection($managerEmp->user, $request, 'تعديل التاريخ المقترح', 2);

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED, $request->status);
        $this->assertSame('manager', $request->metadata['latest_return_stage'] ?? null);
        $this->assertSame($balanceBeforeReturn, FinancialTreasuryService::balance($company->id));
        $this->assertSame($originalDueDate, $request->due_date->toDateString());
        $this->assertNull($request->metadata['treasury_approved_at'] ?? null);

        // v3 submit -> manager CANNOT approve without treasury reviewing v3 first
        $request = DocumentRenewalApprovalService::submitForTreasury($supervisorEmp->user, $request, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 450.00,
            'new_expiry_date' => now()->addMonths(18)->toDateString(),
        ]);

        try {
            DocumentRenewalApprovalService::approveByManager($managerEmp->user, $request, 3);
            $this->fail('Manager cannot approve version 3 before treasury reviews version 3.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Treasury approves v3, then time passes past due_date -> manager approves v3 -> STILL full on-time score!
        $request = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $request, 3);
        $this->travel(30)->days();

        $request = DocumentRenewalApprovalService::approveByManager($managerEmp->user, $request, 3);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $request->status);
        $this->assertTrue((bool) ($request->metadata['on_time'] ?? false));
        $this->assertSame($balanceBeforeReturn - 450.00, FinancialTreasuryService::balance($company->id));
    }

    public function test_v2_previous_payment_reservation_blocks_reuse_and_releases_on_return_and_reassign(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('شركة حجز الدفعة', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
            'municipality_license_expiry' => now()->subDays(5)->toDateString(),
        ]);
        $this->fundTreasury($company, 5000.0);

        $existingOutgoing = FinancialTreasuryService::post(
            companyId: (int) $company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 500.00,
            description: 'دفعة سابقة مسبقة',
        );

        $managerEmp = $this->createSaudiEmployee($company, 'مدير الدفعة', 'mgr-pay@test.local');
        $hierarchy = $this->createHierarchy([$company->id], $managerEmp, 'PAY');
        $sup1 = $this->createSaudiEmployee($company, 'مشرف 1', 'sup1-pay@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);
        $sup2 = $this->createSaudiEmployee($company, 'مشرف 2', 'sup2-pay@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);
        $treasuryUser = $this->createTreasuryReviewer($company, 'treasury-pay@test.local');
        $superAdmin = $this->createSuperAdmin('super-pay@test.local');

        DocumentRenewalRequestService::scan();
        $requests = UnifiedDeficiencyTask::query()->documentRenewals()->orderBy('id')->get();
        $this->assertCount(2, $requests);

        $req1 = DocumentRenewalClaimService::claim($sup1->user, $requests[0])['request'];
        $req2 = DocumentRenewalClaimService::claim($sup1->user, $requests[1])['request'];

        // Req 1 reserves the existing outgoing payment
        $req1 = DocumentRenewalApprovalService::submitForTreasury($sup1->user, $req1, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 500.00,
            'new_expiry_date' => now()->addYear()->toDateString(),
            'already_paid_treasury_transaction_id' => $existingOutgoing->id,
        ]);

        // Blocked for other financial paths
        $this->assertTrue(FinancialTreasuryService::isAlreadyLinked($existingOutgoing->fresh()));
        // Allowed only for req1 itself
        $this->assertFalse(FinancialTreasuryService::isAlreadyLinked($existingOutgoing->fresh(), excludeRenewalRequestId: $req1->id));

        // Req 2 attempting to reserve the same payment is rejected with zero fallback disbursement
        $txCountBefore = TreasuryTransaction::query()->where('company_id', $company->id)->count();
        try {
            DocumentRenewalApprovalService::submitForTreasury($sup1->user, $req2, [
                'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
                'amount' => 500.00,
                'new_expiry_date' => now()->addYear()->toDateString(),
                'already_paid_treasury_transaction_id' => $existingOutgoing->id,
            ]);
            $this->fail('Second renewal request should not be able to reserve an already reserved payment.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame($txCountBefore, TreasuryTransaction::query()->where('company_id', $company->id)->count());

        // Move req1 to pending_manager, then reassign -> reservation must be released!
        $req1 = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $req1, 1);
        DocumentRenewalClaimService::reassign($superAdmin, $req1, $sup2, 'تحويل لمشرف آخر');

        $this->assertFalse(FinancialTreasuryService::isAlreadyLinked($existingOutgoing->fresh()));

        // Now req2 can reserve, pass treasury, and pass manager approval with ZERO new treasury transaction
        $req2 = DocumentRenewalApprovalService::submitForTreasury($sup1->user, $req2, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 500.00,
            'new_expiry_date' => now()->addYear()->toDateString(),
            'already_paid_treasury_transaction_id' => $existingOutgoing->id,
        ]);
        $req2 = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $req2, 1);
        $req2 = DocumentRenewalApprovalService::approveByManager($managerEmp->user, $req2, 1);

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $req2->status);
        $this->assertSame($existingOutgoing->id, $req2->metadata['treasury_transaction_id'] ?? null);
        $this->assertSame($txCountBefore, TreasuryTransaction::query()->where('company_id', $company->id)->count());
        $this->assertTrue(FinancialTreasuryService::isAlreadyLinked($existingOutgoing->fresh()));
    }

    public function test_v1_and_v2_coexist_for_same_company_and_default_config_is_v1(): void
    {
        // Default config must remain 1 until explicit activation
        $this->assertSame(1, (int) config('document_renewals.workflow_version'));

        $company = $this->createCompany('شركة التعايش V1 و V2', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
            'municipality_license_expiry' => now()->subDays(5)->toDateString(),
        ]);
        $this->fundTreasury($company, 5000.0);

        $managerEmp = $this->createSaudiEmployee($company, 'مدير مشترك', 'mgr-coexist@test.local');
        $hierarchy = $this->createHierarchy([$company->id], $managerEmp, 'COEX');
        $supervisorEmp = $this->createSaudiEmployee($company, 'مشرف V2', 'sup-coexist@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);
        $treasuryUser = $this->createTreasuryReviewer($company, 'treasury-coexist@test.local');

        // Scan CR under V1
        $managerEmp->user->givePermissionTo('manage_company_license_renewals');
        DocumentRenewalRequestService::scan(['commercial_registration']);
        $v1Req = UnifiedDeficiencyTask::query()->documentRenewals()->firstOrFail();
        $this->assertFalse($v1Req->isRenewalV2());

        // Switch runtime config to V2 and scan Municipality -> creates V2 alongside V1
        config(['document_renewals.workflow_version' => 2]);
        DocumentRenewalRequestService::scan(['municipality']);
        $v2Req = UnifiedDeficiencyTask::query()->documentRenewals()->where('id', '!=', $v1Req->id)->firstOrFail();
        $this->assertTrue($v2Req->isRenewalV2());

        // V1 request still closes directly in treasury (not converted to V2)
        $v1Req = DocumentRenewalClaimService::claim($managerEmp->user, $v1Req)['request'];
        $v1Req = DocumentRenewalApprovalService::submitForTreasury($managerEmp->user, $v1Req, [
            'fee_mode' => Invoice::RENEWAL_FEE_NO_FEE,
            'amount' => 0,
            'new_expiry_date' => now()->addYear()->toDateString(),
        ]);
        $v1Req = DocumentRenewalApprovalService::approve($treasuryUser, $v1Req, 1);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $v1Req->status);

        // V2 request cannot close directly via V1 approve(), even after revoking manager's legacy permission
        $managerEmp->user->revokePermissionTo('manage_company_license_renewals');
        $v2Req = DocumentRenewalApprovalService::submitForTreasury($supervisorEmp->user, $v2Req, [
            'fee_mode' => Invoice::RENEWAL_FEE_NO_FEE,
            'amount' => 0,
            'new_expiry_date' => now()->addYear()->toDateString(),
        ]);

        try {
            DocumentRenewalApprovalService::approve($treasuryUser, $v2Req, 1);
            $this->fail('V2 request must not close via V1 direct treasury approve().');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // V2 passes treasury review then closes via permissionless Layer 1 manager
        $v2Req = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $v2Req, 1);
        $v2Req = DocumentRenewalApprovalService::approveByManager($managerEmp->user, $v2Req, 1);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $v2Req->status);
    }

    public function test_v2_owner_whose_department_does_not_cover_company_blocks_manager_route_cleanly(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $superAdmin = $this->createSuperAdmin('super-owner-route@test.local');
        $companyA = $this->createCompany('منشأة المالك A', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
        ]);
        $companyB = $this->createCompany('منشأة أخرى B');

        $managerB = $this->createSaudiEmployee($companyB, 'مدير B', 'mgr-b-only@test.local');
        $hierarchyB = $this->createHierarchy([$companyB->id], $managerB, 'ONLY_B');

        // Active owner of companyA, whose employee record is in a department covering ONLY companyB
        $ownerEmp = $this->createSaudiEmployee($companyB, 'مالك A', 'owner-a@test.local', [
            'department_id' => $hierarchyB['layer3']->id,
        ], ['user_type' => UserType::OWNER]);

        Owner::query()->create([
            'user_id' => $ownerEmp->user_id,
            'company_id' => $companyA->id,
            'ownership_percentage' => 100,
            'status' => GeneralStatus::ACTIVE->value,
        ]);

        $treasuryUser = $this->createTreasuryReviewer($companyA, 'treasury-owner-route@test.local');

        DocumentRenewalRequestService::scan();
        $req = UnifiedDeficiencyTask::query()->documentRenewals()->where('company_id', $companyA->id)->firstOrFail();
        $this->assertSame($ownerEmp->id, $req->responsible_employee_id);

        $req = DocumentRenewalApprovalService::submitForTreasury($ownerEmp->user, $req, [
            'fee_mode' => Invoice::RENEWAL_FEE_NO_FEE,
            'amount' => 0,
            'new_expiry_date' => now()->addYear()->toDateString(),
        ]);
        $req = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $req, 1);

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $req->status);
        $this->assertSame('department_does_not_cover_company', $req->metadata['manager_blocker_reason'] ?? null);
        $this->assertFalse(DocumentRenewalAccessService::canApproveManager($managerB->user, $req));
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $superAdmin->id,
            'notifiable_type' => User::class,
        ]);
    }

    public function test_v2_manager_visibility_query_avoids_n_plus_one(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('شركة الأداء 2B', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
            'municipality_license_expiry' => now()->subDays(5)->toDateString(),
            'civil_defense_license_expiry' => now()->subDays(5)->toDateString(),
        ]);

        $managerEmp = $this->createSaudiEmployee($company, 'مدير الأداء', 'mgr-perf@test.local');
        $hierarchy = $this->createHierarchy([$company->id], $managerEmp, 'PERF');
        $supervisorEmp = $this->createSaudiEmployee($company, 'مشرف الأداء', 'sup-perf@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);
        $treasuryUser = $this->createTreasuryReviewer($company, 'treasury-perf@test.local');

        DocumentRenewalRequestService::scan();
        $reqs = UnifiedDeficiencyTask::query()->documentRenewals()->get();
        foreach ($reqs as $req) {
            $req = DocumentRenewalApprovalService::submitForTreasury($supervisorEmp->user, $req, [
                'fee_mode' => Invoice::RENEWAL_FEE_NO_FEE,
                'amount' => 0,
                'new_expiry_date' => now()->addYear()->toDateString(),
            ]);
            DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $req, 1);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $visible = DocumentRenewalAccessService::scopeVisibleRequestsQuery(
            UnifiedDeficiencyTask::query()->documentRenewals()->with(['company', 'responsibleEmployee.department']),
            $managerEmp->user
        )->get();

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(3, $visible);
        $this->assertLessThanOrEqual(25, $queryCount);
    }

    public function test_review_fix1_disbursement_link_existing_reloads_under_lock_and_blocks_reserved_tx(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $superAdmin = $this->createSuperAdmin('super-fix1@test.local');
        $company = $this->createCompany('شركة إصلاح 1', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
        ]);
        $this->fundTreasury($company, 5000.0);

        $outgoingTx = FinancialTreasuryService::post(
            companyId: (int) $company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 350.00,
            description: 'حركة صادرة لاختبار القفل',
        );
        // Capture a STALE in-memory snapshot BEFORE renewal reserves it
        $staleTxSnapshot = $outgoingTx->fresh();

        $managerEmp = $this->createSaudiEmployee($company, 'مدير 1', 'mgr-fix1@test.local');
        $hierarchy = $this->createHierarchy([$company->id], $managerEmp, 'FIX1');
        $supEmp = $this->createSaudiEmployee($company, 'مشرف 1', 'sup-fix1@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);

        DocumentRenewalRequestService::scan(['commercial_registration']);
        $req = UnifiedDeficiencyTask::query()->documentRenewals()->firstOrFail();

        DocumentRenewalApprovalService::submitForTreasury($supEmp->user, $req, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 350.00,
            'new_expiry_date' => now()->addYear()->toDateString(),
            'already_paid_treasury_transaction_id' => $outgoingTx->id,
        ]);

        // Create a service transaction + disbursement trying to link the STALE snapshot
        $serviceTx = ServiceTransaction::query()->create([
            'company_id' => $company->id,
            'transaction_number' => 'SRV-FIX1-001',
            'transaction_date' => now()->toDateString(),
            'status' => 'in_progress',
            'total_amount' => 350.00,
        ]);
        $disbursement = FinancialDisbursement::query()->create([
            'company_id' => $company->id,
            'source_type' => FinancialDisbursement::SOURCE_SERVICE_TRANSACTION,
            'source_id' => $serviceTx->id,
            'request_key' => FinancialDisbursementService::newRequestKey(),
            'disbursement_type' => 'treasury_direct',
            'amount' => 350.00,
            'status' => 'paid',
        ]);

        try {
            FinancialDisbursementService::linkExisting($disbursement, $staleTxSnapshot, $superAdmin);
            $this->fail('linkExisting() must reload TreasuryTransaction under lock and reject reserved transaction.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNull($disbursement->fresh()->treasury_transaction_id);
    }

    public function test_review_fix2_resolve_v2_manager_route_current_read_checks_layer2_pivot_and_manager_details(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('شركة إصلاح 2', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
        ]);

        $managerEmp = $this->createSaudiEmployee($company, 'مدير 2', 'mgr-fix2@test.local', [], [
            'user_type' => UserType::EMPLOYEE,
        ]);
        EmployeeDetail::query()->create([
            'employee_id' => $managerEmp->id,
            'nationality' => 'سعودي',
        ]);

        $hierarchy = $this->createHierarchy([$company->id], $managerEmp, 'FIX2');
        $supEmp = $this->createSaudiEmployee($company, 'مشرف 2', 'sup-fix2@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);

        DocumentRenewalRequestService::scan(['commercial_registration']);
        $req = UnifiedDeficiencyTask::query()->documentRenewals()->firstOrFail();

        // Valid initially
        $route = DocumentRenewalAccessService::resolveV2ManagerRoute($req, currentRead: true);
        $this->assertTrue($route['ok']);

        // 1. Deactivating Layer 2 breaks the chain
        $hierarchy['layer2']->update(['status' => GeneralStatus::INACTIVE->value]);
        $route = DocumentRenewalAccessService::resolveV2ManagerRoute($req, currentRead: true);
        $this->assertFalse($route['ok']);
        $this->assertSame('department_chain_invalid', $route['error']);
        $hierarchy['layer2']->update(['status' => GeneralStatus::ACTIVE->value]);

        // 2. Detaching company from Layer 3 pivot breaks coverage
        $hierarchy['layer3']->companies()->detach($company->id);
        $hierarchy['layer3']->update(['company_id' => null]);
        $route = DocumentRenewalAccessService::resolveV2ManagerRoute($req, currentRead: true);
        $this->assertFalse($route['ok']);
        $hierarchy['layer3']->companies()->sync([$company->id]);
        $hierarchy['layer3']->update(['company_id' => $company->id]);

        // 3. Changing manager EmployeeDetail nationality to non-Saudi rejects manager
        EmployeeDetail::query()->where('employee_id', $managerEmp->id)->update(['nationality' => 'مصري']);
        $route = DocumentRenewalAccessService::resolveV2ManagerRoute($req, currentRead: true);
        $this->assertFalse($route['ok']);
        $this->assertSame('root_manager_ineligible', $route['error']);
    }

    public function test_review_fix3_mismatched_reservation_version_rejected_at_treasury_and_manager(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('شركة إصلاح 3', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
        ]);
        $this->fundTreasury($company, 5000.0);

        $outgoingTx = FinancialTreasuryService::post(
            companyId: (int) $company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 250.00,
            description: 'دفعة لاختبار نسخة الحجز',
        );

        $managerEmp = $this->createSaudiEmployee($company, 'مدير 3', 'mgr-fix3@test.local');
        $hierarchy = $this->createHierarchy([$company->id], $managerEmp, 'FIX3');
        $supEmp = $this->createSaudiEmployee($company, 'مشرف 3', 'sup-fix3@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);
        $treasuryUser = $this->createTreasuryReviewer($company, 'treasury-fix3@test.local');

        DocumentRenewalRequestService::scan(['commercial_registration']);
        $req = UnifiedDeficiencyTask::query()->documentRenewals()->firstOrFail();

        $req = DocumentRenewalApprovalService::submitForTreasury($supEmp->user, $req, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 250.00,
            'new_expiry_date' => now()->addYear()->toDateString(),
            'already_paid_treasury_transaction_id' => $outgoingTx->id,
        ]);

        // Tamper reserved_by_renewal_version on TreasuryTransaction -> treasury review must reject
        $txMeta = $outgoingTx->fresh()->metadata;
        $txMeta['reserved_by_renewal_version'] = 99;
        $outgoingTx->update(['metadata' => $txMeta]);

        try {
            DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $req, 1);
            $this->fail('Treasury review must reject mismatched reservation version.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Restore version 1 -> treasury review succeeds
        $txMeta['reserved_by_renewal_version'] = 1;
        $outgoingTx->update(['metadata' => $txMeta]);
        $req = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $req, 1);

        // Tamper version again before manager approval -> manager approval must reject
        $txMeta['reserved_by_renewal_version'] = 77;
        $outgoingTx->update(['metadata' => $txMeta]);

        try {
            DocumentRenewalApprovalService::approveByManager($managerEmp->user, $req, 1);
            $this->fail('Manager approval must reject mismatched reservation version.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $req->fresh()->status);
    }

    public function test_review_fix4_v1_submit_does_not_reserve_and_hides_linkable_options(): void
    {
        config(['document_renewals.workflow_version' => 1]);

        $company = $this->createCompany('شركة إصلاح 4', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
        ]);
        $this->fundTreasury($company, 5000.0);

        $outgoingTx = FinancialTreasuryService::post(
            companyId: (int) $company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 200.00,
            description: 'دفعة V1',
        );

        $managerEmp = $this->createSaudiEmployee($company, 'مدير V1', 'mgr-fix4@test.local');
        $managerEmp->user->givePermissionTo('manage_company_license_renewals');
        $this->createHierarchy([$company->id], $managerEmp, 'FIX4');

        DocumentRenewalRequestService::scan(['commercial_registration']);
        $v1Req = UnifiedDeficiencyTask::query()->documentRenewals()->firstOrFail();
        $this->assertFalse($v1Req->isRenewalV2());

        // Linkable options must stay empty for V1
        $this->assertSame([], DocumentRenewalAccessService::linkableTreasuryTransactionOptions($managerEmp->user, $v1Req, 200.00));

        // Submitting V1 with already_paid_treasury_transaction_id does NOT reserve at submission time
        $v1Req = DocumentRenewalClaimService::claim($managerEmp->user, $v1Req)['request'];
        $v1Req = DocumentRenewalApprovalService::submitForTreasury($managerEmp->user, $v1Req, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 200.00,
            'new_expiry_date' => now()->addYear()->toDateString(),
            'already_paid_treasury_transaction_id' => $outgoingTx->id,
        ]);

        $this->assertArrayNotHasKey('reserved_by_renewal_request_id', $outgoingTx->fresh()->metadata ?? []);
        $this->assertFalse(FinancialTreasuryService::isAlreadyLinked($outgoingTx->fresh()));
    }

    public function test_review_fix5_linkable_treasury_options_uses_batched_queries_without_n_plus_one(): void
    {
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('شركة إصلاح 5', [
            'commercial_registration_expiry' => now()->subDays(5)->toDateString(),
        ]);
        $this->fundTreasury($company, 50000.0);

        $managerEmp = $this->createSaudiEmployee($company, 'مدير 5', 'mgr-fix5@test.local');
        $hierarchy = $this->createHierarchy([$company->id], $managerEmp, 'FIX5');
        $supEmp = $this->createSaudiEmployee($company, 'مشرف 5', 'sup-fix5@test.local', [
            'department_id' => $hierarchy['layer3']->id,
        ]);

        // Create 25 outgoing treasury transactions (20 unlinked, 5 reserved by another request)
        for ($i = 1; $i <= 25; $i++) {
            FinancialTreasuryService::post(
                companyId: (int) $company->id,
                direction: FinancialCashDirection::OUTGOING,
                amount: 100.00,
                description: "دفعة {$i}",
                metadata: $i <= 5 ? ['reserved_by_renewal_request_id' => 999999] : [],
            );
        }

        DocumentRenewalRequestService::scan(['commercial_registration']);
        $req = UnifiedDeficiencyTask::query()->documentRenewals()->firstOrFail();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $options = DocumentRenewalAccessService::linkableTreasuryTransactionOptions($supEmp->user, $req, 100.00);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(20, $options);
        $this->assertLessThanOrEqual(20, $queryCount);
    }
}
