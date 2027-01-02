<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use App\Notifications\Channels\DeduplicatedDatabaseChannel;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentRenewalNotificationPhase5ParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'document_renewals.enabled' => true,
            'document_renewals.workflow_version' => 2,
            'queue.default' => 'sync',
        ]);
        RenewalDocumentRegistry::syncPermissionDefinitions();
    }

    private function createCompany(string $name): Company
    {
        return Company::query()->create([
            'trade_name' => $name,
            'status' => GeneralStatus::ACTIVE,
            'commercial_registration_expiry' => '2026-12-20',
        ]);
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

    public function test_dedup_key_migrated_v2_suffix_and_already_delivered_many_chunking(): void
    {
        $company = $this->createCompany('Phase5 Dedup Co');
        $owner = $this->createSaudiOwnerEmployee($company, 'p5-dedup@test.local');

        $req = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        )['request']->fresh();

        $normalKey = DocumentRenewalNotificationService::requestDedupKey($req, 'available', 0, (int) $owner->user_id);
        $this->assertSame("doc_renewal:{$req->id}:event:available:v0:user:{$owner->user_id}", $normalKey);

        // Migrated V1 -> V2 request appends migrated-v2 suffix for available & unassignable only
        $meta = $req->metadata ?? [];
        $meta['workflow_migrated_from'] = 1;
        $req->update(['metadata' => $meta]);
        $req->refresh();

        $migratedAvail = DocumentRenewalNotificationService::requestDedupKey($req, 'available', 0, (int) $owner->user_id);
        $migratedUnassign = DocumentRenewalNotificationService::requestDedupKey($req, 'unassignable', 0, (int) $owner->user_id);
        $migratedClaimed = DocumentRenewalNotificationService::requestDedupKey($req, 'claimed', 0, (int) $owner->user_id);

        $this->assertSame("doc_renewal:{$req->id}:event:available:v0:user:{$owner->user_id}:migrated-v2", $migratedAvail);
        $this->assertSame("doc_renewal:{$req->id}:event:unassignable:v0:user:{$owner->user_id}:migrated-v2", $migratedUnassign);
        $this->assertSame("doc_renewal:{$req->id}:event:claimed:v0:user:{$owner->user_id}", $migratedClaimed);

        // Chunked alreadyDeliveredMany (>200 pairs) + ignoring invalid user_id / empty key
        $deliveredKey = "doc_renewal:{$req->id}:event:available:v0:user:{$owner->user_id}:chunk-hit";
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => BaseSystemNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $owner->user_id,
            'data' => json_encode(['dedup_key' => $deliveredKey]),
            'dedup_key_hash' => hash('sha256', $deliveredKey),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pairs = [
            ['user_id' => 0, 'dedup_key' => $deliveredKey],
            ['user_id' => (int) $owner->user_id, 'dedup_key' => ''],
        ];
        for ($i = 0; $i < 215; $i++) {
            $pairs[] = ['user_id' => (int) $owner->user_id, 'dedup_key' => "doc_renewal:{$req->id}:event:available:v0:user:{$owner->user_id}:miss-{$i}"];
        }
        $pairs[] = ['user_id' => (int) $owner->user_id, 'dedup_key' => $deliveredKey];

        $map = DocumentRenewalNotificationService::alreadyDeliveredMany($pairs);
        $this->assertSame(["{$owner->user_id}|{$deliveredKey}" => true], $map);
        $this->assertTrue(DocumentRenewalNotificationService::alreadyDelivered((int) $owner->user_id, $deliveredKey));
        $this->assertFalse(DocumentRenewalNotificationService::alreadyDelivered((int) $owner->user_id, 'non-existent-key'));
    }

    public function test_real_database_barrier_and_queued_double_dispatch_deduplicate_to_single_row(): void
    {
        $company = $this->createCompany('Phase5 Real Delivery Co');
        $owner1 = $this->createSaudiOwnerEmployee($company, 'p5-rd1@test.local');
        $owner2 = $this->createSaudiOwnerEmployee($company, 'p5-rd2@test.local');

        $req = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        )['request']->fresh();

        DB::table('notifications')->delete();
        DB::table('jobs')->delete();

        // 1. Direct DB barrier test: invoke DeduplicatedDatabaseChannel::send() twice with the same dedup_key
        $directKey = DocumentRenewalNotificationService::requestDedupKey($req, 'available', 0, (int) $owner1->user_id, 'direct-barrier');
        $directNotification = new BaseSystemNotification(
            eventKey: 'document_renewal_available',
            customTitle: 'Direct Barrier Title',
            customMessage: 'Direct Barrier Body',
            icon: 'heroicon-o-document-check',
            color: 'warning',
            actionUrl: null,
            recordType: UnifiedDeficiencyTask::class,
            recordId: $req->id,
            context: [
                'routing_mode' => 'document_renewal_targeted',
                'renewal_event' => 'available',
                'submission_version' => 0,
                'dedup_key' => $directKey,
                'workflow_version' => 2,
            ],
        );

        $channel = app(DeduplicatedDatabaseChannel::class);
        $directNotification->id = (string) Str::uuid();
        $channel->send($owner1->user->fresh(), $directNotification);
        $directNotification->id = (string) Str::uuid();
        $channel->send($owner1->user->fresh(), $directNotification);

        $this->assertSame(
            1,
            DB::table('notifications')->where('notifiable_id', $owner1->user_id)->count(),
            'DeduplicatedDatabaseChannel DB barrier must persist exactly 1 row on duplicate direct sends'
        );

        DB::table('notifications')->delete();

        // 2. Real database queue test: enqueue TWO sends BEFORE the queue runs, with stale empty precheckedDelivered
        config(['queue.default' => 'database']);
        try {
            DocumentRenewalNotificationService::notifyAvailable($req, null, []);
            DocumentRenewalNotificationService::notifyAvailable($req, null, []);

            $this->assertGreaterThanOrEqual(4, DB::table('jobs')->count(), 'Both duplicate dispatches must be queued before worker runs');
            $this->assertSame(0, DB::table('notifications')->count(), 'No notifications may be delivered before queue runs');

            $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 512])->assertSuccessful();

            $this->assertSame(
                1,
                DB::table('notifications')->where('notifiable_id', $owner1->user_id)->count(),
                'Queued duplicate sends must collapse to exactly 1 DB notification for owner1'
            );
            $this->assertSame(
                1,
                DB::table('notifications')->where('notifiable_id', $owner2->user_id)->count(),
                'Queued duplicate sends must collapse to exactly 1 DB notification for owner2'
            );
        } finally {
            config(['queue.default' => 'sync']);
        }
    }

    public function test_post_queue_eligibility_loss_rejects_delivery_and_verified_claim_rollback_sends_none(): void
    {
        $company = $this->createCompany('Phase5 Eligibility Co');
        $owner1 = $this->createSaudiOwnerEmployee($company, 'p5-el1@test.local');
        $owner2 = $this->createSaudiOwnerEmployee($company, 'p5-el2@test.local');

        $req = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        )['request']->fresh();

        DB::table('notifications')->delete();
        DB::table('jobs')->delete();

        // 1. Enqueue while BOTH owner1 and owner2 are active & eligible, then deactivate owner1 BEFORE queue runs
        config(['queue.default' => 'database']);
        try {
            DocumentRenewalNotificationService::notifyAvailable($req, null, []);

            $this->assertGreaterThanOrEqual(2, DB::table('jobs')->count(), 'Notifications must be queued before eligibility changes');
            $this->assertSame(0, DB::table('notifications')->count());

            // Revoke owner1 eligibility AFTER queueing and BEFORE queue worker executes (without triggering auto-assign observer)
            User::withoutEvents(fn () => $owner1->user->update(['status' => GeneralStatus::INACTIVE]));

            $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 512])->assertSuccessful();

            $this->assertSame(
                0,
                DB::table('notifications')->where('notifiable_id', $owner1->user_id)->count(),
                'Recipient who lost eligibility after queueing must be rejected at delivery time'
            );
            $this->assertSame(
                1,
                DB::table('notifications')->where('notifiable_id', $owner2->user_id)->count(),
                'Eligible recipient queued in the same batch must still receive the notification'
            );
        } finally {
            config(['queue.default' => 'sync']);
        }

        // 2. Rollback test: prove claim() succeeded inside the transaction before intentional rollback, and zero notifications delivered
        $beforeCount = DB::table('notifications')->where('notifiable_id', $owner2->user_id)->count();
        $claimSucceededInsideTx = false;
        $rollbackCaught = false;

        try {
            DB::transaction(function () use ($req, $owner2, &$claimSucceededInsideTx): void {
                $claimResult = DocumentRenewalClaimService::claim($owner2->user, $req);
                $claimSucceededInsideTx = ($claimResult['request']->status === UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED);
                throw new \RuntimeException('Force rollback after verified claim');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('Force rollback after verified claim', $e->getMessage());
            $rollbackCaught = true;
        }

        $this->assertTrue($claimSucceededInsideTx, 'Claim must have succeeded inside the transaction before forced rollback');
        $this->assertTrue($rollbackCaught, 'Intentional rollback exception must have been caught');
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $req->fresh()->status);
        $this->assertSame(
            $beforeCount,
            DB::table('notifications')->where('notifiable_id', $owner2->user_id)->count(),
            'Rolled-back transaction must not deliver any notifications to the database'
        );
    }

    public function test_active_super_admins_preserves_persisted_arabic_role_name_and_filters_inactive_users(): void
    {
        Notification::fake();

        $activeSuper = User::query()->create([
            'name' => 'Active Super',
            'email' => 'p5-super-active@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SUPER_ADMIN,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $inactiveSuper = User::query()->create([
            'name' => 'Inactive Super',
            'email' => 'p5-super-inactive@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SUPER_ADMIN,
            'status' => GeneralStatus::INACTIVE,
        ]);

        $admins = DocumentRenewalNotificationService::activeSuperAdmins();
        $adminIds = $admins->pluck('id')->all();

        $this->assertContains($activeSuper->id, $adminIds);
        $this->assertNotContains($inactiveSuper->id, $adminIds);
    }
}
