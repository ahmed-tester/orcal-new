<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialCashDirection;
use App\Enums\GeneralStatus;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\TaskAssignmentItemReview;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Tasks\Renewals\Claims\RenewalAssignmentService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class DocumentRenewalClaimPhase4ParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'document_renewals.enabled' => true,
            'document_renewals.workflow_version' => 2,
        ]);
        RenewalDocumentRegistry::syncPermissionDefinitions();
    }

    private function createSuperAdmin(string $email = 'phase4-super@test.local'): User
    {
        return User::query()->create([
            'name' => 'Phase4 Super Admin',
            'email' => $email,
            'password' => bcrypt('password'),
            'user_type' => UserType::SUPER_ADMIN,
            'status' => GeneralStatus::ACTIVE,
        ]);
    }

    private function createCompany(string $name, array $overrides = []): Company
    {
        return Company::query()->create(array_merge([
            'trade_name' => $name,
            'status' => GeneralStatus::ACTIVE,
            'commercial_registration_expiry' => '2026-12-20',
        ], $overrides));
    }

    private function createSaudiOwnerEmployee(Company $company, string $email): Employee
    {
        $user = User::query()->create([
            'name' => 'Owner '.$email,
            'email' => $email,
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $employee = Employee::withoutEvents(fn () => Employee::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ]));

        Owner::withoutEvents(fn () => Owner::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'status' => GeneralStatus::ACTIVE,
        ]));

        return $employee;
    }

    public function test_claim_sets_trusted_context_during_creation_restores_guards_and_is_idempotent(): void
    {
        Notification::fake();

        $company = $this->createCompany('Phase4 Claim Co');
        $owner1 = $this->createSaudiOwnerEmployee($company, 'p4-owner1@test.local');
        $this->createSaudiOwnerEmployee($company, 'p4-owner2@test.local');

        $ensured = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        );
        $request = $ensured['request']->fresh();
        Notification::fake(); // reset notifications sent during ensureRequest()
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $request->status);

        $observedContext = null;
        $observedBypass = null;
        $armed = true;

        TaskAssignment::creating(function () use (&$observedContext, &$observedBypass, &$armed): void {
            if (! $armed) {
                return;
            }
            $armed = false;
            $observedContext = DocumentRenewalClaimService::activeAssignmentContext();
            $observedBypass = TaskAssignment::isRenewalGuardBypassed();
        });

        try {
            $firstClaim = DocumentRenewalClaimService::claim($owner1->user, $request);
        } finally {
            $armed = false;
        }

        $this->assertNotNull($observedContext);
        $this->assertSame((int) $request->id, $observedContext['request_id']);
        $this->assertSame((int) $company->id, $observedContext['company_id']);
        $this->assertFalse($observedContext['auto_assigned']);
        $this->assertTrue($observedBypass);

        $this->assertNull(DocumentRenewalClaimService::activeAssignmentContext());
        $this->assertFalse(TaskAssignment::isRenewalGuardBypassed());

        $this->assertFalse($firstClaim['already_claimed_by_user']);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $firstClaim['request']->status);
        $this->assertSame($owner1->id, (int) $firstClaim['request']->responsible_employee_id);
        $this->assertSame(1, TaskAssignment::query()->count());
        $this->assertSame(1, TaskAssignmentItem::query()->count());

        // Idempotent re-claim by the same user returns the exact same item without duplicating rows
        $reclaim = DocumentRenewalClaimService::claim($owner1->user, $firstClaim['request']);
        $this->assertTrue($reclaim['already_claimed_by_user']);
        $this->assertSame($firstClaim['item']->id, $reclaim['item']->id);
        $this->assertSame(1, TaskAssignment::query()->count());
        $this->assertSame(1, TaskAssignmentItem::query()->count());
    }

    public function test_exception_during_claim_restores_guard_and_context_and_does_not_affect_normal_assignment(): void
    {
        Notification::fake();

        $company = $this->createCompany('Phase4 Exception Co');
        $owner1 = $this->createSaudiOwnerEmployee($company, 'p4-exc1@test.local');
        $this->createSaudiOwnerEmployee($company, 'p4-exc2@test.local');

        $ensured = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        );
        $request = $ensured['request']->fresh();
        Notification::fake(); // reset notifications sent during ensureRequest()

        $shouldThrow = true;
        TaskAssignment::creating(function () use (&$shouldThrow): void {
            if ($shouldThrow) {
                throw new \RuntimeException('Simulated TaskAssignment failure');
            }
        });

        try {
            try {
                DocumentRenewalClaimService::claim($owner1->user, $request);
                $this->fail('Expected RuntimeException was not thrown');
            } catch (\RuntimeException $e) {
                $this->assertSame('Simulated TaskAssignment failure', $e->getMessage());
            }
        } finally {
            $shouldThrow = false;
        }

        // Both guards must be cleanly restored after exception
        $this->assertNull(DocumentRenewalClaimService::activeAssignmentContext());
        $this->assertFalse(TaskAssignment::isRenewalGuardBypassed());

        // Transaction rolled back completely
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $request->fresh()->status);
        $this->assertNull($request->fresh()->responsible_employee_id);
        $this->assertSame(0, TaskAssignment::query()->count());
        $this->assertSame(0, TaskAssignmentItem::query()->count());
        Notification::assertNothingSent();

        // Subsequent normal (non-renewal) TaskAssignment creation is unaffected
        $normalAssignment = TaskAssignment::query()->create([
            'assignment_date' => now()->toDateString(),
            'employee_id' => $owner1->id,
            'from_date' => now()->toDateString(),
            'to_date' => now()->addDays(3)->toDateString(),
            'created_by' => $owner1->user_id,
            'notes' => 'Normal non-renewal assignment',
        ]);

        $this->assertNotNull($normalAssignment->id);
        $this->assertNull(DocumentRenewalClaimService::activeAssignmentContext());
        $this->assertFalse(TaskAssignment::isRenewalGuardBypassed());
    }

    public function test_auto_assign_sole_candidate_covers_unassignable_multiple_sole_and_source_conflict(): void
    {
        Notification::fake();

        // 1. Zero claimants -> unassignable
        $coZero = $this->createCompany('Phase4 Eval Zero');
        $zeroReq = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $coZero,
            companyId: $coZero->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $coZero->trade_name,
        )['request']->fresh();

        $zeroEval = DocumentRenewalClaimService::autoAssignSoleCandidate($zeroReq);
        $this->assertSame('unassignable', $zeroEval['outcome']);
        $this->assertSame(0, $zeroEval['eligible_count']);

        // 2. Add 1 owner -> auto_assigned + explicit notification to sole owner
        $soleOwner = $this->createSaudiOwnerEmployee($coZero, 'p4-sole@test.local');
        $soleEval = DocumentRenewalClaimService::autoAssignSoleCandidate($zeroReq->fresh());
        $this->assertSame('auto_assigned', $soleEval['outcome']);
        $this->assertSame(1, $soleEval['eligible_count']);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $soleEval['request']->status);
        $this->assertSame($soleOwner->id, (int) $soleEval['request']->responsible_employee_id);
        $this->assertNotNull($soleEval['item']);
        Notification::assertSentTo($soleOwner->user, BaseSystemNotification::class);

        // 3. Multiple claimants -> available_multiple
        $coMulti = $this->createCompany('Phase4 Eval Multi');
        $this->createSaudiOwnerEmployee($coMulti, 'p4-m1@test.local');
        $this->createSaudiOwnerEmployee($coMulti, 'p4-m2@test.local');
        $multiReq = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $coMulti,
            companyId: $coMulti->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $coMulti->trade_name,
        )['request']->fresh();

        $multiEval = DocumentRenewalClaimService::autoAssignSoleCandidate($multiReq);
        $this->assertSame('available_multiple', $multiEval['outcome']);
        $this->assertSame(2, $multiEval['eligible_count']);

        // 4. Source expiry changed -> source_conflict
        Company::withoutEvents(fn () => $coMulti->update(['commercial_registration_expiry' => '2027-05-01']));
        $conflictEval = DocumentRenewalClaimService::autoAssignSoleCandidate($multiReq->fresh());
        $this->assertSame('source_conflict', $conflictEval['outcome']);
        $this->assertTrue((bool) ($conflictEval['request']->fresh()->metadata['source_conflict'] ?? false));
    }

    public function test_reassign_from_pending_manager_releases_v2_reservation_resets_review_invoice_and_preserves_due_date(): void
    {
        Notification::fake();

        $superAdmin = $this->createSuperAdmin('p4-reassign-super@test.local');
        $company = $this->createCompany('Phase4 Reassign Co');
        $owner1 = $this->createSaudiOwnerEmployee($company, 'p4-r1@test.local');
        $owner2 = $this->createSaudiOwnerEmployee($company, 'p4-r2@test.local');

        $req = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        )['request']->fresh();

        $claimed = DocumentRenewalClaimService::claim($owner1->user, $req);
        $item = $claimed['item'];
        $originalDueDate = $item->due_date?->toDateString();

        // Fund company treasury first, then create a reserved outgoing transaction
        FinancialTreasuryService::post(
            companyId: $company->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 1000,
            description: 'Initial treasury balance',
        );
        $tx = FinancialTreasuryService::post(
            companyId: $company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 500,
            description: 'Prior renewal payment',
            metadata: [
                'reserved_by_renewal_request_id' => $req->id,
                'reserved_by_renewal_version' => 1,
            ],
        );

        $invoice = Invoice::query()->findOrFail($req->metadata['invoice_id']);
        $invoice->update([
            'metadata' => array_merge($invoice->metadata ?? [], [
                'renewal_workflow_status' => 'pending_manager',
                'treasury_approved_at' => now()->toIso8601String(),
                'treasury_approved_by_user_id' => $superAdmin->id,
            ]),
        ]);

        $review = TaskAssignmentItemReview::query()->create([
            'task_assignment_item_id' => $item->id,
            'attempt_number' => 1,
            'submitted_by' => $owner1->user_id,
            'submitted_at' => now(),
            'decision' => TaskAssignmentItemReview::DECISION_PENDING,
        ]);

        $req->refresh();
        $meta = $req->metadata ?? [];
        $meta['treasury_approved_at'] = now()->toIso8601String();
        $meta['treasury_approved_by_user_id'] = $superAdmin->id;
        $meta['treasury_approved_version'] = 1;
        $meta['reserved_treasury_transaction_id'] = $tx->id;
        $meta['manager_user_id'] = $superAdmin->id;
        $req->update([
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
            'metadata' => $meta,
        ]);

        $reassignedItem = DocumentRenewalClaimService::reassign(
            actor: $superAdmin,
            request: $req->fresh(),
            targetEmployee: $owner2,
            reason: 'Workload balancing',
        );

        $this->assertNull(DocumentRenewalClaimService::activeAssignmentContext());
        $this->assertFalse(TaskAssignment::isRenewalGuardBypassed());

        // Single TaskAssignmentItem preserved with original due_date, moved to new assignment and in_progress
        $this->assertSame($item->id, $reassignedItem->id);
        $this->assertSame($originalDueDate, $reassignedItem->due_date?->toDateString());
        $this->assertSame(TaskStatus::IN_PROGRESS, $reassignedItem->status);
        $this->assertSame($owner2->id, (int) $reassignedItem->taskAssignment->employee_id);

        // Request moved back to claimed for owner2 with review/manager/reservation metadata cleared
        $freshReq = $req->fresh();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $freshReq->status);
        $this->assertSame($owner2->id, (int) $freshReq->responsible_employee_id);
        $this->assertArrayNotHasKey('reserved_treasury_transaction_id', $freshReq->metadata);
        $this->assertArrayNotHasKey('treasury_approved_at', $freshReq->metadata);
        $this->assertArrayNotHasKey('manager_user_id', $freshReq->metadata);
        $this->assertCount(1, $freshReq->metadata['reassignment_history'] ?? []);

        // Treasury reservation released, pending review returned with SCOPE_CHANGE, invoice reset to draft
        $freshTx = TreasuryTransaction::query()->findOrFail($tx->id);
        $this->assertArrayNotHasKey('reserved_by_renewal_request_id', $freshTx->metadata ?? []);

        $freshReview = $review->fresh();
        $this->assertSame(TaskAssignmentItemReview::DECISION_RETURNED, $freshReview->decision);
        $this->assertSame(TaskAssignmentItemReview::RETURN_SCOPE_CHANGE, $freshReview->return_category);

        $freshInvoice = $invoice->fresh();
        $this->assertSame('draft', $freshInvoice->metadata['renewal_workflow_status'] ?? null);
        $this->assertArrayNotHasKey('treasury_approved_at', $freshInvoice->metadata ?? []);

        $this->assertSame(1, UnifiedAuditLog::query()->where('action_type', 'document_renewal_reassigned')->count());
        Notification::assertSentTo($owner2->user, BaseSystemNotification::class);
    }

    public function test_auto_assign_returns_unstable_deferred_when_claimants_change_during_defensive_recheck(): void
    {
        Notification::fake();

        $company = $this->createCompany('Phase4 Unstable Co');
        $req = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        )['request']->fresh();

        $owner1 = $this->createSaudiOwnerEmployee($company, 'p4-u1@test.local');
        $owner2User = User::query()->create([
            'name' => 'Unstable Owner 2',
            'email' => 'p4-u2@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => GeneralStatus::ACTIVE,
        ]);
        Employee::withoutEvents(fn () => Employee::query()->create([
            'user_id' => $owner2User->id,
            'company_id' => $company->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ]));

        // Toggle owner2 in/out across the 4 live claimant reads (attempt 1 main -> defensive, attempt 2 main -> defensive)
        // so both attempts observe 1 claimant initially then 2 on defensive re-check -> unstable_deferred.
        $readPhase = 0;
        $owner2RecordId = null;
        Employee::retrieved(function (Employee $emp) use ($company, $owner1, $owner2User, &$readPhase, &$owner2RecordId): void {
            if ((int) $emp->id === (int) $owner1->id && $owner2RecordId === null && $readPhase < 4) {
                $readPhase++;
                if ($readPhase === 1 || $readPhase === 3) {
                    $owner2RecordId = DB::table('owners')->insertGetId([
                        'user_id' => $owner2User->id,
                        'company_id' => $company->id,
                        'status' => GeneralStatus::ACTIVE->value,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                return;
            }

            if ((int) $emp->user_id === (int) $owner2User->id && $owner2RecordId !== null && $readPhase < 4) {
                $readPhase++;
                if ($readPhase === 2) {
                    DB::table('owners')->where('id', $owner2RecordId)->delete();
                    $owner2RecordId = null;
                }
            }
        });

        try {
            $result = DocumentRenewalClaimService::autoAssignSoleCandidate($req);
        } finally {
            $readPhase = 99;
        }

        $this->assertSame('unstable_deferred', $result['outcome']);
        $this->assertSame(2, $result['eligible_count']);
        $this->assertNull($result['item']);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $req->fresh()->status);
        $this->assertNull($req->fresh()->responsible_employee_id);
        $this->assertSame(0, TaskAssignment::query()->count());
        $this->assertSame(0, TaskAssignmentItem::query()->count());
    }

    public function test_reassign_rollback_after_reservation_release_restores_treasury_review_invoice_and_sends_no_notifications(): void
    {
        Notification::fake();

        $superAdmin = $this->createSuperAdmin('p4-rb-super@test.local');
        $company = $this->createCompany('Phase4 Reassign Rollback Co');
        $owner1 = $this->createSaudiOwnerEmployee($company, 'p4-rb1@test.local');
        $owner2 = $this->createSaudiOwnerEmployee($company, 'p4-rb2@test.local');

        $req = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        )['request']->fresh();

        $claimed = DocumentRenewalClaimService::claim($owner1->user, $req);
        $item = $claimed['item'];
        Notification::fake(); // reset after claim notification

        FinancialTreasuryService::post(
            companyId: $company->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 1000,
            description: 'Initial balance',
        );
        $tx = FinancialTreasuryService::post(
            companyId: $company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 400,
            description: 'Reserved payment',
            metadata: [
                'reserved_by_renewal_request_id' => $req->id,
                'reserved_by_renewal_version' => 1,
            ],
        );

        $invoice = Invoice::query()->findOrFail($req->metadata['invoice_id']);
        $invoice->update([
            'metadata' => array_merge($invoice->metadata ?? [], [
                'renewal_workflow_status' => 'pending_manager',
                'treasury_approved_at' => now()->toIso8601String(),
                'treasury_approved_by_user_id' => $superAdmin->id,
            ]),
        ]);

        $review = TaskAssignmentItemReview::query()->create([
            'task_assignment_item_id' => $item->id,
            'attempt_number' => 1,
            'submitted_by' => $owner1->user_id,
            'submitted_at' => now(),
            'decision' => TaskAssignmentItemReview::DECISION_PENDING,
        ]);

        $req->refresh();
        $meta = $req->metadata ?? [];
        $meta['treasury_approved_at'] = now()->toIso8601String();
        $meta['treasury_approved_by_user_id'] = $superAdmin->id;
        $meta['treasury_approved_version'] = 1;
        $meta['reserved_treasury_transaction_id'] = $tx->id;
        $req->update([
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
            'metadata' => $meta,
        ]);

        // Fail right after resetPendingReviewState() has released treasury reservation, returned review, and reset invoice
        $shouldFail = true;
        UnifiedDeficiencyTask::updating(function (UnifiedDeficiencyTask $updating) use ($req, &$shouldFail): void {
            if (! $shouldFail || (int) $updating->id !== (int) $req->id) {
                return;
            }
            $shouldFail = false;
            throw new \RuntimeException('Simulated failure after reservation release');
        });

        try {
            try {
                DocumentRenewalClaimService::reassign($superAdmin, $req->fresh(), $owner2, 'Must roll back');
                $this->fail('Expected RuntimeException was not thrown');
            } catch (\RuntimeException $e) {
                $this->assertSame('Simulated failure after reservation release', $e->getMessage());
            }
        } finally {
            $shouldFail = false;
        }

        // Everything must be restored cleanly by transaction rollback
        $this->assertNull(DocumentRenewalClaimService::activeAssignmentContext());
        $this->assertFalse(TaskAssignment::isRenewalGuardBypassed());

        $freshTx = TreasuryTransaction::query()->findOrFail($tx->id);
        $this->assertSame($req->id, (int) ($freshTx->metadata['reserved_by_renewal_request_id'] ?? 0));

        $this->assertSame(TaskAssignmentItemReview::DECISION_PENDING, $review->fresh()->decision);
        $this->assertSame('pending_manager', $invoice->fresh()->metadata['renewal_workflow_status'] ?? null);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER, $req->fresh()->status);
        $this->assertSame($owner1->id, (int) $req->fresh()->responsible_employee_id);
        $this->assertSame(1, TaskAssignment::query()->count());
        Notification::assertNothingSent();
    }

    public function test_internal_assignment_entry_points_block_external_callers_even_with_active_ineligible_employee(): void
    {
        // assignLockedRequest and withTrustedAssignmentContext must stay private static
        $reflection = new \ReflectionClass(RenewalAssignmentService::class);
        $this->assertTrue($reflection->getMethod('assignLockedRequest')->isPrivate());
        $this->assertTrue($reflection->getMethod('withTrustedAssignmentContext')->isPrivate());

        $superAdmin = $this->createSuperAdmin('p4-guard-super@test.local');
        $companyA = $this->createCompany('Phase4 Guard Co A');
        $companyB = $this->createCompany('Phase4 Guard Co B');
        $ownerA = $this->createSaudiOwnerEmployee($companyA, 'p4-ga@test.local');
        $activeIneligibleFromB = $this->createSaudiOwnerEmployee($companyB, 'p4-gb@test.local');

        $reqA = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $companyA,
            companyId: $companyA->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $companyA->trade_name,
        )['request']->fresh();

        // Even on an available V2 request with an active (but company-ineligible) employee,
        // direct external call to assignSoleCandidateToLockedV2Request MUST fail immediately.
        $availableCo = $this->createCompany('Phase4 Guard Available Co');
        $availableReq = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $availableCo,
            companyId: $availableCo->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $availableCo->trade_name,
        )['request']->fresh();

        try {
            RenewalAssignmentService::assignSoleCandidateToLockedV2Request($availableReq, $activeIneligibleFromB);
            $this->fail('Expected LogicException for direct external caller with ineligible active employee');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('RenewalClaimEvaluationService', $e->getMessage());
            $this->assertNull(DocumentRenewalClaimService::activeAssignmentContext());
            $this->assertFalse(TaskAssignment::isRenewalGuardBypassed());
        }
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $availableReq->fresh()->status);

        // Direct external call to createReassignmentTaskAssignment with an active ineligible employee MUST also fail.
        $itemA = TaskAssignmentItem::query()->where('renewal_request_id', $reqA->id)->firstOrFail();
        try {
            RenewalAssignmentService::createReassignmentTaskAssignment(
                locked: $reqA,
                lockedItem: $itemA,
                targetEmployee: $activeIneligibleFromB,
                actor: $superAdmin,
                oldAssignment: $itemA->taskAssignment,
            );
            $this->fail('Expected LogicException for direct external caller to createReassignmentTaskAssignment');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('RenewalReassignmentService', $e->getMessage());
            $this->assertNull(DocumentRenewalClaimService::activeAssignmentContext());
            $this->assertFalse(TaskAssignment::isRenewalGuardBypassed());
        }
        $this->assertSame($ownerA->id, (int) $reqA->fresh()->responsible_employee_id);
    }
}
