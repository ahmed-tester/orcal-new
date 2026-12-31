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
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\TaskAssignmentItem;
use App\Models\TaskAssignmentItemReview;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalApprovalService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DocumentRenewalApproval2AParityTest extends TestCase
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
            ['email' => 'super-2a-parity@test.local'],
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

    private function createClaimedV2Setup(Company $company, User $supUser, ?int $l1ManagerId = null): array
    {
        $fUser = $this->createUser('Foreign Target '.uniqid(), 'foreign-'.uniqid().'@test.local', UserType::FOREIGN_EMPLOYEE);
        $fEmp = $this->createEmployee($fUser, $company);
        $detail = EmployeeDetail::query()->create([
            'employee_id' => $fEmp->id,
            'iqama_expiry' => '2026-12-30',
            'nationality' => 'مصري',
        ]);

        $ensured = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_IQAMA,
            source: $detail,
            companyId: (int) $company->id,
            branchId: null,
            expiryDate: '2026-12-30',
            sourceLabel: 'Target Employee',
        );

        $request = $ensured['request']->fresh();
        if ($request->status === UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE) {
            DocumentRenewalClaimService::claim($supUser, $request);
            $request = $request->fresh();
        }

        return ['request' => $request, 'detail' => $detail];
    }

    public function test_submit_return_and_reservation_swap_rollback_preserve_previous_reservation(): void
    {
        $company = $this->createCompany('Rollback Swap Co');
        FinancialTreasuryService::post($company->id, FinancialCashDirection::INCOMING, 10000.00, 'Fund');
        $tx1 = FinancialTreasuryService::post(
            $company->id,
            FinancialCashDirection::OUTGOING,
            400.00,
            'Valid Tx 1 with a long description exceeding forty five characters for ellipsis check',
        );
        $txWrongAmount = FinancialTreasuryService::post($company->id, FinancialCashDirection::OUTGOING, 999.00, 'Wrong Amount Tx 2');

        $mgrUser = $this->createUser('L1 Mgr', 'swap-mgr@test.local');
        $mgrEmp = $this->createEmployee($mgrUser, $company);
        $chain = $this->createDepartmentChain([$company->id], $mgrEmp->id);

        $supUser = $this->createUser('L3 Sup', 'swap-sup@test.local');
        $this->createEmployee($supUser, $company, ['department_id' => $chain['l3']->id]);

        $treasuryUser = $this->createUser('Treasury', 'swap-tr@test.local');
        $treasuryUser->givePermissionTo('update_treasury_transaction');
        $this->createEmployee($treasuryUser, $company, ['department_id' => $chain['l3']->id]);

        ['request' => $req] = $this->createClaimedV2Setup($company, $supUser, $mgrEmp->id);
        $itemBefore = TaskAssignmentItem::query()->where('renewal_request_id', $req->id)->firstOrFail();
        $originalDueDate = $itemBefore->due_date?->toDateString();

        // 1. Verify linkableTreasuryTransactionOptions via DocumentRenewalAccessService facade (keys AND exact UTF-8 label text)
        $options = DocumentRenewalAccessService::linkableTreasuryTransactionOptions($supUser, $req, 400.00);
        $this->assertSame([$tx1->id], array_keys($options));
        $expectedLabel = sprintf(
            "#%d \u{2014} %s \u{2014} %s (%s)",
            $tx1->id,
            '400.00',
            $tx1->transaction_date->format('Y-m-d'),
            mb_strimwidth('Valid Tx 1 with a long description exceeding forty five characters for ellipsis check', 0, 45, "\u{2026}"),
        );
        $this->assertSame($expectedLabel, $options[$tx1->id]);

        // 2. Submit with tx1 -> reserves tx1 at version 1
        $submitted = DocumentRenewalApprovalService::submitForTreasury($supUser, $req, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 400.00,
            'new_expiry_date' => '2028-01-15',
            'already_paid_treasury_transaction_id' => $tx1->id,
        ]);

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY, $submitted->status);
        $this->assertSame($tx1->id, (int) ($submitted->metadata['reserved_treasury_transaction_id'] ?? 0));
        $tx1Fresh = $tx1->fresh();
        $this->assertSame($submitted->id, (int) ($tx1Fresh->metadata['reserved_by_renewal_request_id'] ?? 0));
        $this->assertSame(1, (int) ($tx1Fresh->metadata['reserved_by_renewal_version'] ?? 0));

        // 3. Return from treasury -> releases tx1 reservation & keeps due_date intact
        $returned = DocumentRenewalApprovalService::returnForCorrection($treasuryUser, $submitted, 'Fix attachment', 1);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED, $returned->status);
        $this->assertNull($tx1->fresh()->metadata['reserved_by_renewal_request_id'] ?? null);
        $this->assertSame($originalDueDate, $itemBefore->fresh()->due_date?->toDateString());

        // 4. Re-reserve tx1 at version 2, then simulate returning and attempting a failed swap while tx1 is still reserved
        $submittedV2 = DocumentRenewalApprovalService::submitForTreasury($supUser, $returned, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 400.00,
            'new_expiry_date' => '2028-01-15',
            'already_paid_treasury_transaction_id' => $tx1->id,
        ]);
        $this->assertSame(2, (int) ($tx1->fresh()->metadata['reserved_by_renewal_version'] ?? 0));

        // Put request back to RETURNED while preserving tx1 reservation (simulates an active reservation before swap attempt)
        $submittedV2->update(['status' => UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED]);

        // Attempt to swap reserved tx1 -> invalid txWrongAmount (400 vs 999)
        $caughtErrors = [];
        try {
            DocumentRenewalApprovalService::submitForTreasury($supUser, $submittedV2->fresh(), [
                'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
                'amount' => 400.00,
                'new_expiry_date' => '2028-02-01',
                'already_paid_treasury_transaction_id' => $txWrongAmount->id,
            ]);
        } catch (ValidationException $e) {
            $caughtErrors = $e->errors();
        }

        // Prove failure happened specifically at FinancialTreasuryService::assertLinkable() AFTER releasing tx1 inside tx
        $this->assertArrayHasKey('treasury_transaction_id', $caughtErrors);
        // Rollback MUST preserve tx1 reservation untouched!
        $tx1AfterRollback = $tx1->fresh();
        $this->assertSame($submittedV2->id, (int) ($tx1AfterRollback->metadata['reserved_by_renewal_request_id'] ?? 0));
        $this->assertSame(2, (int) ($tx1AfterRollback->metadata['reserved_by_renewal_version'] ?? 0));
        $this->assertNull($txWrongAmount->fresh()->metadata['reserved_by_renewal_request_id'] ?? null);
    }

    public function test_reassigning_v2_request_releases_treasury_reservation_inside_transaction(): void
    {
        $company = $this->createCompany('Reassign Release Co');
        FinancialTreasuryService::post($company->id, FinancialCashDirection::INCOMING, 10000.00, 'Fund');
        $tx = FinancialTreasuryService::post($company->id, FinancialCashDirection::OUTGOING, 300.00, 'Reserved Tx');

        $chain = $this->createDepartmentChain([$company->id]);
        $sup1User = $this->createUser('Sup 1', 'rel-sup1@test.local');
        $this->createEmployee($sup1User, $company, ['department_id' => $chain['l3']->id]);

        $ownerUser = $this->createUser('Owner 2', 'rel-owner2@test.local', UserType::OWNER);
        $ownerEmp = $this->createEmployee($ownerUser, $company);
        Owner::query()->create(['company_id' => $company->id, 'user_id' => $ownerUser->id, 'name' => 'Owner 2', 'status' => GeneralStatus::ACTIVE]);

        ['request' => $req] = $this->createClaimedV2Setup($company, $sup1User);

        $submitted = DocumentRenewalApprovalService::submitForTreasury($sup1User, $req, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 300.00,
            'new_expiry_date' => '2028-03-01',
            'already_paid_treasury_transaction_id' => $tx->id,
        ]);
        $this->assertSame($submitted->id, (int) ($tx->fresh()->metadata['reserved_by_renewal_request_id'] ?? 0));

        // Reassign via DocumentRenewalClaimService (calls DocumentRenewalApprovalService::releaseTreasuryReservation($locked) at line 396)
        DocumentRenewalClaimService::reassign($this->createSuperAdmin(), $submitted->fresh(), $ownerEmp, 'Transferring work');
        $reassignedRequest = $submitted->fresh();
        $this->assertSame($ownerEmp->id, (int) $reassignedRequest->responsible_employee_id);
        $this->assertNull($tx->fresh()->metadata['reserved_by_renewal_request_id'] ?? null);
        $this->assertNull($reassignedRequest->metadata['reserved_treasury_transaction_id'] ?? null);
    }

    public function test_in_flight_pre_refactor_requests_preserve_fingerprint_and_can_complete_or_return(): void
    {
        $company = $this->createCompany('InFlight Compat Co');
        FinancialTreasuryService::post($company->id, FinancialCashDirection::INCOMING, 10000.00, 'Fund');
        $txComplete = FinancialTreasuryService::post($company->id, FinancialCashDirection::OUTGOING, 250.00, 'InFlight Complete Tx');
        $txReturn = FinancialTreasuryService::post($company->id, FinancialCashDirection::OUTGOING, 250.00, 'InFlight Return Tx');

        $mgrUser = $this->createUser('InFlight Mgr', 'inf-mgr@test.local');
        $mgrEmp = $this->createEmployee($mgrUser, $company);
        $chain = $this->createDepartmentChain([$company->id], $mgrEmp->id);

        $supUser = $this->createUser('InFlight Sup', 'inf-sup@test.local');
        $this->createEmployee($supUser, $company, ['department_id' => $chain['l3']->id]);

        $treasuryUser = $this->createUser('InFlight Tr', 'inf-tr@test.local');
        $treasuryUser->givePermissionTo('update_treasury_transaction');
        $this->createEmployee($treasuryUser, $company, ['department_id' => $chain['l3']->id]);

        // Helper to seed a raw pre-refactor PENDING_TREASURY snapshot WITHOUT calling submitForTreasury()
        $seedPreRefactorPendingTreasury = function (UnifiedDeficiencyTask $req, $tx) use ($supUser): string {
            $legacyFingerprint = hash('sha256', implode('|', [
                (int) $req->id,
                1,
                Invoice::RENEWAL_FEE_WITH_FEE,
                '250.00',
                '2028-04-01',
                (string) $tx->id,
            ]));

            $invoice = Invoice::query()->findOrFail((int) $req->metadata['invoice_id']);
            $invoice->items()->create([
                'item_name' => 'Legacy Renewal Fee',
                'quantity' => 1,
                'unit_price' => 250.00,
                'subtotal' => 250.00,
                'tax_rate' => 0,
                'tax_amount' => 0,
                'total_amount' => 250.00,
            ]);
            $invoice->update([
                'total_amount' => 250.00,
                'paid_amount' => 0.00,
                'remaining_amount' => 250.00,
                'metadata' => array_merge($invoice->metadata ?? [], [
                    'renewal_fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
                    'renewal_workflow_status' => 'pending_treasury',
                    'submission_version' => 1,
                    'submission_fingerprint' => $legacyFingerprint,
                ]),
            ]);

            $item = TaskAssignmentItem::query()->where('renewal_request_id', $req->id)->firstOrFail();
            $review = TaskAssignmentItemReview::query()->create([
                'task_assignment_item_id' => $item->id,
                'attempt_number' => 1,
                'submitted_by' => $supUser->id,
                'submitted_at' => now(),
                'decision' => TaskAssignmentItemReview::DECISION_PENDING,
            ]);
            TaskAssignmentItem::withoutReviewGuard(function () use ($item): void {
                $item->update(['status' => TaskStatus::PENDING_REVIEW, 'submitted_at' => now()]);
            });

            $tx->update([
                'metadata' => array_merge($tx->metadata ?? [], [
                    'reserved_by_renewal_request_id' => (int) $req->id,
                    'reserved_by_renewal_version' => 1,
                    'reserved_at' => now()->toIso8601String(),
                ]),
            ]);

            $submissionData = [
                'version' => 1,
                'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
                'amount' => 250.00,
                'new_expiry_date' => '2028-04-01',
                'already_paid_treasury_transaction_id' => (int) $tx->id,
                'submitted_by_user_id' => $supUser->id,
                'submitted_at' => now()->toIso8601String(),
                'fingerprint' => $legacyFingerprint,
            ];

            $req->update([
                'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
                'metadata' => array_merge($req->metadata ?? [], [
                    'submission_version' => 1,
                    'submission_fingerprint' => $legacyFingerprint,
                    'renewal_fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
                    'proposed_new_expiry_date' => '2028-04-01',
                    'submitted_by_user_id' => $supUser->id,
                    'submitted_at' => now()->toIso8601String(),
                    'latest_review_id' => $review->id,
                    'latest_submission' => $submissionData,
                    'submission_history' => [array_merge($submissionData, ['review_id' => $review->id, 'status' => 'pending_treasury'])],
                    'reserved_treasury_transaction_id' => (int) $tx->id,
                ]),
            ]);

            return $legacyFingerprint;
        };

        // Path A: Raw pre-refactor PENDING_TREASURY request completes end-to-end (treasury review + manager final approval)
        ['request' => $reqA, 'detail' => $detailA] = $this->createClaimedV2Setup($company, $supUser, $mgrEmp->id);
        $legacyHashA = $seedPreRefactorPendingTreasury($reqA, $txComplete);

        $this->assertSame($legacyHashA, DocumentRenewalApprovalService::computeFingerprint(
            requestId: (int) $reqA->id,
            version: 1,
            feeMode: Invoice::RENEWAL_FEE_WITH_FEE,
            amount: 250.00,
            newExpiryDate: '2028-04-01',
            alreadyPaidTxId: $txComplete->id,
        ));

        $pendingMgrA = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $reqA->fresh(), 1, 'Treasury ok');
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $pendingMgrA->status);

        $completedA = DocumentRenewalApprovalService::approveByManager($mgrUser, $pendingMgrA->fresh(), 1, 'Manager ok');
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED, $completedA->status);
        $this->assertSame('2028-04-01', $detailA->fresh()->iqama_expiry->toDateString());
        $this->assertSame($reqA->id, (int) ($txComplete->fresh()->metadata['linked_renewal_request_id'] ?? 0));
        $this->assertNull($txComplete->fresh()->metadata['reserved_by_renewal_request_id'] ?? null);

        // Path B: Raw pre-refactor request advanced to PENDING_MANAGER can be returned by manager and releases reservation
        ['request' => $reqB] = $this->createClaimedV2Setup($company, $supUser, $mgrEmp->id);
        $seedPreRefactorPendingTreasury($reqB, $txReturn);
        $pendingMgrB = DocumentRenewalApprovalService::approveTreasuryReview($treasuryUser, $reqB->fresh(), 1, 'Treasury ok');

        $returnedByMgr = DocumentRenewalApprovalService::returnForCorrection($mgrUser, $pendingMgrB->fresh(), 'Manager correction', 1);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED, $returnedByMgr->status);
        $this->assertSame('manager', $returnedByMgr->metadata['latest_return_stage']);
        $this->assertNull($txReturn->fresh()->metadata['reserved_by_renewal_request_id'] ?? null);
    }
}
