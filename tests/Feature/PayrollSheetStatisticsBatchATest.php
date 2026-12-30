<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Resources\PayrollRecords\Pages\ListPayrollRecords;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Payroll\PayrollRecordFinancialService;
use App\Services\Payroll\PayrollSheetService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollSheetStatisticsBatchATest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Company $company;

    private Employee $employee;

    public function createApplication()
    {
        $database = ':memory:';
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $database;
        $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_SERVER['DB_DATABASE'] = $database;
        if (! isset(RefreshDatabaseState::$inMemoryConnections['sqlite'])) {
            RefreshDatabaseState::$migrated = false;
        }

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'trade_name' => 'Batch A Co',
            'legal_name' => 'Batch A Co LLC',
            'status' => 'active',
        ]);

        $this->superAdmin = User::factory()->create([
            'user_type' => 'super_admin',
            'status' => 'active',
        ]);

        $empUser = User::factory()->create([
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);

        $this->employee = Employee::create([
            'user_id' => $empUser->id,
            'company_id' => $this->company->id,
            'basic_salary' => 3000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        foreach ([
            'view_any_payroll_record',
            'create_payroll_record',
            'update_payroll_record',
            'delete_payroll_record',
            'submit_financial_request',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_skipped_employee_warning_is_sent_only_when_the_problem_changes(): void
    {
        $this->actingAs($this->superAdmin);
        $this->employee->update(['daily_work_hours' => null]);

        $oneEmployee = __('finance.payroll_records.sheet.skipped_employees_title', ['count' => 1]);
        $twoEmployees = __('finance.payroll_records.sheet.skipped_employees_title', ['count' => 2]);

        $component = Livewire::test(ListPayrollRecords::class)
            ->assertNotified($oneEmployee)
            ->call('loadSheet')
            ->assertNotNotified($oneEmployee);

        $anotherUser = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        $anotherEmployee = Employee::create([
            'user_id' => $anotherUser->id,
            'company_id' => $this->company->id,
            'basic_salary' => 3000,
            'daily_work_hours' => null,
            'status' => 'active',
        ]);

        $component->call('loadSheet')
            ->assertNotified($twoEmployees)
            ->call('loadSheet')
            ->assertNotNotified($twoEmployees);

        $this->employee->update(['daily_work_hours' => 8]);
        $anotherEmployee->update(['daily_work_hours' => 8]);

        $component->call('loadSheet')
            ->assertSet('skippedEmployeesWarningFingerprint', null)
            ->assertDispatched('notificationClosed')
            ->assertNotNotified($twoEmployees);

        $this->employee->update(['daily_work_hours' => null]);

        $component->call('loadSheet')->assertNotified($oneEmployee);
    }

    public function test_selecting_and_editing_salary_to_3600_never_fakes_disbursed_totals(): void
    {
        $this->actingAs($this->superAdmin);

        $component = Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('loadSheet');

        $component
            ->call('toggleEmployeeCheck', $this->employee->id)
            ->call('updateRowBasicSalary', $this->employee->id, 3600)
            ->assertSet('totalNetAmount', 3600.0)
            ->assertSet('totalPaidAmount', 0.0)
            ->assertSet('totalPendingAmount', 3600.0)
            ->assertSet('selectedForActionCount', 1)
            ->assertSet('selectedForActionAmount', 3600.0);

        // Bulk salary update while checked must also never fake paid amounts.
        $component
            ->set('bulkBasicSalary', 4200)
            ->call('applyBulkBasicSalary')
            ->assertSet('totalNetAmount', 4200.0)
            ->assertSet('totalPaidAmount', 0.0)
            ->assertSet('totalPendingAmount', 4200.0)
            ->assertSet('selectedForActionAmount', 4200.0);

        // Unchecking must preserve the unsaved basic salary edit (4200) and reset selection totals.
        $component
            ->call('toggleEmployeeCheck', $this->employee->id)
            ->assertSet('totalNetAmount', 4200.0)
            ->assertSet('selectedForActionCount', 0)
            ->assertSet('selectedForActionAmount', 0.0);
    }

    public function test_apply_check_all_does_not_mutate_paid_status(): void
    {
        $rows = [[
            'employee_id' => $this->employee->id,
            'net_amount' => 3600.0,
            'paid_amount' => 0.0,
            'remaining_amount' => 3600.0,
            'original_paid_amount' => 0.0,
            'original_remaining_amount' => 3600.0,
            'payment_status' => PaymentStatus::UNPAID,
            'original_payment_status' => PaymentStatus::UNPAID,
            'is_paid' => false,
        ]];

        $totals = PayrollSheetService::applyCheckAll($rows, true);

        $this->assertSame(0.0, $totals['totalPaidAmount']);
        $this->assertSame(3600.0, $totals['totalPendingAmount']);
        $this->assertSame(0.0, $rows[0]['paid_amount']);
        $this->assertSame(3600.0, $rows[0]['remaining_amount']);
        $this->assertFalse($rows[0]['is_paid']);
    }

    public function test_sheet_search_preserves_unsaved_amount_and_notes_without_saving_hidden_rows(): void
    {
        $this->actingAs($this->superAdmin);
        $id = $this->employee->id;
        $component = Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('updateRowBasicSalary', $id, 3600)
            ->set('notes.'.$id, 'Unsaved note')
            ->set('searchQuery', 'no-such-employee-123')
            ->assertSet('employeeRows', [])
            ->call('savePayrollDraft')
            ->assertNotified(__('finance.payroll_records.sheet.hidden_draft_edits'))
            ->set('searchQuery', '')
            ->assertSet('totalBasicAmount', 3600.0)
            ->assertSet('notes.'.$id, 'Unsaved note')
            ->assertSet('totalPaidAmount', 0.0);

        $this->assertFalse(DB::table('payroll_records')
            ->whereDate('payroll_month', '2026-12-01')
            ->where('employee_id', $id)
            ->exists());
        $component->call('loadSheet')->assertSet('totalBasicAmount', 3600.0);
    }

    public function test_sheet_context_change_cancels_or_discards_unsaved_changes_and_resets_selection(): void
    {
        $this->actingAs($this->superAdmin);
        $id = $this->employee->id;
        $component = Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('updateRowBasicSalary', $id, 3600)
            ->set('notes.'.$id, 'December draft')
            ->call('toggleEmployeeCheck', $id)
            ->set('sheetAttemptKey', 'sheet:december')
            ->set('bulkBasicSalary', 3600)
            ->set('payrollMonth', '2027-01')
            ->assertSet('payrollMonth', '2026-12')
            ->assertSet('totalBasicAmount', 3600.0)
            ->assertDispatched('open-modal', id: 'payroll-sheet-unsaved')
            ->call('cancelSheetContextChange')
            ->assertSet('pendingSheetView', null)
            ->assertSet('notes.'.$id, 'December draft')
            ->set('payrollMonth', '2027-01')
            ->call('discardAndChangeSheetContext')
            ->assertSet('payrollMonth', '2027-01')
            ->assertSet('checkedEmployees.'.$id, false)
            ->assertSet('sheetAttemptKey', '')
            ->assertSet('bulkBasicSalary', null)
            ->assertSet('totalBasicAmount', 3000.0);

        $this->assertNotSame('December draft', $component->get('notes.'.$id));
    }

    public function test_save_and_switch_saves_only_draft_in_the_old_context(): void
    {
        $this->actingAs($this->superAdmin);
        $id = $this->employee->id;
        Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('setOperationType', 'collection')
            ->call('updateRowBasicSalary', $id, 350)
            ->call('toggleEmployeeCheck', $id)
            ->set('payrollMonth', '2027-01')
            ->assertSet('payrollMonth', '2026-12')
            ->call('saveAndChangeSheetContext')
            ->assertSet('payrollMonth', '2027-01')
            ->assertSet('selectedForActionCount', 0)
            ->assertSet('sheetAttemptKey', '')
            ->assertSet('totalNetAmount', 0.0);

        $record = PayrollRecord::where('employee_id', $id)->where('operation_type', 'collection')->sole();
        $this->assertEquals(350, $record->net_amount);
        $this->assertEquals(0, $record->paid_amount);
        $this->assertSame('2026-12', $record->payroll_month->format('Y-m'));
    }

    public function test_context_change_without_edits_clears_selection_and_retry_key_immediately(): void
    {
        $this->actingAs($this->superAdmin);
        $id = $this->employee->id;
        Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('toggleEmployeeCheck', $id)
            ->set('sheetAttemptKey', 'sheet:old-month')
            ->set('bulkBasicSalary', 3600)
            ->set('payrollMonth', '2027-01')
            ->assertSet('payrollMonth', '2027-01')
            ->assertSet('pendingSheetView', null)
            ->assertSet('checkedEmployees.'.$id, false)
            ->assertSet('sheetAttemptKey', '')
            ->assertSet('bulkBasicSalary', null)
            ->assertSet('treasuryPreviewFingerprint', null)
            ->assertSet('selectedForActionAmount', 0.0);
    }

    public function test_multiple_company_change_preserves_page_and_pending_scope_on_cancel(): void
    {
        $this->actingAs($this->superAdmin);
        $otherCompany = Company::create(['trade_name' => 'Other Sheet Company', 'legal_name' => 'Other Sheet Company', 'status' => 'active']);
        $user = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create(['user_id' => $user->id, 'company_id' => $this->company->id, 'basic_salary' => 3000, 'daily_work_hours' => 8, 'status' => 'active']);
        $initial = [(string) $this->company->id];
        $requested = [...$initial, (string) $otherCompany->id];

        Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->set('filterMode', 'multiple_companies')
            ->set('selectedCompanyIds', $initial)
            ->set('sheetPerPage', 1)
            ->call('setSheetPage', 2)
            ->call('updateRowBasicSalary', $this->employee->id, 3600)
            ->set('selectedCompanyIds', $requested)
            ->assertSet('selectedCompanyIds', $initial)
            ->assertSet('pendingSheetView.view.selectedCompanyIds', $requested)
            ->assertSet('sheetPage', 2)
            ->call('cancelSheetContextChange')
            ->assertSet('sheetPage', 2)
            ->assertSet('pendingSheetView', null);
    }

    public function test_archive_cancel_and_hidden_draft_failure_return_to_interactive_sheet(): void
    {
        // The archive view renders MySQL expressions even for this empty archive.
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('YEAR', static fn ($date) => (int) substr($date, 0, 4), 1);
        $pdo->sqliteCreateFunction('MONTH', static fn ($date) => (int) substr($date, 5, 2), 1);
        $pdo->sqliteCreateFunction('DATE_FORMAT', static fn ($date, $format) => substr($date, 0, 7), 2);
        $pdo->sqliteCreateFunction('GREATEST', 'max', 2);
        $pdo->sqliteCreateFunction('JSON_UNQUOTE', static fn ($value) => $value, 1);
        $pdo->sqliteCreateFunction('JSON_SEARCH', static function ($json, $mode, $status, $escape, $path) {
            foreach (json_decode($json ?? '{}', true)['linked_collection_deductions'] ?? [] as $key => $item) {
                if ($item['status'] === $status) {
                    return '$.linked_collection_deductions.'.$key.'.status';
                }
            }

            return null;
        }, 5);

        $this->actingAs($this->superAdmin);
        $id = $this->employee->id;
        Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('updateRowBasicSalary', $id, 3600)
            ->set('searchQuery', 'no-such-employee-123')
            ->call('switchTab', 'records')
            ->assertSet('pageViewTab', 'records')
            ->call('openArchivedMonth', '2027-01')
            ->assertSet('pageViewTab', 'sheet')
            ->call('cancelSheetContextChange')
            ->assertSet('pageViewTab', 'sheet')
            ->assertSet('payrollMonth', '2026-12')
            ->call('switchTab', 'records')
            ->call('printArchivedMonth', '2027-01')
            ->call('saveAndChangeSheetContext')
            ->assertSet('pageViewTab', 'sheet')
            ->assertSet('pendingSheetView', null)
            ->assertSet('payrollMonth', '2026-12')
            ->assertNotified(__('finance.payroll_records.sheet.hidden_draft_edits'))
            ->set('searchQuery', '')
            ->assertSet('totalBasicAmount', 3600.0);
    }

    public function test_opening_employee_record_waits_for_save_or_discard(): void
    {
        $this->actingAs($this->superAdmin);
        $id = $this->employee->id;
        $component = Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('updateRowBasicSalary', $id, 3600)
            ->set('notes.'.$id, 'Saved note')
            ->call('openEmployeeRecord', $id)
            ->assertSet('pendingSheetView.employee_id', $id)
            ->assertNoRedirect()
            ->call('cancelSheetContextChange')
            ->assertSet('totalBasicAmount', 3600.0)
            ->assertNoRedirect();
        $this->assertFalse(DB::table('payroll_records')
            ->whereDate('payroll_month', '2026-12-01')
            ->where('employee_id', $id)
            ->exists());

        $component->call('openEmployeeRecord', $id)->call('saveAndChangeSheetContext')->assertRedirect();
        $this->assertTrue(DB::table('payroll_records')
            ->whereDate('payroll_month', '2026-12-01')
            ->where('employee_id', $id)
            ->where('basic_salary', 3600)
            ->where('notes', 'Saved note')
            ->exists());

        Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2027-01')
            ->call('updateRowBasicSalary', $id, 4500)
            ->set('notes.'.$id, 'Discarded note')
            ->call('openEmployeeRecord', $id)
            ->assertNoRedirect()
            ->call('discardAndChangeSheetContext')
            ->assertRedirect();
        $record = PayrollRecord::where('employee_id', $id)->whereDate('payroll_month', '2027-01-01')->sole();
        $this->assertSame(3000.0, (float) $record->basic_salary);
        $this->assertNotSame('Discarded note', $record->notes);
    }

    public function test_concurrently_protected_record_reports_conflict_without_false_success_or_modal_bypass(): void
    {
        $this->actingAs($this->superAdmin);
        $id = $this->employee->id;
        $record = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-12-01',
            'record_date' => '2026-12-01',
            'basic_salary' => 3000,
            'net_amount' => 3000,
            'paid_amount' => 0,
            'remaining_amount' => 3000,
            'payment_status' => PaymentStatus::UNPAID,
        ]);
        PayrollRecordFinancialService::activate($record);

        $saveAndSwitch = Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('updateRowBasicSalary', $id, 3600)
            ->set('payrollMonth', '2027-01')
            ->assertSet('payrollMonth', '2026-12')
            ->assertDispatched('open-modal', id: 'payroll-sheet-unsaved');

        $directDraft = Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('updateRowBasicSalary', $id, 3700);

        $preview = Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('updateRowBasicSalary', $id, 3800)
            ->call('toggleEmployeeCheck', $id);

        // Concurrently protect the record with an active approval request.
        $approvalRequest = FinancialApprovalRequest::create([
            'request_number' => 'FAR-CONFLICT-0001',
            'source_type' => 'payroll',
            'status' => FinancialApprovalStatus::PENDING_TREASURY,
            'version' => 1,
            'payroll_month' => '2026-12',
            'total_amount' => 3000,
            'employees_count' => 1,
            'submitted_by' => $this->superAdmin->id,
            'submitted_at' => now(),
        ]);
        FinancialApprovalRequestItem::create([
            'request_id' => $approvalRequest->id,
            'version' => 1,
            'payroll_record_id' => $record->id,
            'company_id' => $this->company->id,
            'employee_id' => $id,
            'payroll_month' => '2026-12',
            'employee_name_snapshot' => $this->employee->user->name,
            'employee_number_snapshot' => 'EMP-0001',
            'net_amount' => 3000,
            'previously_paid_amount' => 0,
            'requested_amount' => 3000,
            'payment_method' => 'cash',
            'data_fingerprint' => str_repeat('b', 64),
            'idempotency_key' => 'conflict-item-key-1',
            'status' => FinancialApprovalItemStatus::PENDING,
        ]);

        $successTitle = __('finance.payroll_records.sheet.save_success_title', [
            'op' => __('finance.payroll_records.sheet.op_payroll'),
        ]);

        // 1. Save-and-switch must warn with employee name, close modal, stay on 2026-12, and not bypass on retry.
        $saveAndSwitch
            ->call('saveAndChangeSheetContext')
            ->assertSet('payrollMonth', '2026-12')
            ->assertSet('pendingSheetView', null)
            ->assertSet('totalBasicAmount', 3000.0)
            ->assertDispatched('close-modal', id: 'payroll-sheet-unsaved')
            ->assertNotified(__('finance.payroll_records.sheet.draft_conflict'))
            ->assertNotNotified($successTitle)
            ->assertSet("sheetDraftEdits.{$id}.current.amount", '3600.00')
            ->assertSet("sheetDraftEdits.{$id}.conflicted", true)
            ->call('saveAndChangeSheetContext')
            ->assertSet('payrollMonth', '2026-12');

        // 2. Direct draft save must also warn instead of falsely succeeding.
        $directDraft
            ->call('savePayrollDraft')
            ->assertSet('totalBasicAmount', 3000.0)
            ->assertNotified(__('finance.payroll_records.sheet.draft_conflict'))
            ->assertNotNotified($successTitle)
            ->assertSet("sheetDraftEdits.{$id}.current.amount", '3700.00')
            ->assertSet("sheetDraftEdits.{$id}.conflicted", true)
            ->call('savePayrollDraft')
            ->assertSet("sheetDraftEdits.{$id}.current.amount", '3700.00')
            ->call('discardConflictedSheetEdit', $id)
            ->assertSet('sheetDraftEdits', []);

        // 3. Treasury preview must abort and not open the preview modal on stale protected edits.
        $preview
            ->call('previewPayrollTreasury')
            ->assertSet('treasuryPreviewFingerprint', null)
            ->assertSet('treasuryPreviewRows', [])
            ->assertNotDispatched('open-modal', id: 'payroll-treasury-preview')
            ->assertNotified(__('finance.payroll_records.sheet.draft_conflict'));
    }

    public function test_disappeared_edited_employee_reconciles_when_filters_clear_without_deadlocking_sheet(): void
    {
        $this->actingAs($this->superAdmin);
        $secondUser = User::factory()->create([
            'name' => 'Visible Survivor',
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);
        $secondEmployee = Employee::create([
            'user_id' => $secondUser->id,
            'company_id' => $this->company->id,
            'basic_salary' => 3000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        $firstId = $this->employee->id;
        $secondId = $secondEmployee->id;

        $component = Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-12')
            ->call('updateRowBasicSalary', $firstId, 3600)
            ->call('updateRowBasicSalary', $secondId, 4100)
            ->set('searchQuery', 'Visible Survivor')
            ->assertCount('employeeRows', 1);

        // First employee disappears from active scope while hidden by search.
        $this->employee->update(['status' => 'inactive']);

        // Clearing search must reconcile the missing employee with a conflict notice instead of deadlocking save.
        $component
            ->set('searchQuery', '')
            ->assertNotified(__('finance.payroll_records.sheet.draft_conflict'))
            ->assertSet('totalBasicAmount', 4100.0)
            ->assertSet("sheetDraftEdits.{$firstId}.conflicted", true)
            ->assertSet("sheetDraftEdits.{$firstId}.current.amount", '3600.00')
            ->call('discardConflictedSheetEdit', $firstId)
            ->assertSet("sheetDraftEdits.{$secondId}.current.amount", '4100.00')
            ->call('savePayrollDraft')
            ->assertNotNotified(__('finance.payroll_records.sheet.hidden_draft_edits'));

        $this->assertTrue(DB::table('payroll_records')
            ->whereDate('payroll_month', '2026-12-01')
            ->where('employee_id', $secondId)
            ->where('basic_salary', 4100)
            ->exists());
        $this->assertFalse(DB::table('payroll_records')
            ->whereDate('payroll_month', '2026-12-01')
            ->where('employee_id', $firstId)
            ->exists());
    }

    public function test_zero_net_record_is_never_counted_as_paid(): void
    {
        $this->actingAs($this->superAdmin);

        $this->employee->update(['basic_salary' => 0]);

        $record = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-12-01',
            'record_date' => '2026-12-01',
            'basic_salary' => 0,
            'net_amount' => 0,
            'paid_amount' => 0,
            'remaining_amount' => 0,
            'payment_status' => PaymentStatus::UNPAID,
        ]);

        PayrollRecordFinancialService::activate($record);
        $record->refresh();

        $this->assertSame(PaymentStatus::UNPAID, $record->payment_status);

        $sheet = PayrollSheetService::buildSheetData([
            'filterMode' => 'single_company',
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'payroll',
            'nationalityScope' => 'saudi',
            'payrollMonth' => '2026-12',
        ]);

        $this->assertSame(0, $sheet['counts']['paid']);
        $this->assertSame(1, $sheet['counts']['unpaid']);
        $this->assertFalse($sheet['rows'][0]['is_paid']);
    }

    public function test_active_approval_request_tracks_under_approval_and_blocks_edit_and_delete(): void
    {
        $this->actingAs($this->superAdmin);

        $record = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-12-01',
            'record_date' => '2026-12-01',
            'basic_salary' => 3600,
            'net_amount' => 3600,
            'paid_amount' => 0,
            'remaining_amount' => 3600,
            'payment_status' => PaymentStatus::UNPAID,
        ]);
        PayrollRecordFinancialService::activate($record);

        $request = FinancialApprovalRequest::create([
            'request_number' => 'FAR-TEST-0001',
            'source_type' => 'payroll',
            'status' => FinancialApprovalStatus::PENDING_TREASURY,
            'version' => 1,
            'payroll_month' => '2026-12',
            'total_amount' => 3600,
            'employees_count' => 1,
            'submitted_by' => $this->superAdmin->id,
            'submitted_at' => now(),
        ]);

        FinancialApprovalRequestItem::create([
            'request_id' => $request->id,
            'version' => 1,
            'payroll_record_id' => $record->id,
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'payroll_month' => '2026-12',
            'employee_name_snapshot' => 'Test Employee',
            'employee_number_snapshot' => 'EMP-0001',
            'net_amount' => 3600,
            'previously_paid_amount' => 0,
            'requested_amount' => 3600,
            'payment_method' => 'cash',
            'data_fingerprint' => str_repeat('a', 64),
            'idempotency_key' => 'test-item-key-1',
            'status' => FinancialApprovalItemStatus::PENDING,
        ]);

        $record->refresh();
        $this->assertTrue($record->hasActiveApprovalRequest());

        $sheet = PayrollSheetService::buildSheetData([
            'filterMode' => 'single_company',
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'payroll',
            'nationalityScope' => 'saudi',
            'payrollMonth' => '2026-12',
        ]);

        $this->assertSame(3600.0, $sheet['totals']['totalUnderApprovalAmount']);
        $this->assertSame(0.0, $sheet['totals']['totalPaidAmount']);
        $this->assertSame(3600.0, $sheet['totals']['totalPendingAmount']);
        $this->assertSame(0.0, $sheet['rows'][0]['available_for_action']);
        $this->assertTrue($sheet['rows'][0]['is_protected']);

        // Updating protected row salary in Livewire must be ignored.
        Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('loadSheet')
            ->call('updateRowBasicSalary', $this->employee->id, 5000)
            ->assertSet('totalNetAmount', 3600.0);

        // Direct model update on protected financial columns must throw ValidationException via Observer.
        try {
            $record->update(['basic_salary' => 5000]);
            $this->fail('Expected ValidationException on direct update of record with active approval request.');
        } catch (ValidationException) {
            $this->assertSame(3600.0, (float) $record->fresh()->basic_salary);
        }

        // Row under active approval must not remain checked or selectable.
        $this->assertFalse($sheet['rows'][0]['can_select_for_action']);
        $this->assertFalse($sheet['checkedEmployees'][$this->employee->id]);

        // Deleting protected record must throw ValidationException.
        $this->expectException(ValidationException::class);
        PayrollSheetService::deleteEmployeeRecord($this->employee->id, 'payroll', '2026-12', $record->id);
    }

    public function test_reserved_deduction_matches_selected_amount_and_allows_zero_cash_settlement_from_sheet(): void
    {
        $this->actingAs($this->superAdmin);

        $payroll = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-12-01',
            'record_date' => '2026-12-01',
            'basic_salary' => 3000,
            'net_amount' => 3000,
            'paid_amount' => 0,
            'remaining_amount' => 3000,
            'payment_status' => PaymentStatus::UNPAID,
        ]);
        PayrollRecordFinancialService::activate($payroll);

        $collection = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-12-01',
            'record_date' => '2026-12-01',
            'net_amount' => 500,
        ]);
        PayrollRecordFinancialService::activate($collection);

        // Partial reserved deduction (500 of 3000): selected amount must be 2500 (not 3000).
        PayrollRecordFinancialService::reserveCollectionDeduction($collection, $payroll, 500, 'ded-part-1', $this->superAdmin);

        Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('loadSheet')
            ->call('toggleEmployeeCheck', $this->employee->id)
            ->assertSet('selectedForActionCount', 1)
            ->assertSet('selectedForActionAmount', 2500.0);

        // Full reserved deduction (another 2500 = 3000 total): available_for_action is 0, but still selectable for zero-cash settlement!
        $collection2 = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-11-01',
            'record_date' => '2026-12-01',
            'net_amount' => 2500,
        ]);
        PayrollRecordFinancialService::activate($collection2);
        PayrollRecordFinancialService::reserveCollectionDeduction($collection2, $payroll->refresh(), 2500, 'ded-part-2', $this->superAdmin);

        $sheet = PayrollSheetService::buildSheetData([
            'filterMode' => 'single_company',
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'payroll',
            'nationalityScope' => 'saudi',
            'payrollMonth' => '2026-12',
        ]);

        $this->assertSame(0.0, $sheet['rows'][0]['available_for_action']);
        $this->assertSame(3000.0, $sheet['rows'][0]['reserved_deduction_amount']);
        $this->assertTrue($sheet['rows'][0]['can_select_for_action']);

        Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('loadSheet')
            ->call('toggleEmployeeCheck', $this->employee->id)
            ->assertSet('selectedForActionCount', 1)
            ->assertSet('selectedForActionAmount', 0.0)
            ->call('savePayrollSheet')
            ->assertSet('checkedEmployees.'.$this->employee->id, false);

        $this->assertSame(PaymentStatus::PAID, $payroll->refresh()->payment_status);
        $this->assertSame(PaymentStatus::PAID, $collection->refresh()->payment_status);
        $this->assertSame(PaymentStatus::PAID, $collection2->refresh()->payment_status);
    }

    public function test_employee_transfer_between_companies_enforces_target_company_authorization(): void
    {
        $companyB = Company::create([
            'trade_name' => 'Batch A Co B',
            'legal_name' => 'Batch A Co B LLC',
            'status' => 'active',
        ]);

        // Existing record in Company A for the same month.
        PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-12-01',
            'record_date' => '2026-12-01',
            'basic_salary' => 3000,
            'net_amount' => 3000,
            'paid_amount' => 0,
            'remaining_amount' => 3000,
            'payment_status' => PaymentStatus::UNPAID,
        ]);

        // Transfer employee to Company B.
        $this->employee->update(['company_id' => $companyB->id]);

        // Owner authorized ONLY for Company A (not Company B).
        $ownerA = User::factory()->create([
            'user_type' => 'owner',
            'status' => 'active',
        ]);
        Owner::create([
            'user_id' => $ownerA->id,
            'company_id' => $this->company->id,
        ]);
        $ownerA->givePermissionTo(['view_any_payroll_record', 'create_payroll_record', 'update_payroll_record']);

        $this->actingAs($ownerA);
        $result = PayrollSheetService::saveSheetDetailed(
            employeeRows: [[
                'employee_id' => $this->employee->id,
                'company_id' => $companyB->id,
                'basic_salary' => 3500,
                'additional_amount' => 0,
                'deduction_amount' => 0,
                'net_amount' => 3500,
            ]],
            checkedEmployees: [],
            notes: [],
            operationType: 'payroll',
            payrollMonth: '2026-12',
        );

        $this->assertSame(0, $result['saved_count']);
        $this->assertNotEmpty($result['save_failed']);
        $this->assertFalse(DB::table('payroll_records')
            ->whereDate('payroll_month', '2026-12-01')
            ->where('company_id', $companyB->id)
            ->where('employee_id', $this->employee->id)
            ->exists());
    }

    public function test_view_only_user_cannot_create_or_delete_and_mismatched_record_id_is_rejected(): void
    {
        $viewer = User::factory()->create([
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $viewer->id,
            'company_id' => $this->company->id,
            'basic_salary' => 2000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $viewer->givePermissionTo('view_any_payroll_record');

        $record = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-12-01',
            'record_date' => '2026-12-01',
            'basic_salary' => 3000,
            'net_amount' => 3000,
            'paid_amount' => 0,
            'remaining_amount' => 3000,
            'payment_status' => PaymentStatus::UNPAID,
        ]);

        $this->actingAs($viewer);

        Livewire::test(ListPayrollRecords::class)
            ->set('payrollMonth', '2026-11')
            ->assertDontSeeHtml('wire:click="savePayrollDraft"')
            ->assertDontSeeHtml('wire:click="saveAndChangeSheetContext"')
            ->call('savePayrollDraft')
            ->assertNotified(__('financial.errors.unauthorized_submit_request'));

        // View-only user cannot delete via service.
        try {
            PayrollSheetService::deleteEmployeeRecord($this->employee->id, 'payroll', '2026-12', $record->id);
            $this->fail('Expected AuthorizationException for view-only user deleting payroll record.');
        } catch (AuthorizationException) {
            $this->assertDatabaseHas('payroll_records', ['id' => $record->id]);
        }

        // View-only user cannot create a new record via findOrCreateEmployeeRecord.
        try {
            PayrollSheetService::findOrCreateEmployeeRecord($this->employee->id, 'payroll', '2026-11');
            $this->fail('Expected AuthorizationException for view-only user creating payroll record.');
        } catch (AuthorizationException) {
            $this->assertFalse(DB::table('payroll_records')
                ->whereDate('payroll_month', '2026-11-01')
                ->where('employee_id', $this->employee->id)
                ->exists());
        }

        // Even as super admin, passing a mismatched month with an existing recordId must not delete it and must return false.
        $this->actingAs($this->superAdmin);
        $deleted = PayrollSheetService::deleteEmployeeRecord($this->employee->id, 'payroll', '2026-11', $record->id);
        $this->assertFalse($deleted);
        $this->assertDatabaseHas('payroll_records', ['id' => $record->id]);

        // Livewire deleteRecord on a non-matching record must not mark employee deleted or report success.
        Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-11')
            ->call('loadSheet')
            ->call('deleteRecord', $this->employee->id, $record->id)
            ->assertSet('deletedEmployeeIds', [])
            ->assertNotified(__('finance.payroll_records.sheet.record_not_found_for_delete'));
    }
}
