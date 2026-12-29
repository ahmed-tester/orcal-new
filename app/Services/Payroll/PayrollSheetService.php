<?php

namespace App\Services\Payroll;

use App\Models\Payroll\PayrollRecord;
use App\Services\Payroll\Sheet\PayrollArchiveService;
use App\Services\Payroll\Sheet\PayrollEmployeeRecordService;
use App\Services\Payroll\Sheet\PayrollSheetBuilder;
use App\Services\Payroll\Sheet\PayrollSheetRowStateService;
use App\Services\Payroll\Sheet\PayrollSheetSaver;
use Illuminate\Database\Eloquent\Builder;

/**
 * Backward-compatible facade for the payroll / collection sheet.
 * The implementation lives in App\Services\Payroll\Sheet\*.
 */
class PayrollSheetService
{
    public static function savedRecordsInPeriod(array $filters, array $companyIds): Builder
    {
        return PayrollArchiveService::savedRecordsInPeriod($filters, $companyIds);
    }

    public static function selectSavedAmounts(Builder $query): Builder
    {
        return PayrollArchiveService::selectSavedAmounts($query);
    }

    /**
     * Build employee rows and summary metrics for the interactive payroll / collection sheet.
     */
    public static function buildSheetData(
        array $filters,
        array $deletedEmployeeIds = [],
        array $checkedEmployees = [],
        array $notes = []
    ): array {
        return PayrollSheetBuilder::buildSheetData($filters, $deletedEmployeeIds, $checkedEmployees, $notes);
    }

    public static function saveSheet(
        array $employeeRows,
        array $checkedEmployees,
        array $notes,
        string $operationType,
        string $payrollMonth,
        string $attemptKey = '',
        string $paymentMethod = 'cash',
        ?int $collectorEmployeeId = null,
    ): int {
        return PayrollSheetSaver::saveSheet(
            $employeeRows,
            $checkedEmployees,
            $notes,
            $operationType,
            $payrollMonth,
            $attemptKey,
            $paymentMethod,
            $collectorEmployeeId,
        );
    }

    public static function saveSheetDetailed(
        array $employeeRows,
        array $checkedEmployees,
        array $notes,
        string $operationType,
        string $payrollMonth,
        string $attemptKey = '',
        string $paymentMethod = 'cash',
        ?int $collectorEmployeeId = null,
        bool $previewOnly = false,
        ?string $expectedPreviewFingerprint = null,
        ?string $beneficiaryCategory = null,
        array $draftEdits = [],
        ?array $collectionChoices = null,
    ): array {
        return PayrollSheetSaver::saveSheetDetailed(
            $employeeRows,
            $checkedEmployees,
            $notes,
            $operationType,
            $payrollMonth,
            $attemptKey,
            $paymentMethod,
            $collectorEmployeeId,
            $previewOnly,
            $expectedPreviewFingerprint,
            $beneficiaryCategory,
            $draftEdits,
            collectionChoices: $collectionChoices,
        );
    }

    public static function applyEmployeeCheck(array &$rows, array $checkedEmployees, int $employeeId): array
    {
        return PayrollSheetRowStateService::applyEmployeeCheck($rows, $checkedEmployees, $employeeId);
    }

    public static function applyCheckAll(array &$rows, bool $checkState): array
    {
        return PayrollSheetRowStateService::applyCheckAll($rows, $checkState);
    }

    public static function findOrCreateEmployeeRecord(
        int $employeeId,
        string $operationType,
        string $payrollMonth,
        ?string $note = null,
        ?array $row = null,
        ?string $beneficiaryCategory = null,
    ): ?PayrollRecord {
        return PayrollEmployeeRecordService::findOrCreateEmployeeRecord($employeeId, $operationType, $payrollMonth, $note, $row, $beneficiaryCategory);
    }

    public static function deleteEmployeeRecord(
        int $employeeId,
        string $operationType,
        string $payrollMonth,
        ?int $recordId = null,
        ?array $row = null,
        ?string $beneficiaryCategory = null,
    ): bool {
        return PayrollEmployeeRecordService::deleteEmployeeRecord($employeeId, $operationType, $payrollMonth, $recordId, $row, $beneficiaryCategory);
    }

    public static function getAvailablePayrollYears(?int $companyId = null, ?array $companyIds = null): array
    {
        return PayrollArchiveService::getAvailablePayrollYears($companyId, $companyIds);
    }

    public static function getArchivedMonthsSummary(
        int $year,
        string $operationType = 'payroll',
        ?int $companyId = null,
        ?array $companyIds = null
    ): array {
        return PayrollArchiveService::getArchivedMonthsSummary($year, $operationType, $companyId, $companyIds);
    }

    /**
     * Map integer month (1..12) to the localized month name.
     */
    public static function getMonthName(int $month): string
    {
        return PayrollArchiveService::getMonthName($month);
    }
}
