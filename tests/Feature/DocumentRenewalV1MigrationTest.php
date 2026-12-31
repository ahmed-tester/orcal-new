<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialCashDirection;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\TaskAssignmentItem;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Notifications\TargetedNotificationEligibilityService;
use App\Services\Tasks\Renewals\DocumentRenewalMigrationService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class DocumentRenewalV1MigrationTest extends TestCase
{
    use RefreshDatabase;

    private function legacy(int $owners = 0): UnifiedDeficiencyTask
    {
        config(['document_renewals.enabled' => true, 'document_renewals.workflow_version' => 1]);
        $company = Company::query()->create([
            'trade_name' => 'Migration '.uniqid(), 'status' => GeneralStatus::ACTIVE,
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        for ($i = 0; $i < $owners; $i++) {
            $user = User::factory()->create(['user_type' => UserType::OWNER, 'status' => GeneralStatus::ACTIVE]);
            Employee::query()->create([
                'user_id' => $user->id, 'company_id' => $company->id,
                'employment_type' => EmploymentType::FULL_TIME->value, 'status' => GeneralStatus::ACTIVE,
            ]);
            Owner::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);
        }
        DocumentRenewalRequestService::scan(types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION], asOfDate: Carbon::parse('2026-12-22'));
        config(['document_renewals.workflow_version' => 2]);

        return UnifiedDeficiencyTask::documentRenewals()->where('company_id', $company->id)->firstOrFail();
    }

    private function invoice(UnifiedDeficiencyTask $request): Invoice
    {
        return Invoice::query()->findOrFail($request->metadata['invoice_id']);
    }

    public function test_preview_is_read_only_and_apply_preserves_identity_for_zero_one_and_two_claimants(): void
    {
        Notification::fake();
        $zero = $this->legacy();
        $one = $this->legacy(1);
        $two = $this->legacy(2);
        $meta = $two->metadata;
        unset($meta['workflow_version']);
        $two->update(['metadata' => $meta]);
        $invoice = $this->invoice($two);
        $meta = $invoice->metadata;
        unset($meta['workflow_version']);
        $invoice->update(['metadata' => $meta]);
        $tables = ['unified_deficiency_tasks', 'invoices', 'task_assignments', 'task_assignment_items', 'treasury_transactions', 'unified_audit_logs', 'tasks', 'notifications', 'companies'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toArray(), $tables);
        $before = $snapshot();
        $this->artisan('documents:migrate-to-v2')->assertSuccessful();
        $this->assertEquals($before, $snapshot());
        $this->artisan('documents:migrate-to-v2', ['--apply' => true, '--request' => [$one->task_code]])->assertSuccessful();
        $this->assertFalse($zero->fresh()->isRenewalV2());
        $this->artisan('documents:migrate-to-v2', ['--apply' => true])->assertSuccessful();

        foreach ([$zero, $one, $two] as $request) {
            $fresh = $request->fresh();
            $this->assertTrue($fresh->isRenewalV2());
            $this->assertSame($request->task_code, $fresh->task_code);
            $this->assertSame($request->metadata['invoice_id'], $fresh->metadata['invoice_id']);
            $this->assertSame(2, $this->invoice($fresh)->metadata['workflow_version']);
            $this->assertSame('0.00', $this->invoice($fresh)->total_amount);
            $this->assertSame($request->metadata['settings_snapshot'], $fresh->metadata['settings_snapshot']);
        }
        $this->assertTrue($zero->fresh()->metadata['unassignable']);
        $this->assertSame('claimed', $one->fresh()->status);
        $this->assertSame('available', $two->fresh()->status);
        $this->assertSame(2, $two->fresh()->metadata['eligible_claimants_count']);
        $this->assertSame(1, TaskAssignmentItem::query()->count());
        $this->assertSame(3, Invoice::query()->count());
        $this->assertSame(0, TreasuryTransaction::query()->count());
        $this->assertSame(3, UnifiedAuditLog::query()->where('action_type', 'document_renewal_workflow_migrated')->count());
        $after = $snapshot();
        $this->artisan('documents:migrate-to-v2', ['--apply' => true])->assertSuccessful();
        $this->assertEquals($after, $snapshot());
    }

    public function test_unsafe_requests_are_skipped_without_writes(): void
    {
        Notification::fake();
        $paid = $this->legacy();
        $this->invoice($paid)->update(['total_amount' => 20, 'paid_amount' => 20]);
        $reserved = $this->legacy();
        FinancialTreasuryService::post(companyId: $reserved->company_id, direction: FinancialCashDirection::INCOMING, amount: 10, description: 'Reserved', metadata: ['reserved_by_renewal_request_id' => $reserved->id]);
        $claimed = $this->legacy();
        $claimed->update(['status' => 'claimed']);
        $conflict = $this->legacy();
        Company::query()->whereKey($conflict->company_id)->update(['commercial_registration_expiry' => '2027-01-01']);
        $missing = $this->legacy();
        $missing->update(['metadata' => array_merge($missing->metadata, ['invoice_id' => 999999])]);
        $history = $this->legacy();
        $history->update(['metadata' => array_merge($history->metadata, ['claimed_at' => now()->toIso8601String()])]);
        $requests = [$paid, $reserved, $claimed, $conflict, $missing, $history];
        $before = array_map(fn ($r) => $r->fresh()->getAttributes(), $requests);
        $this->artisan('documents:migrate-to-v2', ['--apply' => true])->assertSuccessful();
        $this->assertSame($before, array_map(fn ($r) => $r->fresh()->getAttributes(), $requests));
        $this->assertSame(0, UnifiedAuditLog::query()->where('action_type', 'document_renewal_workflow_migrated')->count());
        $this->assertSame(1, TreasuryTransaction::query()->count());
    }

    public function test_migrated_notifications_have_distinct_keys_and_stale_version_is_rejected(): void
    {
        Notification::fake();
        $request = $this->legacy(2);
        $owner = Owner::query()->where('company_id', $request->company_id)->firstOrFail()->user;
        $oldKey = DocumentRenewalNotificationService::requestDedupKey($request, 'available', 0, $owner->id);
        $this->artisan('documents:migrate-to-v2', ['--apply' => true])->assertSuccessful();
        $request->refresh();
        $newKey = DocumentRenewalNotificationService::requestDedupKey($request, 'available', 0, $owner->id);
        $this->assertSame($oldKey.':migrated-v2', $newKey);
        $reason = null;
        $this->assertFalse(TargetedNotificationEligibilityService::isEligibleForDocumentRenewal($owner, $request, ['renewal_event' => 'available', 'workflow_version' => 1], $reason));
        $this->assertSame('renewal_workflow_changed', $reason);
        $this->assertTrue(TargetedNotificationEligibilityService::isEligibleForDocumentRenewal($owner, $request, ['renewal_event' => 'available', 'workflow_version' => 2], $reason));
    }

    public function test_command_rejects_conflicting_options_and_disabled_configuration(): void
    {
        $request = $this->legacy();
        $this->artisan('documents:migrate-to-v2', ['--apply' => true, '--dry-run' => true])->assertExitCode(2);
        $this->artisan('documents:migrate-to-v2', ['--apply' => true, '--diagnose' => true])->assertExitCode(2);
        $this->artisan('documents:migrate-to-v2', ['--apply' => true, '--request' => ['']])->assertExitCode(2);
        config(['document_renewals.workflow_version' => 1]);
        $this->artisan('documents:migrate-to-v2', ['--apply' => true])->assertFailed();
        $this->assertFalse($request->fresh()->isRenewalV2());
    }

    public function test_diagnosis_reports_source_conflict_details_without_writes(): void
    {
        Notification::fake();
        $changed = $this->legacy();
        $missing = $this->legacy();
        $inactive = $this->legacy();
        $moved = $this->legacy();
        $invalid = $this->legacy();
        $noDate = $this->legacy();
        Company::query()->whereKey($changed->company_id)->update(['commercial_registration_expiry' => '2027-01-01']);
        Company::query()->whereKey($inactive->company_id)->update(['status' => GeneralStatus::INACTIVE->value]);
        Company::query()->whereKey($noDate->company_id)->update(['commercial_registration_expiry' => null]);
        $missing->update(['taskable_id' => 999999]);
        $moved->update(['taskable_id' => $changed->company_id]);
        $invalid->update(['taskable_type' => Employee::class]);
        $tables = ['unified_deficiency_tasks', 'invoices', 'task_assignments', 'task_assignment_items', 'treasury_transactions', 'unified_audit_logs', 'tasks', 'notifications', 'companies'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toArray(), $tables);
        $before = $snapshot();
        $rows = [];
        $summary = DocumentRenewalMigrationService::run([], false, function ($code, $result) use (&$rows): void {
            $rows[$code] = $result;
        }, diagnose: true);

        $this->assertSame(6, $summary['skipped']);
        $this->assertSame(0, $summary['failed']);
        foreach ([
            $changed->task_code => 'source_expiry_changed',
            $missing->task_code => 'source_missing',
            $inactive->task_code => 'source_inactive',
            $moved->task_code => 'source_company_changed',
            $invalid->task_code => 'source_binding_invalid',
            $noDate->task_code => 'source_expiry_missing_or_invalid',
        ] as $code => $cause) {
            $this->assertSame('source_conflict', $rows[$code]['reason']);
            $this->assertSame($cause, $rows[$code]['diagnosis']['cause']);
            $this->assertSame(1, $summary['source_conflicts_by_reason'][$cause]);
        }
        $this->assertSame('2026-12-01', $rows[$changed->task_code]['diagnosis']['request_expiry']);
        $this->assertSame('2027-01-01', $rows[$changed->task_code]['diagnosis']['current_expiry']);
        $this->assertSame($moved->company_id, $rows[$moved->task_code]['diagnosis']['request_company_id']);
        $this->assertSame($changed->company_id, $rows[$moved->task_code]['diagnosis']['source_company_id']);
        $this->artisan('documents:migrate-to-v2', ['--diagnose' => true, '--dry-run' => true, '--request' => [$changed->task_code]])
            ->expectsOutputToContain('"cause":"source_expiry_changed"')
            ->expectsOutputToContain('"source_conflicts_by_reason":{"source_expiry_changed":1}')
            ->assertSuccessful();
        $this->assertEquals($before, $snapshot());
        Notification::assertNothingSent();
    }

    public function test_invoice_update_failure_rolls_back_request_and_allows_retry(): void
    {
        Notification::fake();
        $request = $this->legacy(1);
        $invoice = $this->invoice($request);
        $beforeRequest = $request->getAttributes();
        $beforeInvoice = $invoice->getAttributes();
        $fail = true;
        Invoice::updating(function (Invoice $model) use ($invoice, &$fail): void {
            if ($fail && $model->id === $invoice->id && ($model->metadata['workflow_version'] ?? null) === 2) {
                throw new \RuntimeException('Injected invoice update failure');
            }
        });
        $this->artisan('documents:migrate-to-v2', ['--apply' => true])->assertFailed();
        $this->assertSame($beforeRequest, $request->fresh()->getAttributes());
        $this->assertSame($beforeInvoice, $invoice->fresh()->getAttributes());
        $this->assertSame(0, TaskAssignmentItem::query()->count());
        $this->assertSame(0, UnifiedAuditLog::query()->where('action_type', 'document_renewal_workflow_migrated')->count());
        $fail = false;
        $this->artisan('documents:migrate-to-v2', ['--apply' => true])->assertSuccessful();
        $this->assertTrue($request->fresh()->isRenewalV2());
        $this->assertSame(1, TaskAssignmentItem::query()->count());
    }

    public function test_all_eleven_document_types_migrate_without_changing_source_dates(): void
    {
        Notification::fake();
        config(['document_renewals.enabled' => true, 'document_renewals.workflow_version' => 1]);
        $company = Company::query()->create([
            'trade_name' => 'All document types', 'status' => GeneralStatus::ACTIVE,
            'commercial_registration_expiry' => '2026-12-01', 'municipality_license_expiry' => '2026-12-01',
            'civil_defense_license_expiry' => '2026-12-01', 'metadata' => ['subscriptions' => [
                'qiwa' => ['expiry_date' => '2026-12-01'], 'absher' => ['expiry_date' => '2026-12-01'],
                'spl' => ['expiry_date' => '2026-12-01'],
            ]],
        ]);
        $user = User::factory()->create(['user_type' => UserType::SAUDI_EMPLOYEE, 'status' => GeneralStatus::ACTIVE]);
        $employee = Employee::query()->create([
            'user_id' => $user->id, 'company_id' => $company->id, 'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE, 'contract_end_date' => '2026-12-01',
        ]);
        $detail = EmployeeDetail::query()->create([
            'employee_id' => $employee->id, 'iqama_number' => '2000000001', 'iqama_expiry' => '2026-12-01',
            'insurance_expiry' => '2026-12-01', 'work_permit_expiry' => '2026-12-01', 'passport_expiry' => '2026-12-01',
        ]);
        DocumentRenewalRequestService::scan(asOfDate: Carbon::parse('2026-12-22'));
        $this->assertSame(11, UnifiedDeficiencyTask::documentRenewals()->count());
        config(['document_renewals.workflow_version' => 2]);
        $sources = [$company, $employee, $detail];
        $before = array_map(fn ($source) => $source->fresh()->getAttributes(), $sources);
        $this->artisan('documents:migrate-to-v2', ['--apply' => true])->assertSuccessful();
        $this->assertSame(11, UnifiedDeficiencyTask::documentRenewals()->where('metadata->workflow_version', 2)->count());
        $this->assertSame(11, Invoice::renewalExpenses()->where('metadata->workflow_version', 2)->count());
        $this->assertSame($before, array_map(fn ($source) => $source->fresh()->getAttributes(), $sources));
        $this->assertSame(0, TreasuryTransaction::query()->count());
    }
}
