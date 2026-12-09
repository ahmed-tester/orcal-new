<?php

namespace App\Http\Controllers;

use App\Models\Debt;
use App\Models\Invoice;
use App\Models\TreasuryTransaction;
use App\Models\Violation;
use App\Models\ViolationCategory;
use App\Models\ViolationRegulation;
use App\Models\ViolationTransaction;
use App\Models\ViolationType;
use App\Services\Printing\EmployeesStatementService;
use App\Services\Printing\ExportPdfService;
use App\Services\Printing\FinancialStatementsExportService;
use App\Services\Printing\ViolationsExportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ExportPdfController extends Controller
{
    public function __construct(
        protected ViolationsExportService $violationsExportService,
        protected FinancialStatementsExportService $financialStatementsExportService,
        protected EmployeesStatementService $employeesStatementService,
    ) {}

    /**
     * Export sections in Violations Department (Categories, Types, Violations, Regulations).
     */
    public function exportViolations(Request $request, string $section): Response
    {
        $modelClass = match ($section) {
            'categories' => ViolationCategory::class,
            'types' => ViolationType::class,
            'regulations' => ViolationRegulation::class,
            default => Violation::class,
        };
        Gate::authorize('viewAny', $modelClass);

        return $this->violationsExportService->exportSection($section, $request->query('company_id'));
    }

    /**
     * Export Statement for Violations Collection Box.
     */
    public function exportViolationStatement(Request $request): Response
    {
        Gate::authorize('viewAny', ViolationTransaction::class);

        return $this->financialStatementsExportService->exportViolationStatement($request);
    }

    /**
     * Print official voucher for a violation transaction.
     */
    public function printViolationVoucher(ViolationTransaction $transaction): Response
    {
        Gate::authorize('view', $transaction);
        $this->financialStatementsExportService->authorizeCompanyRecord($transaction->company_id);
        $transaction->load(['company', 'violation.type', 'violation.category', 'executor']);

        return ExportPdfService::exportVoucher($transaction);
    }

    /**
     * Export Statement for Treasury Transactions.
     */
    public function exportTreasuryStatement(Request $request): Response
    {
        Gate::authorize('viewAny', TreasuryTransaction::class);

        return $this->financialStatementsExportService->exportTreasuryStatement($request);
    }

    /**
     * Print official voucher for a treasury transaction.
     */
    public function printTreasuryVoucher(TreasuryTransaction $transaction): Response
    {
        Gate::authorize('view', $transaction);
        $this->financialStatementsExportService->authorizeCompanyRecord($transaction->company_id);
        $transaction->load(['company', 'paymentCollectionItem', 'executor.user']);

        return ExportPdfService::exportVoucher($transaction);
    }

    /**
     * Export Statement for General Debts.
     */
    public function exportDebtsStatement(Request $request): Response
    {
        Gate::authorize('viewAny', Debt::class);

        return $this->financialStatementsExportService->exportDebtsStatement($request);
    }

    /**
     * Print official voucher for a debt.
     */
    public function printDebtVoucher(Debt $debt): Response
    {
        Gate::authorize('view', $debt);
        $this->financialStatementsExportService->authorizeCompanyRecord($debt->company_id);

        return $this->financialStatementsExportService->printDebtVoucher($debt);
    }

    /**
     * Export Statement for Invoices & Service Vouchers.
     */
    public function exportInvoicesStatement(Request $request): Response
    {
        Gate::authorize('viewAny', Invoice::class);

        return $this->financialStatementsExportService->exportInvoicesStatement($request);
    }

    /**
     * Export / Print Statement for Employees and Owners.
     */
    public function exportEmployeesStatement(Request $request): Response
    {
        return $this->employeesStatementService->export($request);
    }
}
