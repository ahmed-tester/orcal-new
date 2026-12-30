<?php

namespace Tests\Feature;

use App\Enums\Payroll\PayrollRowUpdateStatus;
use App\Filament\Components\PayrollSheetNotification;
use App\Filament\Resources\PayrollRecords\Pages\ListPayrollRecords;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\Payroll\Sheet\PayrollSheetAccessService;
use App\Services\Payroll\Sheet\PayrollSheetAmount;
use App\Services\Payroll\Sheet\PayrollSheetCalculations;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollSheetBatch1RefactorTest extends TestCase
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
            'trade_name' => 'Batch1 Refactor Co',
            'legal_name' => 'Batch1 Refactor Co LLC',
            'status' => 'active',
        ]);

        $this->superAdmin = User::factory()->create([
            'user_type' => 'super_admin',
            'status' => 'active',
        ]);

        $empUser = User::factory()->create([
            'user_type' => 'saudi_employee',
            'status' => 'active',
            'name' => 'Employee One',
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
            'submit_financial_request',
            'record_service_receipt',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_selection_drops_ineligible_and_missing_rows_without_losing_reserved_deductions(): void
    {
        $rows = [];
        foreach (range(1, 4) as $id) {
            $rows[] = PayrollSheetCalculations::applyRowAmount(['employee_id' => $id], $id * 100, 'payroll');
        }

        $checked = [];
        foreach ([1, 2, 1, 2] as $id) {
            $checked = PayrollSheetCalculations::toggleEmployeeCheck($rows, $checked, $id);
        }

        $checked = PayrollSheetCalculations::toggleCheckAll($rows, $checked, true);
        $this->assertSame(1000.0, PayrollSheetCalculations::calculateSelection($rows, $checked)->selectedForActionAmount);
        $rows = PayrollSheetCalculations::updateRowAmount($rows, 1, 0, 'payroll')['rows'];
        $selection = PayrollSheetCalculations::calculateSelection($rows, $checked + [99 => true]);
        $this->assertFalse($selection->checkedEmployees[1]);
        $this->assertArrayNotHasKey(99, $selection->checkedEmployees);
        $rows = PayrollSheetCalculations::updateRowAmount($rows, 1, 100, 'payroll')['rows'];
        $selection = PayrollSheetCalculations::calculateSelection($rows, $selection->checkedEmployees);
        $this->assertSame(3, $selection->selectedForActionCount);
        $this->assertSame(900.0, $selection->selectedForActionAmount);

        $this->assertTrue(PayrollSheetCalculations::canSelect('payroll', 0, 50, false, true, false));
        $this->assertFalse(PayrollSheetCalculations::canSelect('payroll', 0, 50, true, true, false));
        $this->assertFalse(PayrollSheetCalculations::canSelect('collection', 50, 0, false, true, false));
        $this->assertTrue(PayrollSheetCalculations::canSelect('collection', 50, 0, false, true, true));
    }

    public function test_invalid_amounts_preserve_rows_and_empty_bulk_changes_warn(): void
    {
        $rows = [['employee_id' => 1, 'basic_salary' => 100]];
        foreach (['', 'bad', [], null, -1, INF, NAN, '1e999'] as $input) {
            $result = PayrollSheetCalculations::updateRowAmount($rows, 1, $input, 'payroll');
            $this->assertSame(PayrollRowUpdateStatus::INVALID, $result['status']);
            $this->assertSame($rows, $result['rows']);
        }

        foreach (['payroll', 'collection'] as $type) {
            foreach ([0, 3] as $protected) {
                $payload = PayrollSheetNotification::buildBulkAmountPayload($type, 500, 0, $protected, 0);
                $this->assertSame('warning', $payload['level']);
                $this->assertSame(__('finance.payroll_records.sheet.bulk_none_updated'), $payload['title']);
            }
        }
    }

    public function test_calculations_apply_row_bulk_totals_and_selection_without_faking_paid(): void
    {
        $rows = [
            [
                'employee_id' => 10,
                'basic_salary' => 3000.0,
                'additional_amount' => 200.0,
                'deduction_amount' => 100.0,
                'net_amount' => 3100.0,
                'original_paid_amount' => 500.0,
                'paid_amount' => 500.0,
                'remaining_amount' => 2600.0,
                'under_approval_amount' => 100.0,
                'reserved_deduction_amount' => 500.0,
                'available_for_action' => 2000.0,
                'can_select_for_action' => true,
                'is_protected' => false,
            ],
            [
                'employee_id' => 20,
                'basic_salary' => 2000.0,
                'additional_amount' => 0.0,
                'deduction_amount' => 0.0,
                'net_amount' => 2000.0,
                'original_paid_amount' => 0.0,
                'paid_amount' => 0.0,
                'remaining_amount' => 2000.0,
                'under_approval_amount' => 0.0,
                'reserved_deduction_amount' => 0.0,
                'available_for_action' => 2000.0,
                'can_select_for_action' => true,
                'is_protected' => true,
            ],
            [
                'employee_id' => 30,
                'basic_salary' => 1500.0,
                'additional_amount' => 0.0,
                'deduction_amount' => 0.0,
                'net_amount' => 1500.0,
                'original_paid_amount' => 0.0,
                'paid_amount' => 0.0,
                'remaining_amount' => 1500.0,
                'under_approval_amount' => 0.0,
                'reserved_deduction_amount' => 0.0,
                'available_for_action' => 1500.0,
                'can_select_for_action' => true,
                'is_protected' => false,
            ],
        ];

        $bulk = PayrollSheetCalculations::applyBulkAmount($rows, PayrollSheetAmount::parse(4000.0), 'payroll', [30]);
        $this->assertSame(1, $bulk->updatedCount);
        $this->assertSame(1, $bulk->skippedProtectedCount);
        $this->assertSame(1, $bulk->skippedConflictCount);
        $this->assertSame(4100.0, $bulk->rows[0]['net_amount']);
        $this->assertSame(500.0, $bulk->rows[0]['paid_amount']);
        $this->assertSame(3600.0, $bulk->rows[0]['remaining_amount']);
        $this->assertSame(3000.0, $bulk->rows[0]['available_for_action']);
        $this->assertSame(2000.0, $bulk->rows[1]['net_amount']);
        $this->assertSame(1500.0, $bulk->rows[2]['net_amount']);

        $protectedUpdate = PayrollSheetCalculations::updateRowAmount($bulk->rows, 20, 5000, 'payroll', [30]);
        $this->assertSame(PayrollRowUpdateStatus::PROTECTED_ROW, $protectedUpdate['status']);

        $conflictedUpdate = PayrollSheetCalculations::updateRowAmount($bulk->rows, 30, 5000, 'payroll', [30]);
        $this->assertSame(PayrollRowUpdateStatus::CONFLICTED, $conflictedUpdate['status']);

        $checked = PayrollSheetCalculations::toggleCheckAll($bulk->rows, [], true, [30]);
        $this->assertTrue($checked[10]);
        $this->assertTrue($checked[20]);
        $this->assertFalse($checked[30]);

        $selection = PayrollSheetCalculations::calculateSelection($bulk->rows, [10 => true, 30 => true], [30]);
        $this->assertArrayNotHasKey(30, $selection->checkedEmployees);
        $this->assertSame(1, $selection->selectedForActionCount);
        $this->assertSame(3000.0, $selection->selectedForActionAmount);

        $totals = PayrollSheetCalculations::calculateTotals($bulk->rows);
        $this->assertSame(7500.0, $totals['totalBasicAmount']);
        $this->assertSame(7600.0, $totals['totalNetAmount']);
        $this->assertSame(500.0, $totals['totalPaidAmount']);
        $this->assertSame(7100.0, $totals['totalPendingAmount']);
        $this->assertSame(100.0, $totals['totalUnderApprovalAmount']);

        $collectionRow = PayrollSheetCalculations::applyRowAmount($rows[0], 750.0, 'collection');
        $this->assertSame(0.0, $collectionRow['basic_salary']);
        $this->assertSame(0.0, $collectionRow['additional_amount']);
        $this->assertSame(0.0, $collectionRow['deduction_amount']);
        $this->assertSame(750.0, $collectionRow['net_amount']);
        $this->assertSame(250.0, $collectionRow['remaining_amount']);
    }

    public function test_notifications_build_summary_bulk_and_skipped_body_in_both_locales(): void
    {
        app()->setLocale('ar');

        $skippedA = [
            ['employee_id' => 2, 'name' => 'B', 'employee_number' => 'E2', 'message' => 'Missing hours'],
            ['employee_id' => 1, 'name' => 'A', 'employee_number' => 'E1', 'message' => 'Missing hours'],
        ];
        $skippedB = array_reverse($skippedA);

        $this->assertNull(PayrollSheetNotification::skippedEmployeesFingerprint([]));
        $this->assertSame(
            PayrollSheetNotification::skippedEmployeesFingerprint($skippedA),
            PayrollSheetNotification::skippedEmployeesFingerprint($skippedB),
        );

        $arBody = (string) PayrollSheetNotification::buildSkippedEmployeesBody($skippedA);
        $this->assertStringContainsString('A (E1)، B (E2)', $arBody);

        app()->setLocale('en');
        $enBody = (string) PayrollSheetNotification::buildSkippedEmployeesBody($skippedA);
        $this->assertStringContainsString('A (E1), B (E2)', $enBody);

        $summary = PayrollSheetNotification::buildPayrollSummary([
            'saved_count' => 2,
            'executed' => [['employee_id' => 1]],
            'already_executed' => [],
            'pending' => [['employee_id' => 2]],
            'failed' => [['employee_id' => 3, 'reason' => 'Insufficient treasury']],
            'save_failed' => [],
            'approval_request' => (object) ['request_number' => 'APR-001'],
        ], 'payroll', '2026-12');

        $this->assertTrue($summary['hasFailures']);
        $this->assertStringContainsString('APR-001', $summary['body']);
        $this->assertStringContainsString('Insufficient treasury', $summary['body']);

        $bulkWarn = PayrollSheetNotification::buildBulkAmountPayload('payroll', 3500.0, 0, 0, 2);
        $this->assertSame('warning', $bulkWarn['level']);

        $bulkOk = PayrollSheetNotification::buildBulkAmountPayload('collection', 500.0, 3, 1, 0);
        $this->assertSame('success', $bulkOk['level']);
    }

    public function test_access_service_and_livewire_page_preserve_permissions_and_sheet_behavior(): void
    {
        $viewer = User::factory()->create([
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $viewer->id,
            'company_id' => $this->company->id,
            'basic_salary' => 2500,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $viewer->givePermissionTo('view_any_payroll_record');

        $this->assertFalse(PayrollSheetAccessService::canPersistSheet($viewer, 'payroll', 'draft'));
        $this->assertFalse(PayrollSheetAccessService::canPreviewTreasury($viewer, 'payroll'));
        $this->assertFalse(PayrollSheetAccessService::canExecuteCollection($viewer, 'collection'));
        $this->assertNull(PayrollSheetAccessService::currentCollectorDisplay($viewer, 'payroll'));

        $collectorDisplay = PayrollSheetAccessService::currentCollectorDisplay($viewer, 'collection');
        $this->assertNotNull($collectorDisplay);
        $this->assertTrue($collectorDisplay['linked']);

        $this->assertTrue(PayrollSheetAccessService::canPersistSheet($this->superAdmin, 'payroll', 'draft'));
        $this->assertTrue(PayrollSheetAccessService::canPreviewTreasury($this->superAdmin, 'payroll'));

        $this->actingAs($this->superAdmin);

        $component = Livewire::test(ListPayrollRecords::class)
            ->set('selectedCompanyId', $this->company->id)
            ->set('payrollMonth', '2026-12')
            ->call('loadSheet')
            ->call('toggleEmployeeCheck', $this->employee->id)
            ->call('updateRowBasicSalary', $this->employee->id, 3600)
            ->assertSet('totals.net', 6100.0)
            ->assertSet('totals.paid', 0.0)
            ->assertSet('selectedForActionCount', 1)
            ->assertSet('selectedForActionAmount', 3600.0)
            ->set('bulkBasicSalary', 4200)
            ->call('applyBulkBasicSalary')
            ->assertSet('totals.net', 8400.0)
            ->assertSet('selectedForActionAmount', 4200.0)
            ->assertDontSeeHtml('wire:model.live="dateFrom"')
            ->assertDontSeeHtml('wire:model.live="dateTo"')
            ->assertSeeHtml('wire:model.live="payrollMonth"')
            ->call('updateRowBasicSalary', $this->employee->id, 0)
            ->assertSet('checkedEmployees.'.$this->employee->id, false)
            ->call('updateRowBasicSalary', $this->employee->id, 500)
            ->assertSet('selectedForActionCount', 0)
            ->call('previewPayrollTreasury')
            ->assertNotDispatched('open-modal', id: 'payroll-treasury-preview')
            ->call('updateRowBasicSalary', $this->employee->id, 'invalid')
            ->assertSet('totals.net', 4700.0);

        $this->assertFalse(property_exists(ListPayrollRecords::class, 'dateFrom'));
        $this->assertFalse(property_exists(ListPayrollRecords::class, 'dateTo'));
        $this->assertFalse(property_exists(ListPayrollRecords::class, 'paginatedRows'));
        $this->assertFalse(property_exists(ListPayrollRecords::class, 'totalSheetPages'));
        $this->assertSame(2, $component->get('totals')->employees);
        $this->assertCount(2, $component->get('paginatedRows'));
        $this->assertSame(1, $component->get('totalSheetPages'));

        $component->set('sheetPerPage', 1);
        $this->assertSame(2, $component->get('totalSheetPages'));
        $this->assertCount(1, $component->get('paginatedRows'));
        $component->call('nextSheetPage');
        $this->assertSame(2, $component->get('sheetPage'));
        $this->assertCount(1, $component->get('paginatedRows'));

        foreach (['checkedEmployees', 'deletedEmployeeIds', 'sheetAttemptKey'] as $lockedProp) {
            try {
                $component->set($lockedProp, $lockedProp === 'sheetAttemptKey' ? 'tampered' : []);
                $this->fail("Expected locked property [{$lockedProp}] to reject client updates.");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
