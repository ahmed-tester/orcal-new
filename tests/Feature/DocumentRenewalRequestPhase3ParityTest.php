<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Carbon\Carbon;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class DocumentRenewalRequestPhase3ParityTest extends TestCase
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

    private function createSuperAdmin(string $email = 'phase3-super@test.local'): User
    {
        return User::query()->create([
            'name' => 'Phase3 Super Admin',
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

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ]);

        Owner::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'status' => GeneralStatus::ACTIVE,
        ]);

        return $employee;
    }

    public function test_scan_dry_run_performs_zero_writes_and_live_scan_covers_all_source_classes_and_since_date(): void
    {
        Notification::fake();

        $company = $this->createCompany('Scan Parity Co', [
            'commercial_registration_expiry' => '2026-12-20',
            'municipality_license_expiry' => '2026-10-01', // excluded when sinceDate = 2026-11-01
            'metadata' => [
                'subscriptions' => [
                    'qiwa' => ['expiry_date' => '2026-12-25'],
                    'absher' => ['expiry_date' => 'not-a-valid-date'],
                ],
            ],
        ]);

        $ownerEmployee = $this->createSaudiOwnerEmployee($company, 'scan-owner@test.local');
        $ownerEmployee->update(['contract_end_date' => '2026-12-22']);

        EmployeeDetail::query()->create([
            'employee_id' => $ownerEmployee->id,
            'iqama_number' => '2123456789',
            'iqama_expiry' => '2026-12-24',
        ]);

        $types = [
            RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            RenewalDocumentRegistry::TYPE_MUNICIPALITY,
            RenewalDocumentRegistry::TYPE_SUBSCRIPTION_QIWA,
            RenewalDocumentRegistry::TYPE_SUBSCRIPTION_ABSHER,
            RenewalDocumentRegistry::TYPE_EMPLOYEE_CONTRACT,
            RenewalDocumentRegistry::TYPE_IQAMA,
        ];

        $drySummary = DocumentRenewalRequestService::scan(
            types: $types,
            dryRun: true,
            asOfDate: Carbon::parse('2026-12-30'),
            sinceDate: '2026-11-01',
        );

        $this->assertTrue($drySummary['dry_run']);
        $this->assertSame(4, $drySummary['due_count'], json_encode($drySummary['by_type']));
        $this->assertSame(4, $drySummary['created_count']);
        $this->assertSame(0, $drySummary['existing_count']);
        $this->assertSame(1, $drySummary['excluded_historical_count']);
        $this->assertSame(1, $drySummary['missing_or_invalid_date_count']);
        $this->assertSame(0, UnifiedDeficiencyTask::query()->count());
        $this->assertSame(0, Invoice::query()->count());
        Notification::assertNothingSent();

        $liveSummary = DocumentRenewalRequestService::scan(
            types: $types,
            dryRun: false,
            asOfDate: Carbon::parse('2026-12-30'),
            sinceDate: '2026-11-01',
        );

        $this->assertFalse($liveSummary['dry_run']);
        $this->assertSame(4, $liveSummary['due_count']);
        $this->assertSame(4, $liveSummary['created_count']);
        $this->assertSame(0, $liveSummary['existing_count']);
        $this->assertSame(1, $liveSummary['excluded_historical_count']);
        $this->assertSame(1, $liveSummary['missing_or_invalid_date_count']);
        $this->assertSame(4, UnifiedDeficiencyTask::query()->documentRenewals()->count());
        $this->assertSame(4, Invoice::query()->count());

        // Second live scan must find all 4 as existing and create nothing new
        $secondSummary = DocumentRenewalRequestService::scan(
            types: $types,
            dryRun: false,
            asOfDate: Carbon::parse('2026-12-30'),
            sinceDate: '2026-11-01',
        );

        $this->assertSame(4, $secondSummary['existing_count']);
        $this->assertSame(0, $secondSummary['created_count']);
        $this->assertSame(4, UnifiedDeficiencyTask::query()->documentRenewals()->count());
        $this->assertSame(4, Invoice::query()->count());
    }

    public function test_scan_preserves_v2_reevaluation_when_configured_v1_and_excludes_newly_created_requests(): void
    {
        Notification::fake();

        $companyA = $this->createCompany('Co A Existing V2', [
            'commercial_registration_expiry' => '2026-12-20',
        ]);
        // Create an open available V2 request with 0 claimants initially
        $v2Result = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $companyA,
            companyId: $companyA->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $companyA->trade_name,
        );
        $existingV2 = $v2Result['request']->fresh();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $existingV2->status);
        $this->assertTrue($existingV2->isRenewalV2());

        // Add sole eligible owner to Company A without triggering observer auto-reevaluation,
        // so the V2 request remains available until scan() runs under V1 config.
        $soleOwner = Owner::withoutEvents(fn () => Employee::withoutEvents(
            fn () => $this->createSaudiOwnerEmployee($companyA, 'sole-v2-in-v1@test.local')
        ));

        // Add a second company due for scan under V1 config
        $companyB = $this->createCompany('Co B New V1', [
            'commercial_registration_expiry' => '2026-12-21',
        ]);

        // Switch global config to V1
        config(['document_renewals.workflow_version' => 1]);

        $summary = DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            dryRun: false,
            asOfDate: Carbon::parse('2026-12-23'),
            sinceDate: '2026-11-01',
        );

        // Co B created under V1, while Co A's existing V2 request was STILL re-evaluated and auto-assigned
        $this->assertSame(1, $summary['created_count']);
        $this->assertArrayHasKey('reevaluation', $summary);
        $this->assertSame(1, $summary['reevaluation']['checked']);
        $this->assertSame(1, $summary['reevaluation']['auto_assigned']);

        $existingV2->refresh();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $existingV2->status);
        $this->assertSame($soleOwner->id, (int) $existingV2->responsible_employee_id);

        $createdV1 = UnifiedDeficiencyTask::query()->documentRenewals()->where('company_id', $companyB->id)->firstOrFail();
        $this->assertFalse($createdV1->isRenewalV2());
    }

    public function test_ensure_request_preserves_pre_transaction_and_locked_and_collision_eligible_count_paths(): void
    {
        Notification::fake();

        $company = $this->createCompany('Three Paths Co', [
            'commercial_registration_expiry' => '2026-12-20',
        ]);
        $this->createSaudiOwnerEmployee($company, 'owner1-paths@test.local');
        $this->createSaudiOwnerEmployee($company, 'owner2-paths@test.local');

        $first = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        );
        $this->assertTrue($first['created']);
        $this->assertSame(2, $first['eligible_count']);

        // Mutate stored metadata to a sentinel value (9) to distinguish live count vs metadata count
        $meta = $first['request']->fresh()->metadata;
        $meta['eligible_claimants_count'] = 9;
        $first['request']->update(['metadata' => $meta]);

        // Path 1: Pre-transaction existing check returns LIVE eligible count (2), NOT metadata (9)
        $preTxExisting = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
        );
        $this->assertFalse($preTxExisting['created']);
        $this->assertSame($first['request']->id, $preTxExisting['request']->id);
        $this->assertSame(2, $preTxExisting['eligible_count']);

        // Path 1 with precomputedEligibleManagers returns the precomputed count
        $precomputed = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $company->trade_name,
            precomputedEligibleManagers: collect(),
        );
        $this->assertFalse($precomputed['created']);
        $this->assertSame(0, $precomputed['eligible_count']);

        // Path 2: Found under lockForUpdate() inside transaction — returns stored metadata count (9), NOT live count (2)
        $companyPath2 = $this->createCompany('Path 2 Locked Co', [
            'commercial_registration_expiry' => '2026-12-20',
        ]);
        $this->createSaudiOwnerEmployee($companyPath2, 'path2-owner1@test.local');
        $this->createSaudiOwnerEmployee($companyPath2, 'path2-owner2@test.local');

        $path2TaskKey = RenewalDocumentRegistry::buildTaskKey(
            companyId: $companyPath2->id,
            sourceClass: Company::class,
            sourceId: $companyPath2->id,
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            expiryDate: '2026-12-20',
        );

        $path2InjectedId = null;
        $path2Armed = true;
        Company::retrieved(function (Company $retrieved) use ($companyPath2, $path2TaskKey, &$path2InjectedId, &$path2Armed): void {
            if (! $path2Armed || (int) $retrieved->id !== (int) $companyPath2->id) {
                return;
            }
            $path2Armed = false;

            $path2InjectedId = DB::table('unified_deficiency_tasks')->insertGetId([
                'company_id' => $companyPath2->id,
                'taskable_type' => Company::class,
                'taskable_id' => $companyPath2->id,
                'task_code' => 'REN-PATH2-0001',
                'task_key' => $path2TaskKey,
                'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
                'title' => 'Locked Concurrent Task',
                'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
                'metadata' => json_encode([
                    'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                    'document_type' => RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
                    'cycle_expiry_date' => '2026-12-20',
                    'eligible_claimants_count' => 9,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            $path2Result = DocumentRenewalRequestService::ensureRequest(
                documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
                source: $companyPath2,
                companyId: $companyPath2->id,
                branchId: null,
                expiryDate: '2026-12-20',
                sourceLabel: $companyPath2->trade_name,
            );
        } finally {
            $path2Armed = false;
        }

        $this->assertNotNull($path2InjectedId);
        $this->assertFalse($path2Result['created']);
        $this->assertSame($path2InjectedId, (int) $path2Result['request']->id);
        $this->assertSame(9, $path2Result['eligible_count']);
        $this->assertSame(0, Invoice::query()->where('company_id', $companyPath2->id)->count());

        // Path 3: Concurrent unique task_key QueryException — returns stored metadata count (7), NOT live count (2)
        $companyPath3 = $this->createCompany('Path 3 Collision Co', [
            'commercial_registration_expiry' => '2026-12-20',
        ]);
        $this->createSaudiOwnerEmployee($companyPath3, 'path3-owner1@test.local');
        $this->createSaudiOwnerEmployee($companyPath3, 'path3-owner2@test.local');

        $path3TaskKey = RenewalDocumentRegistry::buildTaskKey(
            companyId: $companyPath3->id,
            sourceClass: Company::class,
            sourceId: $companyPath3->id,
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            expiryDate: '2026-12-20',
        );

        $path3InjectedId = null;
        $path3CreatingArmed = true;
        $path3RollbackArmed = false;

        UnifiedDeficiencyTask::creating(function (UnifiedDeficiencyTask $task) use ($path3TaskKey, &$path3CreatingArmed, &$path3RollbackArmed): void {
            if (! $path3CreatingArmed || $task->task_key !== $path3TaskKey) {
                return;
            }
            $path3CreatingArmed = false;
            $path3RollbackArmed = true;

            throw new QueryException(
                'sqlite',
                'insert into unified_deficiency_tasks (task_key) values (?)',
                [$path3TaskKey],
                new \PDOException('UNIQUE constraint failed: unified_deficiency_tasks.task_key'),
            );
        });

        Event::listen(TransactionRolledBack::class, function () use ($companyPath3, $path3TaskKey, &$path3RollbackArmed, &$path3InjectedId): void {
            if (! $path3RollbackArmed) {
                return;
            }
            $path3RollbackArmed = false;

            $path3InjectedId = DB::table('unified_deficiency_tasks')->insertGetId([
                'company_id' => $companyPath3->id,
                'taskable_type' => Company::class,
                'taskable_id' => $companyPath3->id,
                'task_code' => 'REN-PATH3-0001',
                'task_key' => $path3TaskKey,
                'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
                'title' => 'Colliding Concurrent Task',
                'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
                'metadata' => json_encode([
                    'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                    'document_type' => RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
                    'cycle_expiry_date' => '2026-12-20',
                    'eligible_claimants_count' => 7,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            $path3Result = DocumentRenewalRequestService::ensureRequest(
                documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
                source: $companyPath3,
                companyId: $companyPath3->id,
                branchId: null,
                expiryDate: '2026-12-20',
                sourceLabel: $companyPath3->trade_name,
            );
        } finally {
            $path3CreatingArmed = false;
            $path3RollbackArmed = false;
        }

        $this->assertNotNull($path3InjectedId);
        $this->assertFalse($path3Result['created']);
        $this->assertSame($path3InjectedId, (int) $path3Result['request']->id);
        $this->assertSame(7, $path3Result['eligible_count']);
        $this->assertSame(0, Invoice::query()->where('company_id', $companyPath3->id)->count());
    }

    public function test_ensure_request_rolls_back_task_and_notifications_when_invoice_creation_fails(): void
    {
        Notification::fake();

        $company = $this->createCompany('Rollback Invoice Co', [
            'commercial_registration_expiry' => '2026-12-20',
        ]);
        $this->createSaudiOwnerEmployee($company, 'rollback-inv-owner@test.local');

        $shouldFail = true;
        Invoice::creating(function () use (&$shouldFail): void {
            if ($shouldFail) {
                throw new \RuntimeException('Simulated invoice creation failure');
            }
        });

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Simulated invoice creation failure');

            DocumentRenewalRequestService::ensureRequest(
                documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
                source: $company,
                companyId: $company->id,
                branchId: null,
                expiryDate: '2026-12-20',
                sourceLabel: $company->trade_name,
            );
        } finally {
            $shouldFail = false;
            $this->assertSame(0, UnifiedDeficiencyTask::query()->documentRenewals()->count(), 'Task must roll back when invoice creation fails');
            $this->assertSame(0, Invoice::query()->count(), 'No orphan invoice may exist');
            Notification::assertNothingSent();
        }
    }

    public function test_reevaluate_stable_zero_and_multiple_claimants_skips_writes_and_locks(): void
    {
        $superAdmin = $this->createSuperAdmin('stable-super@test.local');

        $companyZero = $this->createCompany('Stable Zero Co', [
            'commercial_registration_expiry' => '2026-12-20',
        ]);
        $zeroRes = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $companyZero,
            companyId: $companyZero->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $companyZero->trade_name,
        );

        $companyTwo = $this->createCompany('Stable Two Co', [
            'commercial_registration_expiry' => '2026-12-20',
        ]);
        $this->createSaudiOwnerEmployee($companyTwo, 'stable-two-a@test.local');
        $this->createSaudiOwnerEmployee($companyTwo, 'stable-two-b@test.local');
        $twoRes = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $companyTwo,
            companyId: $companyTwo->id,
            branchId: null,
            expiryDate: '2026-12-20',
            sourceLabel: $companyTwo->trade_name,
        );

        // Verify notifications were delivered for both requests before measuring stability
        $zeroKey = DocumentRenewalNotificationService::requestDedupKey($zeroRes['request']->fresh(), 'unassignable', 0, (int) $superAdmin->id);
        $this->assertArrayHasKey(
            $superAdmin->id.'|'.$zeroKey,
            DocumentRenewalNotificationService::alreadyDeliveredMany([
                ['user_id' => (int) $superAdmin->id, 'dedup_key' => $zeroKey],
            ])
        );

        DB::flushQueryLog();
        DB::enableQueryLog();

        $stats = DocumentRenewalRequestService::reevaluateAvailableRequests();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(2, $stats['checked']);
        $this->assertSame(1, $stats['unassignable']);
        $this->assertSame(1, $stats['available_multiple']);
        $this->assertSame(0, $stats['auto_assigned']);
        $this->assertSame(0, $stats['source_conflicts']);

        $writeOrLockQueries = array_values(array_filter($queries, static function (array $entry): bool {
            $sql = strtolower(trim($entry['query']));

            return str_starts_with($sql, 'insert ')
                || str_starts_with($sql, 'update ')
                || str_starts_with($sql, 'delete ')
                || str_contains($sql, 'for update');
        }));

        $this->assertSame([], $writeOrLockQueries, 'Stable 0/2+ requests must perform zero writes and zero locks');
    }

    public function test_scheduler_handles_null_deduplication_and_nested_null_rollback_safely(): void
    {
        $recorded = [];
        DocumentRenewalRequestService::setReevaluationRunnerForTesting(function (?array $companyIds) use (&$recorded): array {
            $recorded[] = $companyIds;

            return ['checked' => 0, 'auto_assigned' => 0, 'unassignable' => 0, 'available_multiple' => 0, 'source_conflicts' => 0];
        });

        try {
            // 1. Empty / invalid IDs do nothing
            DB::transaction(function (): void {
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([]);
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([0, -5]);
            });
            $this->assertSame([], $recorded);

            // 2. Duplicate company IDs are normalized & deduplicated; rolled-back nested null does NOT widen outer scope
            DB::transaction(function (): void {
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([10, 10, 20, 0, -3]);

                try {
                    DB::transaction(function (): void {
                        DocumentRenewalRequestService::scheduleReevaluationAfterCommit(null);
                        throw new \RuntimeException('Rollback nested null');
                    });
                } catch (\RuntimeException) {
                    // expected
                }
            });

            $this->assertCount(1, $recorded);
            $ids = $recorded[0];
            sort($ids);
            $this->assertSame([10, 20], $ids);

            // 3. Committed nested null widens root bucket to null (all companies)
            $recorded = [];
            DB::transaction(function (): void {
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([30]);
                DB::transaction(function (): void {
                    DocumentRenewalRequestService::scheduleReevaluationAfterCommit(null);
                });
            });

            $this->assertSame([null], $recorded);
        } finally {
            DocumentRenewalRequestService::setReevaluationRunnerForTesting(null);
        }
    }
}
