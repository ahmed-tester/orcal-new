<?php

namespace Tests\Feature;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Models\Branch;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedSuspenseAmount;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Financial\ServiceTransactionReceiptConnector;
use App\Services\ServiceTransactions\ServiceFinancialWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CashHandoverNoSideEffectsP23Test extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $otherCompany;

    private Branch $branch;

    private Branch $otherBranch;

    private User $admin;

    private User $collector;

    private User $treasuryOfficer;

    private User $outsider;

    private Employee $collectorEmployee;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->company = Company::create(['trade_name' => 'Alpha Company']);
        $this->otherCompany = Company::create(['trade_name' => 'Beta Company']);

        $this->branch = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'Alpha Main',
            'branch_code' => 'A1',
        ]);

        $this->otherBranch = Branch::create([
            'company_id' => $this->otherCompany->id,
            'name' => 'Beta Main',
            'branch_code' => 'B1',
        ]);

        foreach (['request_cash_handover', 'confirm_cash_handover', 'record_service_receipt', 'confirm_service_receipt'] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        $this->admin = User::create([
            'name' => 'Super Admin',
            'email' => 'p23-admin@example.test',
            'password' => bcrypt('password'),
            'user_type' => 'super_admin',
            'status' => 'active',
        ]);

        $this->collector = User::create([
            'name' => 'Collector User',
            'email' => 'p23-collector@example.test',
            'password' => bcrypt('password'),
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);
        $this->collector->givePermissionTo(['request_cash_handover', 'record_service_receipt', 'confirm_service_receipt']);

        $this->collectorEmployee = Employee::create([
            'user_id' => $this->collector->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
        ]);

        $this->treasuryOfficer = User::create([
            'name' => 'Treasury Officer',
            'email' => 'p23-treasury@example.test',
            'password' => bcrypt('password'),
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);
        $this->treasuryOfficer->givePermissionTo(['confirm_cash_handover']);

        Employee::create([
            'user_id' => $this->treasuryOfficer->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
        ]);

        $this->outsider = User::create([
            'name' => 'Outsider User',
            'email' => 'p23-outsider@example.test',
            'password' => bcrypt('password'),
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);
        $this->outsider->givePermissionTo(['request_cash_handover', 'confirm_cash_handover']);

        Employee::create([
            'user_id' => $this->outsider->id,
            'company_id' => $this->otherCompany->id,
            'branch_id' => $this->otherBranch->id,
        ]);

        $this->service = Service::create([
            'company_id' => $this->company->id,
            'name' => 'P2.3 Service',
            'price' => 1000,
            'default_gov_fee' => 1000,
        ]);
    }

    public function test_unauthenticated_calls_are_rejected_without_side_effects(): void
    {
        Notification::fake();

        $receipt = $this->createConfirmedCashReceipt(500);
        $handover = CashHandoverService::request(
            [$receipt->id => 500],
            ['request_key' => 'p23-unauth-setup'],
            $this->collector,
        );

        Notification::fake();
        Auth::logout();

        $snapshot = $this->captureSnapshot();

        try {
            CashHandoverService::request([$receipt->id => 500], ['request_key' => 'p23-unauth-new']);
            $this->fail('Expected AuthorizationException on unauthenticated request.');
        } catch (AuthorizationException) {
            // expected
        }

        try {
            CashHandoverService::confirm($handover, ['confirmation_key' => 'p23-unauth-confirm']);
            $this->fail('Expected AuthorizationException on unauthenticated confirm.');
        } catch (AuthorizationException) {
            // expected
        }

        try {
            CashHandoverService::reject($handover, 'Reason');
            $this->fail('Expected AuthorizationException on unauthenticated reject.');
        } catch (AuthorizationException) {
            // expected
        }

        try {
            CashHandoverService::cancel($handover, null, 'Reason');
            $this->fail('Expected AuthorizationException on unauthenticated cancel.');
        } catch (AuthorizationException) {
            // expected
        }

        try {
            CashHandoverService::reverse($handover, 'Reason');
            $this->fail('Expected AuthorizationException on unauthenticated reverse.');
        } catch (AuthorizationException) {
            // expected
        }

        $treasury = FinancialTreasuryService::post(
            companyId: $this->company->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 500,
            description: 'Existing entry',
        );
        $snapshotAfterTreasury = $this->captureSnapshot();

        try {
            CashHandoverService::linkExisting($handover, $treasury);
            $this->fail('Expected AuthorizationException on unauthenticated linkExisting.');
        } catch (AuthorizationException) {
            // expected
        }

        $this->assertSame($snapshotAfterTreasury, $this->captureSnapshot());
        Notification::assertNothingSent();
        $this->assertSame(FinancialHandoverStatus::SUBMITTED, $handover->fresh()->status);
    }

    public function test_unauthorized_user_is_rejected_including_on_idempotent_replays_without_side_effects(): void
    {
        Notification::fake();

        $receipt = $this->createConfirmedCashReceipt(500);
        $handover = CashHandoverService::request(
            [$receipt->id => 500],
            ['request_key' => 'p23-replay-auth'],
            $this->collector,
        );

        Notification::fake();
        $snapshotBeforeReplay = $this->captureSnapshot();

        try {
            CashHandoverService::request(
                [$receipt->id => 500],
                ['request_key' => 'p23-replay-auth'],
                $this->outsider,
            );
            $this->fail('Expected AuthorizationException on outsider replay of request().');
        } catch (AuthorizationException) {
            // expected
        }

        try {
            CashHandoverService::confirm($handover, [
                'confirmation_key' => 'p23-outsider-confirm',
                'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
            ], $this->outsider);
            $this->fail('Expected AuthorizationException on outsider confirm().');
        } catch (AuthorizationException) {
            // expected
        }

        try {
            CashHandoverService::reject($handover, 'Unauthorized rejection', $this->outsider);
            $this->fail('Expected AuthorizationException on outsider reject().');
        } catch (AuthorizationException) {
            // expected
        }

        try {
            CashHandoverService::cancel($handover, $this->outsider, 'Unauthorized cancel');
            $this->fail('Expected AuthorizationException on outsider cancel().');
        } catch (AuthorizationException) {
            // expected
        }

        $this->assertSame($snapshotBeforeReplay, $this->captureSnapshot());
        Notification::assertNothingSent();

        // Confirm legitimately, then verify outsider cannot replay confirm() or reverse()
        $item = $handover->items()->firstOrFail();
        CashHandoverService::confirm($handover, [
            'confirmation_key' => 'p23-valid-confirm',
            'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
            'confirmed_amounts' => [$item->id => 500],
        ], $this->treasuryOfficer);

        Notification::fake();
        $snapshotAfterConfirm = $this->captureSnapshot();

        try {
            CashHandoverService::confirm($handover->fresh(), [
                'confirmation_key' => 'p23-valid-confirm',
                'confirmed_amounts' => [$item->id => 500],
            ], $this->outsider);
            $this->fail('Expected AuthorizationException on outsider replay of confirm().');
        } catch (AuthorizationException) {
            // expected
        }

        try {
            CashHandoverService::reverse($handover->fresh(), 'Unauthorized reverse', $this->outsider);
            $this->fail('Expected AuthorizationException on outsider reverse().');
        } catch (AuthorizationException) {
            // expected
        }

        $this->assertSame($snapshotAfterConfirm, $this->captureSnapshot());
        Notification::assertNothingSent();
    }

    public function test_invalid_confirm_payload_leaves_zero_item_treasury_audit_or_notification_effects(): void
    {
        Notification::fake();

        $receipt = $this->createConfirmedCashReceipt(500);
        $handover = CashHandoverService::request(
            [$receipt->id => 500],
            ['request_key' => 'p23-invalid-confirm'],
            $this->collector,
        );
        $item = $handover->items()->firstOrFail();

        Notification::fake();
        $snapshot = $this->captureSnapshot();

        // Extra amount without required extra_note should fail BEFORE saving any item
        try {
            CashHandoverService::confirm($handover, [
                'confirmation_key' => 'p23-invalid-confirm-key',
                'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
                'confirmed_amounts' => [$item->id => 500],
                'extra_amount' => 50,
            ], $this->treasuryOfficer);
            $this->fail('Expected ValidationException when extra_note is missing.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('extra_note', $e->errors());
        }

        $this->assertSame($snapshot, $this->captureSnapshot());
        $this->assertSame(0.0, (float) $item->fresh()->confirmed_amount);
        $this->assertNull($item->fresh()->confirmed_at);
        $this->assertSame(FinancialHandoverStatus::SUBMITTED, $handover->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_confirm_replay_with_different_extra_amount_is_rejected_for_modern_and_legacy_records(): void
    {
        Notification::fake();

        $receipt = $this->createConfirmedCashReceipt(1000);
        $handover = CashHandoverService::request(
            [$receipt->id => 1000],
            ['request_key' => 'p23-extra-replay'],
            $this->collector,
        );
        $item = $handover->items()->firstOrFail();

        $payload = [
            'confirmation_key' => 'p23-extra-confirm-key',
            'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
            'confirmed_amounts' => [$item->id => 1000],
            'extra_amount' => 100,
            'extra_note' => 'Surplus cash counted',
        ];

        $confirmed = CashHandoverService::confirm($handover, $payload, $this->treasuryOfficer);

        Notification::fake();
        $snapshotAfterConfirm = $this->captureSnapshot();

        // Identical replay succeeds without duplicating any effects
        $replayed = CashHandoverService::confirm($confirmed->fresh(), $payload, $this->treasuryOfficer);
        $this->assertSame($confirmed->id, $replayed->id);
        $this->assertSame($snapshotAfterConfirm, $this->captureSnapshot());
        Notification::assertNothingSent();

        // Replay with same key & items but different extra_amount MUST fail
        $modifiedPayload = array_merge($payload, ['extra_amount' => 300]);
        try {
            CashHandoverService::confirm($confirmed->fresh(), $modifiedPayload, $this->treasuryOfficer);
            $this->fail('Expected ValidationException when replaying confirm() with different extra_amount.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('confirmation_key', $e->errors());
        }
        $this->assertSame($snapshotAfterConfirm, $this->captureSnapshot());
        Notification::assertNothingSent();

        // Legacy record without confirmation_fingerprint in metadata MUST also reject different extra_amount
        $legacyMeta = $confirmed->fresh()->metadata;
        unset($legacyMeta['confirmation_fingerprint']);
        $confirmed->update(['metadata' => $legacyMeta]);

        $replayedLegacy = CashHandoverService::confirm($confirmed->fresh(), $payload, $this->treasuryOfficer);
        $this->assertSame($confirmed->id, $replayedLegacy->id);

        try {
            CashHandoverService::confirm($confirmed->fresh(), $modifiedPayload, $this->treasuryOfficer);
            $this->fail('Expected ValidationException on legacy record replay with different extra_amount.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('confirmation_key', $e->errors());
        }
        $this->assertSame($snapshotAfterConfirm, $this->captureSnapshot());
        Notification::assertNothingSent();
    }

    public function test_required_sync_failure_rolls_back_confirm_and_reverse_completely(): void
    {
        Notification::fake();

        $receipt = $this->createConfirmedCashReceipt(400);
        $handover = CashHandoverService::request(
            [$receipt->id => 400],
            ['request_key' => 'p23-sync-fail'],
            $this->collector,
        );
        $item = $handover->items()->firstOrFail();

        Notification::fake();
        $snapshotBeforeConfirm = $this->captureSnapshot();

        $failingConnector = new class extends ServiceTransactionReceiptConnector
        {
            public function onHandoverChanged(Model $source): void
            {
                throw new RuntimeException('Simulated sync failure');
            }
        };

        $this->app->instance(ServiceTransactionReceiptConnector::class, $failingConnector);

        try {
            CashHandoverService::confirm($handover, [
                'confirmation_key' => 'p23-sync-fail-confirm',
                'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
                'confirmed_amounts' => [$item->id => 400],
            ], $this->treasuryOfficer);
            $this->fail('Expected RuntimeException when required sync fails during confirm().');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated sync failure', $e->getMessage());
        }

        // Everything must have rolled back atomically: status, items, treasury, audit, notifications
        $this->assertSame($snapshotBeforeConfirm, $this->captureSnapshot());
        $this->assertSame(FinancialHandoverStatus::SUBMITTED, $handover->fresh()->status);
        $this->assertSame(0.0, (float) $item->fresh()->confirmed_amount);
        Notification::assertNothingSent();

        // Restore real connector, confirm successfully, then test sync failure on reverse()
        $this->app->forgetInstance(ServiceTransactionReceiptConnector::class);

        $confirmed = CashHandoverService::confirm($handover->fresh(), [
            'confirmation_key' => 'p23-sync-ok-confirm',
            'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
            'confirmed_amounts' => [$item->id => 400],
        ], $this->treasuryOfficer);

        Notification::fake();
        $snapshotBeforeReverse = $this->captureSnapshot();

        $this->app->instance(ServiceTransactionReceiptConnector::class, $failingConnector);

        try {
            CashHandoverService::reverse($confirmed->fresh(), 'Reversal sync failure', $this->treasuryOfficer);
            $this->fail('Expected RuntimeException when required sync fails during reverse().');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated sync failure', $e->getMessage());
        }

        $this->assertSame($snapshotBeforeReverse, $this->captureSnapshot());
        $this->assertSame(FinancialHandoverStatus::CONFIRMED, $confirmed->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_outer_transaction_rollback_prevents_notifications_and_db_writes(): void
    {
        Notification::fake();

        $receipt = $this->createConfirmedCashReceipt(300);
        Notification::fake();
        $snapshotBeforeRequest = $this->captureSnapshot();

        try {
            DB::transaction(function () use ($receipt): void {
                CashHandoverService::request(
                    [$receipt->id => 300],
                    ['request_key' => 'p23-outer-rollback-request'],
                    $this->collector,
                );

                throw new RuntimeException('Outer rollback');
            });
            $this->fail('Expected RuntimeException from outer transaction.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame($snapshotBeforeRequest, $this->captureSnapshot());
        Notification::assertNothingSent();

        // Now create handover legitimately, then rollback confirm() and reject() inside outer transactions
        $handover = CashHandoverService::request(
            [$receipt->id => 300],
            ['request_key' => 'p23-outer-rollback-setup'],
            $this->collector,
        );
        $item = $handover->items()->firstOrFail();

        Notification::fake();
        $snapshotAfterRequest = $this->captureSnapshot();

        try {
            DB::transaction(function () use ($handover, $item): void {
                CashHandoverService::confirm($handover, [
                    'confirmation_key' => 'p23-outer-rollback-confirm',
                    'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
                    'confirmed_amounts' => [$item->id => 300],
                ], $this->treasuryOfficer);

                throw new RuntimeException('Outer rollback after confirm');
            });
            $this->fail('Expected RuntimeException from outer transaction.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame($snapshotAfterRequest, $this->captureSnapshot());
        $this->assertSame(FinancialHandoverStatus::SUBMITTED, $handover->fresh()->status);
        Notification::assertNothingSent();

        try {
            DB::transaction(function () use ($handover): void {
                CashHandoverService::reject($handover->fresh(), 'Will rollback', $this->treasuryOfficer);

                throw new RuntimeException('Outer rollback after reject');
            });
            $this->fail('Expected RuntimeException from outer transaction.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame($snapshotAfterRequest, $this->captureSnapshot());
        $this->assertSame(FinancialHandoverStatus::SUBMITTED, $handover->fresh()->status);
        Notification::assertNothingSent();

        // Outer rollback after cancel()
        try {
            DB::transaction(function () use ($handover): void {
                CashHandoverService::cancel($handover->fresh(), $this->collector, 'Will rollback cancel');

                throw new RuntimeException('Outer rollback after cancel');
            });
            $this->fail('Expected RuntimeException from outer transaction.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame($snapshotAfterRequest, $this->captureSnapshot());
        $this->assertSame(FinancialHandoverStatus::SUBMITTED, $handover->fresh()->status);
        Notification::assertNothingSent();

        // Confirm legitimately, then test outer rollback after reverse()
        $confirmed = CashHandoverService::confirm($handover->fresh(), [
            'confirmation_key' => 'p23-outer-rollback-confirm-real',
            'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
            'confirmed_amounts' => [$item->id => 300],
        ], $this->treasuryOfficer);

        Notification::fake();
        $snapshotAfterConfirm = $this->captureSnapshot();

        try {
            DB::transaction(function () use ($confirmed): void {
                CashHandoverService::reverse($confirmed->fresh(), 'Will rollback reverse', $this->treasuryOfficer);

                throw new RuntimeException('Outer rollback after reverse');
            });
            $this->fail('Expected RuntimeException from outer transaction.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame($snapshotAfterConfirm, $this->captureSnapshot());
        $this->assertSame(FinancialHandoverStatus::CONFIRMED, $confirmed->fresh()->status);
        Notification::assertNothingSent();

        // Test outer rollback after linkExisting() on a confirmed handover without linked treasury_transaction_id
        $confirmed->update(['treasury_transaction_id' => null]);
        $linkableTreasury = FinancialTreasuryService::post(
            companyId: $this->company->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 300,
            description: 'Linkable treasury entry',
        );
        $snapshotBeforeLink = $this->captureSnapshot();

        try {
            DB::transaction(function () use ($confirmed, $linkableTreasury): void {
                CashHandoverService::linkExisting($confirmed->fresh(), $linkableTreasury, $this->treasuryOfficer);

                throw new RuntimeException('Outer rollback after linkExisting');
            });
            $this->fail('Expected RuntimeException from outer transaction.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame($snapshotBeforeLink, $this->captureSnapshot());
        $this->assertNull($confirmed->fresh()->treasury_transaction_id);
        Notification::assertNothingSent();
    }

    public function test_deleted_source_handling_is_unified_while_non_source_errors_roll_back(): void
    {
        Notification::fake();

        $receipt = $this->createConfirmedCashReceipt(200);
        $handover = CashHandoverService::request(
            [$receipt->id => 200],
            ['request_key' => 'p23-deleted-source-unified'],
            $this->collector,
        );
        $item = $handover->items()->firstOrFail();

        // 1) A non-source_id ValidationException from find() must NOT be swallowed and must roll back completely
        Notification::fake();
        $snapshotBeforeError = $this->captureSnapshot();

        $unexpectedValidationConnector = new class extends ServiceTransactionReceiptConnector
        {
            public function find(int $sourceId): Model
            {
                throw ValidationException::withMessages([
                    'sync_state' => 'Unexpected connector validation failure',
                ]);
            }
        };

        $this->app->instance(ServiceTransactionReceiptConnector::class, $unexpectedValidationConnector);

        try {
            CashHandoverService::confirm($handover, [
                'confirmation_key' => 'p23-non-source-validation-fail',
                'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
                'confirmed_amounts' => [$item->id => 200],
            ], $this->treasuryOfficer);
            $this->fail('Expected ValidationException when find() fails for a non-source_id reason.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('sync_state', $e->errors());
        }

        $this->assertSame($snapshotBeforeError, $this->captureSnapshot());
        $this->assertSame(FinancialHandoverStatus::SUBMITTED, $handover->fresh()->status);
        Notification::assertNothingSent();

        // 2) ModelNotFoundException while source STILL EXISTS (e.g. source_type mismatch) must NOT be skipped
        $mismatchConnector = new class extends ServiceTransactionReceiptConnector
        {
            public function find(int $sourceId): Model
            {
                throw new ModelNotFoundException('Source type mismatch');
            }
        };

        $this->app->instance(ServiceTransactionReceiptConnector::class, $mismatchConnector);

        try {
            CashHandoverService::confirm($handover->fresh(), [
                'confirmation_key' => 'p23-mismatch-not-found-fail',
                'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
                'confirmed_amounts' => [$item->id => 200],
            ], $this->treasuryOfficer);
            $this->fail('Expected ModelNotFoundException to roll back when source record still exists.');
        } catch (ModelNotFoundException) {
            // expected
        }

        $this->assertSame($snapshotBeforeError, $this->captureSnapshot());
        $this->assertSame(FinancialHandoverStatus::SUBMITTED, $handover->fresh()->status);
        Notification::assertNothingSent();

        // 3) Only when the historical source is actually deleted is ModelNotFoundException safely skipped
        ServiceTransaction::whereKey($receipt->source_id)->delete();

        $confirmed = CashHandoverService::confirm($handover->fresh(), [
            'confirmation_key' => 'p23-deleted-source-ok',
            'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
            'confirmed_amounts' => [$item->id => 200],
        ], $this->treasuryOfficer);

        $this->assertSame(FinancialHandoverStatus::CONFIRMED, $confirmed->status);
        $this->assertNotNull($confirmed->treasury_transaction_id);

        $this->app->forgetInstance(ServiceTransactionReceiptConnector::class);
    }

    public function test_successful_reject_updates_status_writes_audit_and_notifies_without_treasury_movement(): void
    {
        Notification::fake();

        $receipt = $this->createConfirmedCashReceipt(250);
        $handover = CashHandoverService::request(
            [$receipt->id => 250],
            ['request_key' => 'p23-valid-reject'],
            $this->collector,
        );

        Notification::fake();
        $treasuryBefore = TreasuryTransaction::count();
        $auditsBefore = UnifiedAuditLog::where('action_type', 'financial_cash_handover_rejected')->count();

        $rejected = CashHandoverService::reject($handover, 'Cash count mismatch', $this->treasuryOfficer);

        $this->assertSame(FinancialHandoverStatus::REJECTED, $rejected->status);
        $this->assertSame('Cash count mismatch', $rejected->rejection_reason);
        $this->assertSame($treasuryBefore, TreasuryTransaction::count());
        $this->assertSame($auditsBefore + 1, UnifiedAuditLog::where('action_type', 'financial_cash_handover_rejected')->count());
        Notification::assertSentTo(
            $this->collector,
            BaseSystemNotification::class,
            fn (BaseSystemNotification $n): bool => $n->eventKey === 'ServiceFinancialHandoverRejected',
        );

        // Idempotent replay of reject() does not duplicate audit or notifications
        Notification::fake();
        $replayed = CashHandoverService::reject($rejected->fresh(), 'Cash count mismatch', $this->treasuryOfficer);
        $this->assertSame(FinancialHandoverStatus::REJECTED, $replayed->status);
        $this->assertSame($auditsBefore + 1, UnifiedAuditLog::where('action_type', 'financial_cash_handover_rejected')->count());
        Notification::assertNothingSent();
    }

    public function test_reverse_with_suppress_side_effects_preserves_deletion_contract(): void
    {
        Notification::fake();

        $receipt = $this->createConfirmedCashReceipt(350);
        $handover = CashHandoverService::request(
            [$receipt->id => 350],
            ['request_key' => 'p23-suppress-reverse'],
            $this->collector,
        );
        $item = $handover->items()->firstOrFail();

        $confirmed = CashHandoverService::confirm($handover, [
            'confirmation_key' => 'p23-suppress-confirm',
            'signature_code' => CashHandoverService::signatureCodeForDelivery($handover, $this->collector),
            'confirmed_amounts' => [$item->id => 350],
        ], $this->treasuryOfficer);

        Notification::fake();
        $auditsBefore = UnifiedAuditLog::where('action_type', 'financial_cash_handover_reversed')->count();
        $treasuryBefore = TreasuryTransaction::count();

        $reversed = CashHandoverService::reverse(
            $confirmed->fresh(),
            'Deletion reversal',
            $this->treasuryOfficer,
            suppressSideEffects: true,
        );

        $this->assertSame(FinancialHandoverStatus::REVERSED, $reversed->status);
        $this->assertSame($treasuryBefore + 1, TreasuryTransaction::count());
        $this->assertSame($auditsBefore, UnifiedAuditLog::where('action_type', 'financial_cash_handover_reversed')->count());
        Notification::assertNothingSent();
    }

    private function createConfirmedCashReceipt(float $amount): FinancialReceipt
    {
        $tx = ServiceTransaction::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'service_id' => $this->service->id,
            'employee_id' => $this->collectorEmployee->id,
            'transaction_date' => now()->toDateString(),
            'client_name' => 'P2.3 Client',
            'service_fee' => $amount,
            'government_fee' => 0,
            'total_amount' => $amount,
            'paid_amount' => 0,
            'remaining_amount' => $amount,
            'status' => 'pending',
        ]);

        ServiceFinancialWorkflowService::activate($tx, $this->admin);

        $receipt = FinancialReceiptService::record($tx, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'amount' => $amount,
            'collector_employee_id' => $this->collectorEmployee->id,
            'confirm' => true,
        ], $this->collector);

        $this->assertSame(FinancialReceiptStatus::CONFIRMED, $receipt->status);

        return $receipt;
    }

    /**
     * @return array<string, int>
     */
    private function captureSnapshot(): array
    {
        return [
            'handovers' => CashHandover::count(),
            'treasury' => TreasuryTransaction::count(),
            'suspense' => UnifiedSuspenseAmount::count(),
            'audits' => UnifiedAuditLog::count(),
        ];
    }
}
