<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\UserType;
use App\Filament\Resources\PayrollRecords\Pages\ListPayrollRecords;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\PayrollBeneficiaryCategoryService;
use App\Services\Payroll\PayrollSheetService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollSheetCollectionAndCategoriesBatchCTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Company $company;

    private Employee $saudiEmployee;

    private Employee $legacyEmployee;

    private Employee $ownerEmployee;

    private Employee $foreignEmployee;

    private Employee $conflictingForeignEmployee;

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
            'trade_name' => 'Batch C Co',
            'legal_name' => 'Batch C Co LLC',
            'status' => 'active',
        ]);

        $this->superAdmin = User::factory()->create([
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => 'active',
        ]);

        $this->saudiEmployee = $this->makeEmployee(UserType::SAUDI_EMPLOYEE, 4000, 'سعودي');
        $this->legacyEmployee = $this->makeEmployee(UserType::EMPLOYEE, 3200, null);
        $this->ownerEmployee = $this->makeEmployee(UserType::OWNER, 9000, 'سعودي');
        $this->foreignEmployee = $this->makeEmployee(UserType::FOREIGN_EMPLOYEE, 2500, 'مصري');
        // Conflicting data: explicit FOREIGN_EMPLOYEE user_type with Saudi nationality must resolve to foreign only.
        $this->conflictingForeignEmployee = $this->makeEmployee(UserType::FOREIGN_EMPLOYEE, 2200, 'سعودي');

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

    private function makeEmployee(UserType $userType, float $basicSalary, ?string $nationality): Employee
    {
        $user = User::factory()->create([
            'user_type' => $userType->value,
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'basic_salary' => $basicSalary,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        if ($nationality !== null) {
            EmployeeDetail::create([
                'employee_id' => $employee->id,
                'nationality' => $nationality,
            ]);
        }

        return $employee->fresh(['user', 'details']);
    }

    public function test_three_beneficiary_categories_are_mutually_exclusive_and_reject_invalid_scope(): void
    {
        $this->actingAs($this->superAdmin);

        $saudiIds = collect(PayrollSheetService::buildSheetData([
            'filterMode' => 'single_company',
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'payroll',
            'nationalityScope' => PayrollBeneficiaryCategoryService::CATEGORY_SAUDI,
            'payrollMonth' => '2026-12',
        ])['rows'])->pluck('employee_id')->sort()->values()->all();

        $ownerIds = collect(PayrollSheetService::buildSheetData([
            'filterMode' => 'single_company',
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'payroll',
            'nationalityScope' => PayrollBeneficiaryCategoryService::CATEGORY_OWNER,
            'payrollMonth' => '2026-12',
        ])['rows'])->pluck('employee_id')->sort()->values()->all();

        $foreignIds = collect(PayrollSheetService::buildSheetData([
            'filterMode' => 'single_company',
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'payroll',
            'nationalityScope' => PayrollBeneficiaryCategoryService::CATEGORY_FOREIGN,
            'payrollMonth' => '2026-12',
        ])['rows'])->pluck('employee_id')->sort()->values()->all();

        $this->assertSame(
            collect([$this->saudiEmployee->id, $this->legacyEmployee->id])->sort()->values()->all(),
            $saudiIds
        );
        $this->assertSame([$this->ownerEmployee->id], $ownerIds);
        $this->assertSame(
            collect([$this->foreignEmployee->id, $this->conflictingForeignEmployee->id])->sort()->values()->all(),
            $foreignIds
        );

        // Zero overlap across all 3 categories.
        $this->assertSame([], array_intersect($saudiIds, $ownerIds));
        $this->assertSame([], array_intersect($saudiIds, $foreignIds));
        $this->assertSame([], array_intersect($ownerIds, $foreignIds));

        // Global Employee::saudi() remains untouched (still includes owners).
        $this->assertTrue(Employee::query()->saudi()->whereKey($this->ownerEmployee->id)->exists());

        $this->expectException(ValidationException::class);
        PayrollSheetService::buildSheetData([
            'filterMode' => 'single_company',
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'payroll',
            'nationalityScope' => 'unknown_bucket',
            'payrollMonth' => '2026-12',
        ]);
    }

    public function test_collection_sheet_shows_eligible_employees_with_zero_default_and_persists_only_edited_rows(): void
    {
        $this->actingAs($this->superAdmin);

        $component = Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('setOperationType', 'collection')
            ->call('setNationalityScope', PayrollBeneficiaryCategoryService::CATEGORY_SAUDI);

        // Both Saudi employees appear with 0.00 default (never copying their 4000 / 3200 payroll salaries).
        $rows = $component->get('employeeRows');
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame(0.0, (float) $row['net_amount']);
            $this->assertSame(0.0, (float) $row['basic_salary']);
            $this->assertFalse((bool) $row['can_select_for_action']);
        }

        // Edit only the first employee's collection amount and leave the second untouched at 0.
        $component
            ->call('updateRowBasicSalary', $this->saudiEmployee->id, 750)
            ->set("notes.{$this->saudiEmployee->id}", 'تحصيل رسوم شهر ديسمبر')
            ->assertSet('totalNetAmount', 750.0)
            ->assertSet('totalPaidAmount', 0.0)
            ->assertSet('totalPendingAmount', 750.0)
            ->call('savePayrollDraft');

        // Only 1 record created; untouched 0-amount employee has no dummy record.
        $this->assertSame(1, PayrollRecord::where('operation_type', 'collection')->count());

        $saved = PayrollRecord::where('operation_type', 'collection')
            ->where('employee_id', $this->saudiEmployee->id)
            ->firstOrFail();

        $this->assertSame(750.0, (float) $saved->net_amount);
        $this->assertSame(0.0, (float) $saved->basic_salary);
        $this->assertSame(0.0, (float) $saved->overtime_amount);
        $this->assertSame(0.0, (float) $saved->absence_deduction);
        $this->assertSame(0.0, (float) $saved->paid_amount);
        $this->assertSame(PaymentStatus::UNPAID, $saved->payment_status);
        $this->assertSame('تحصيل رسوم شهر ديسمبر', $saved->notes);
        $this->assertSame(PayrollBeneficiaryCategoryService::CATEGORY_SAUDI, $saved->metadata['beneficiary_category'] ?? null);

        // Reloading displays the exact saved amount and note.
        $reloadedRows = collect($component->call('loadSheet')->get('employeeRows'))->keyBy('employee_id');
        $this->assertSame(750.0, (float) $reloadedRows[$this->saudiEmployee->id]['net_amount']);
        $this->assertTrue((bool) $reloadedRows[$this->saudiEmployee->id]['can_select_for_action']);
        $this->assertSame(0.0, (float) $reloadedRows[$this->legacyEmployee->id]['net_amount']);
    }

    public function test_bulk_collection_amount_and_executing_checked_collection_rows(): void
    {
        $superAdminEmployee = Employee::create([
            'user_id' => $this->superAdmin->id,
            'company_id' => $this->company->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        $this->actingAs($this->superAdmin);

        $component = Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('setOperationType', 'collection')
            ->call('setNationalityScope', PayrollBeneficiaryCategoryService::CATEGORY_FOREIGN)
            ->set('bulkBasicSalary', 500)
            ->call('applyBulkBasicSalary')
            ->assertSet('totalNetAmount', 1000.0)
            ->assertSet('totalPaidAmount', 0.0)
            ->call('savePayrollDraft')
            ->call('toggleEmployeeCheck', $this->foreignEmployee->id)
            ->assertSet('selectedForActionCount', 1)
            ->assertSet('selectedForActionAmount', 500.0)
            ->call('savePayrollSheet')
            ->assertDispatched('open-modal', id: 'collection-methods');

        $this->assertDatabaseCount('financial_receipts', 0);
        $component->call('confirmCollectionMethods', $component->get('collectionPreview.id'), [
            $this->foreignEmployee->id => 'cash',
        ]);

        $collectedRecord = PayrollRecord::where('operation_type', 'collection')
            ->where('employee_id', $this->foreignEmployee->id)
            ->firstOrFail();

        $uncollectedRecord = PayrollRecord::where('operation_type', 'collection')
            ->where('employee_id', $this->conflictingForeignEmployee->id)
            ->firstOrFail();

        // Checked employee was collected via FinancialReceipt under actor's own linked employee.
        $receipt = FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $collectedRecord->id)->firstOrFail();
        $this->assertSame($superAdminEmployee->id, (int) $receipt->collector_employee_id);
        $this->assertSame(0, FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $uncollectedRecord->id)->count());
        $this->assertSame(PaymentStatus::PAID, $collectedRecord->payment_status);
        $this->assertSame(500.0, (float) $collectedRecord->paid_amount);
        $this->assertSame(PaymentStatus::UNPAID, $uncollectedRecord->payment_status);
        $this->assertSame(0.0, (float) $uncollectedRecord->paid_amount);
        $this->assertSame(PayrollBeneficiaryCategoryService::CATEGORY_FOREIGN, $collectedRecord->metadata['beneficiary_category'] ?? null);
    }

    public function test_unprotected_conflicting_collection_row_cannot_be_edited_or_selected_until_discarded(): void
    {
        $this->actingAs($this->superAdmin);
        $id = $this->foreignEmployee->id;
        $component = Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('setOperationType', 'collection')
            ->call('setNationalityScope', PayrollBeneficiaryCategoryService::CATEGORY_FOREIGN)
            ->call('updateRowBasicSalary', $id, 500)
            ->call('savePayrollDraft')
            ->call('updateRowBasicSalary', $id, 700);

        $rows = PayrollSheetService::buildSheetData([
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'collection',
            'nationalityScope' => 'foreign',
            'payrollMonth' => '2026-12',
        ])['rows'];
        $row = collect($rows)->firstWhere('employee_id', $id);
        $row['net_amount'] = 600;
        $result = PayrollSheetService::saveSheetDetailed([$row], [], [], 'collection', '2026-12', beneficiaryCategory: 'foreign');
        $this->assertSame([], $result['save_failed']);

        $component->call('loadSheet')
            ->assertSet("sheetDraftEdits.{$id}.conflicted", true)
            ->assertSet("sheetDraftEdits.{$id}.current.amount", '700.00')
            ->call('updateRowBasicSalary', $id, 800)
            ->assertNotified(__('finance.payroll_records.sheet.row_conflict_warning'))
            ->call('toggleEmployeeCheck', $id)
            ->assertSet('selectedForActionCount', 0)
            ->set('bulkBasicSalary', 900)
            ->call('applyBulkBasicSalary')
            ->call('toggleCheckAll', true)
            ->assertSet('selectedForActionCount', 1)
            ->assertSet("sheetDraftEdits.{$id}.current.amount", '700.00');

        $currentRow = collect($component->get('employeeRows'))->firstWhere('employee_id', $id);
        $this->assertFalse((bool) $currentRow['is_protected']);
        $this->assertSame(600.0, (float) $currentRow['net_amount']);
        $this->assertArrayNotHasKey($id, $component->get('checkedEmployees'));

        $component->call('discardConflictedSheetEdit', $id)
            ->call('updateRowBasicSalary', $id, 800)
            ->call('toggleEmployeeCheck', $id)
            ->assertSet('selectedForActionCount', 2);
        $this->assertSame(800.0, (float) collect($component->get('employeeRows'))->firstWhere('employee_id', $id)['net_amount']);
        $this->assertSame(900.0, (float) collect($component->get('employeeRows'))->firstWhere('employee_id', $this->conflictingForeignEmployee->id)['net_amount']);
    }

    public function test_blank_collection_note_does_not_create_zero_entitlement_or_draft_conflict(): void
    {
        $this->actingAs($this->superAdmin);
        $id = $this->foreignEmployee->id;
        Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('setOperationType', 'collection')
            ->call('setNationalityScope', PayrollBeneficiaryCategoryService::CATEGORY_FOREIGN)
            ->set('notes.'.$id, "  \t  ")
            ->call('savePayrollDraft')
            ->assertSet('sheetDraftEdits', [])
            ->assertNotNotified(__('finance.payroll_records.sheet.draft_conflict'));
        $this->assertFalse(DB::table('payroll_records')
            ->whereDate('payroll_month', '2026-12-01')
            ->where('employee_id', $id)
            ->where('operation_type', 'collection')
            ->exists());
    }

    public function test_collection_conflicting_edit_never_executes_against_old_remaining_amount(): void
    {
        Employee::create([
            'user_id' => $this->superAdmin->id,
            'company_id' => $this->company->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $this->actingAs($this->superAdmin);
        $id = $this->foreignEmployee->id;
        $component = Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('setOperationType', 'collection')
            ->call('setNationalityScope', PayrollBeneficiaryCategoryService::CATEGORY_FOREIGN)
            ->call('updateRowBasicSalary', $id, 500)
            ->call('savePayrollDraft')
            ->assertSet('sheetDraftEdits', [])
            ->call('updateRowBasicSalary', $id, 700)
            ->call('toggleEmployeeCheck', $id);

        $record = PayrollRecord::query()->where('employee_id', $id)->where('operation_type', 'collection')->firstOrFail();
        FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $record->id, [
            'request_key' => 'collection-conflict-partial',
            'amount' => 100,
            'payment_method' => 'cash',
        ]);

        $component->call('savePayrollSheet')
            ->assertDispatched('open-modal', id: 'collection-methods')
            ->call('confirmCollectionMethods', $component->get('collectionPreview.id'), [$id => 'cash'])
            ->assertSet("sheetDraftEdits.{$id}.current.amount", '700.00')
            ->assertSet("sheetDraftEdits.{$id}.conflicted", true)
            ->call('savePayrollSheet');

        $this->assertSame(1, FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $record->id)->count());
        $this->assertSame(500.0, (float) $record->refresh()->net_amount);
        $component->call('discardConflictedSheetEdit', $id)->assertSet('sheetDraftEdits', []);
    }

    public function test_stale_sheet_row_cannot_be_saved_after_employee_company_or_category_changes(): void
    {
        $this->actingAs($this->superAdmin);
        $rows = PayrollSheetService::buildSheetData([
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'collection',
            'nationalityScope' => 'saudi',
            'payrollMonth' => '2026-12',
        ])['rows'];
        $row = collect($rows)->firstWhere('employee_id', $this->saudiEmployee->id);
        $row['net_amount'] = 500;
        $otherCompany = Company::create(['trade_name' => 'Other Co', 'legal_name' => 'Other Company', 'status' => 'active']);

        $this->saudiEmployee->update(['company_id' => $otherCompany->id]);
        $result = PayrollSheetService::saveSheetDetailed([$row], [], [], 'collection', '2026-12', beneficiaryCategory: 'saudi');
        $this->assertSame(0, $result['saved_count']);
        $this->assertCount(1, $result['save_failed']);

        $this->saudiEmployee->update(['company_id' => $this->company->id]);
        User::query()->whereKey($this->saudiEmployee->user_id)->update(['user_type' => UserType::FOREIGN_EMPLOYEE->value]);
        $result = PayrollSheetService::saveSheetDetailed([$row], [], [], 'collection', '2026-12', beneficiaryCategory: 'saudi');
        $this->assertSame(0, $result['saved_count']);
        $this->assertCount(1, $result['save_failed']);
        $this->assertDatabaseMissing('payroll_records', ['employee_id' => $this->saudiEmployee->id, 'operation_type' => 'collection']);

        $this->expectException(ValidationException::class);
        PayrollSheetService::findOrCreateEmployeeRecord($this->saudiEmployee->id, 'collection', '2026-12', row: $row, beneficiaryCategory: 'saudi');
    }

    public function test_existing_collection_components_and_historical_category_are_not_rewritten_by_sheet_save(): void
    {
        $this->actingAs($this->superAdmin);
        $record = PayrollSheetService::findOrCreateEmployeeRecord($this->saudiEmployee->id, 'collection', '2026-12');
        $this->assertSame('saudi', $record->metadata['beneficiary_category']);

        // Simulate a historical record created before collections were net-only.
        $record->forceFill(['basic_salary' => 80, 'additional_amount' => 20, 'net_amount' => 100, 'remaining_amount' => 100])->saveQuietly();
        User::query()->whereKey($this->saudiEmployee->user_id)->update(['user_type' => UserType::FOREIGN_EMPLOYEE->value]);
        $rows = PayrollSheetService::buildSheetData([
            'selectedCompanyId' => $this->company->id,
            'operationType' => 'collection',
            'nationalityScope' => 'foreign',
            'payrollMonth' => '2026-12',
        ])['rows'];
        $row = collect($rows)->firstWhere('employee_id', $this->saudiEmployee->id);
        $row['net_amount'] = 150;
        $result = PayrollSheetService::saveSheetDetailed([$row], [], [], 'collection', '2026-12', beneficiaryCategory: 'foreign');
        $this->assertSame([], $result['save_failed']);
        $record->refresh();
        $this->assertSame(80.0, (float) $record->basic_salary);
        $this->assertSame(20.0, (float) $record->additional_amount);
        $this->assertSame(150.0, (float) $record->net_amount);
        $this->assertSame('saudi', $record->metadata['beneficiary_category']);
    }
}
