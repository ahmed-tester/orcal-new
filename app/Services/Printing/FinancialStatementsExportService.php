<?php

namespace App\Services\Printing;

use App\Enums\TreasuryTransactionType;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Invoice;
use App\Models\TreasuryTransaction;
use App\Models\ViolationTransaction;
use App\Services\CompanyAccessScopeService;
use App\Services\CompanyFormService;
use App\Services\Financial\Receivables\DebtSummaryService;
use App\Services\HijriDateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class FinancialStatementsExportService
{
    /**
     * Export Violations Collection Box statement.
     */
    public function exportViolationStatement(Request $request): Response
    {
        $companyId = $request->query('company_id');
        $transType = (string) $request->query('transaction_type', 'all');
        $fromDate = $request->query('from_date');
        $toDate = $request->query('to_date');

        $query = ViolationTransaction::with(['company', 'violation.type', 'violation.category', 'executor']);
        $companyTitle = $this->applyCompanyFilter($query, $companyId, 'all_institutions', 'institution_fallback');

        $typeLabel = $this->applyTransactionTypeFilter($query, $transType, 'violations.statement');
        $dateRangeLabel = $this->applyDateRangeFilter($query, 'transaction_date', $fromDate, $toDate);

        $dash = __('exports.common.dash');
        $records = $query->orderBy('transaction_date', 'asc')->orderBy('id', 'asc')->get()->map(function ($t) use ($dash) {
            $violation = $t->violation;
            $desc = $t->description ?: ($violation
                ? __('exports.violations.statement.fine_payment_desc', ['number' => $violation->violation_number])
                : $dash);

            if ($violation && $violation->violator_name) {
                $desc .= __('exports.violations.statement.violator_suffix', ['name' => $violation->violator_name]);
            }

            return [
                'type' => $t->transaction_type?->value ?? $t->transaction_type,
                'voucher_number' => $t->voucher_number ?? ('VT-'.$t->id),
                'date' => $t->transaction_date ? $t->transaction_date->format('Y/m/d') : $dash,
                'hijri_date' => HijriDateService::toHijriNumeric($t->transaction_date),
                'company_name' => $t->company?->trade_name ?? $dash,
                'description' => $desc,
                'amount' => (float) $t->amount,
                'balance_after' => $t->balance_after,
            ];
        })->toArray();

        return ExportPdfService::exportStatement(
            title: __('exports.violations.statement.title'),
            records: $records,
            options: [
                'company_title' => $companyTitle,
                'type_label' => $typeLabel,
                'date_range_label' => $dateRangeLabel,
                'filename' => 'violation-box-statement-'.date('Ymd'),
            ]
        );
    }

    /**
     * Export Treasury Transactions statement.
     */
    public function exportTreasuryStatement(Request $request): Response
    {
        $companyId = $request->query('company_id');
        $transType = (string) $request->query('transaction_type', 'all');
        $fromDate = $request->query('from_date');
        $toDate = $request->query('to_date');

        $query = TreasuryTransaction::with(['company', 'paymentCollectionItem', 'executor.user']);
        $companyTitle = $this->applyCompanyFilter($query, $companyId, 'all_institutions', 'institution_fallback');

        $typeLabel = $this->applyTransactionTypeFilter($query, $transType, 'treasury.statement');
        $dateRangeLabel = $this->applyDateRangeFilter($query, 'transaction_date', $fromDate, $toDate);

        $dash = __('exports.common.dash');
        $records = $query->orderBy('transaction_date', 'asc')->orderBy('id', 'asc')->get()->map(function ($t) use ($dash) {
            $desc = $t->description ?: ($t->paymentCollectionItem?->sub_item ?? $dash);
            $desc = str_replace(
                ['Salary Payment', 'Salary Collection', 'salary_payment', 'salary_collection'],
                [
                    __('exports.treasury.statement.salary_payment'),
                    __('exports.treasury.statement.salary_collection'),
                    __('exports.treasury.statement.salary_payment'),
                    __('exports.treasury.statement.salary_collection'),
                ],
                $desc
            );

            if ($t->recipient_or_payer && ! str_contains($desc, $t->recipient_or_payer)) {
                $desc .= __('exports.treasury.statement.party_suffix', ['name' => $t->recipient_or_payer]);
            }

            return [
                'type' => $t->transaction_type instanceof TreasuryTransactionType ? $t->transaction_type->value : (string) $t->transaction_type,
                'voucher_number' => $t->voucher_number ?? $t->transaction_number,
                'date' => $t->transaction_date ? $t->transaction_date->format('Y/m/d') : $dash,
                'hijri_date' => HijriDateService::toHijriNumeric($t->transaction_date),
                'company_name' => $t->company?->trade_name ?? $dash,
                'description' => $desc,
                'amount' => (float) $t->amount,
                'balance_after' => $t->balance_after,
            ];
        })->toArray();

        return ExportPdfService::exportStatement(
            title: __('exports.treasury.statement.title'),
            records: $records,
            options: [
                'company_title' => $companyTitle,
                'type_label' => $typeLabel,
                'date_range_label' => $dateRangeLabel,
                'filename' => 'treasury-statement-'.date('Ymd'),
            ]
        );
    }

    /**
     * Export General Debts statement.
     */
    public function exportDebtsStatement(Request $request): Response
    {
        $companyId = $request->query('company_id');
        $debtorType = $request->query('debtor_type', 'all');
        $status = $request->query('status', 'all');
        $fromDate = $request->query('from_date');
        $toDate = $request->query('to_date');

        $query = DebtSummaryService::debts()->with(['company', 'employee.user', 'guarantor']);
        $companyTitle = $this->applyCompanyFilter($query, $companyId);

        if (! empty($debtorType) && $debtorType !== 'all') {
            $query->where('debtor_type', $debtorType);
        }

        if (! empty($status) && $status !== 'all') {
            $query->where('status', $status);
        }

        $this->applyDateRangeFilter($query, 'debt_date', $fromDate, $toDate);

        $debts = $query->orderBy('debt_date', 'desc')->orderBy('id', 'desc')->get();
        $rows = $this->mapDebtRows($debts);

        $currency = __('exports.common.currency_sar');

        return ExportPdfService::exportTableReport(
            title: __('exports.debts.statement.title'),
            headers: __('exports.debts.statement.headers'),
            rows: $rows,
            options: [
                'orientation' => 'L',
                'company_name' => $companyTitle,
                'subtitle' => __('exports.debts.statement.subtitle'),
                'totals' => [
                    __('exports.debts.statement.totals.count_label') => __('exports.debts.statement.totals.count_value', ['count' => count($rows)]),
                    __('exports.debts.statement.totals.principal_label') => number_format((float) $debts->sum('total_amount'), 2)." {$currency}",
                    __('exports.debts.statement.totals.paid_label') => number_format((float) $debts->sum('paid_amount'), 2)." {$currency}",
                    __('exports.debts.statement.totals.remaining_label') => number_format((float) $debts->sum('remaining_amount'), 2)." {$currency}",
                ],
                'filename' => 'debts-report-'.date('Ymd-His'),
            ]
        );
    }

    /**
     * Render official voucher PDF for a debt.
     */
    public function printDebtVoucher(Debt $debt): Response
    {
        $debt = DebtSummaryService::debts()->with(['company', 'employee.user', 'guarantor'])->findOrFail($debt->id);
        $dash = __('exports.common.dash');
        $currency = __('exports.common.currency_sar');

        $amount = (float) $debt->total_amount;
        $transDate = $debt->debt_date ?? now();

        $debtorName = $debt->debtor_type === 'external'
            ? ($debt->external_name ?? $dash)
            : ($debt->employee?->user?->name ?? __('exports.debts.voucher.employee_fallback'));

        $description = __('exports.debts.voucher.description_summary', [
            'total' => number_format($debt->total_amount, 2)." {$currency}",
            'paid' => number_format($debt->paid_amount, 2)." {$currency}",
            'remaining' => number_format($debt->remaining_amount, 2)." {$currency}",
        ]);

        if ($debt->guarantor) {
            $description .= __('exports.debts.voucher.guarantor_part', ['name' => $debt->guarantor->name]);
        }
        if ($debt->description) {
            $description .= __('exports.debts.voucher.notes_part', ['notes' => $debt->description]);
        }

        $html = view('exports.pdf-voucher', [
            'voucher_title' => __('exports.debts.voucher.title'),
            'voucher_number' => $debt->debt_number,
            'is_incoming' => false,
            'company_name' => $debt->company?->trade_name ?? __('exports.common.default_group_name'),
            'cr_number' => $debt->company?->commercial_registration_number ?? null,
            'department_label' => __('exports.debts.voucher.department_label'),
            'gregorian_date' => $transDate->format('Y/m/d'),
            'hijri_date' => HijriDateService::toHijri($transDate),
            'amount' => $amount,
            'amount_words' => TafqeetService::inArabic($amount),
            'party_name' => $debtorName.($debt->external_phone ? " ({$debt->external_phone})" : ''),
            'category_name' => $debt->debt_reason ?? __('exports.debts.voucher.category_fallback'),
            'description' => $description,
            'balance_after' => $debt->remaining_amount,
            'executed_by' => auth()->user()?->name ?? __('exports.common.admin'),
        ])->render();

        return ExportPdfService::renderHtml($html, 'debt-voucher-'.$debt->debt_number.'.pdf', false, ['margin_top' => 12, 'margin_bottom' => 12]);
    }

    /**
     * Export Invoices & Service Vouchers statement.
     */
    public function exportInvoicesStatement(Request $request): Response
    {
        $companyId = $request->query('company_id');
        $status = $request->query('payment_status');
        $fromDate = $request->query('from_date');
        $toDate = $request->query('to_date');

        $query = Invoice::with(['company', 'customer', 'employee.user', 'invoiceType']);
        $companyTitle = $this->applyCompanyFilter($query, $companyId);

        if (! empty($status) && $status !== 'all') {
            $query->where('payment_status', $status);
        }

        $this->applyDateRangeFilter($query, 'issue_date', $fromDate, $toDate);

        $invoices = $query->orderBy('issue_date', 'desc')->orderBy('id', 'desc')->get();
        $rows = $this->mapInvoiceRows($invoices);
        $currency = __('exports.common.currency_sar');

        return ExportPdfService::exportTableReport(
            title: __('exports.invoices.statement.title'),
            headers: __('exports.invoices.statement.headers'),
            rows: $rows,
            options: [
                'orientation' => 'L',
                'company_name' => $companyTitle,
                'subtitle' => __('exports.invoices.statement.subtitle'),
                'totals' => [
                    __('exports.invoices.statement.totals.count_label') => __('exports.invoices.statement.totals.count_value', ['count' => count($rows)]),
                    __('exports.invoices.statement.totals.total_label') => number_format((float) $invoices->sum('total_amount'), 2)." {$currency}",
                    __('exports.invoices.statement.totals.paid_label') => number_format((float) $invoices->sum('paid_amount'), 2)." {$currency}",
                    __('exports.invoices.statement.totals.remaining_label') => number_format((float) $invoices->sum('remaining_amount'), 2)." {$currency}",
                ],
                'filename' => 'invoices-report-'.date('Ymd-His'),
            ]
        );
    }

    /**
     * Authorize single-record access against the user's allowed companies.
     */
    public function authorizeCompanyRecord(mixed $companyId): void
    {
        $user = auth()->user();
        if ($user?->isSuperAdmin()) {
            return;
        }

        $authorizedCompanyIds = $user
            ? array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user))
            : [];

        if ($authorizedCompanyIds === []) {
            abort(403, __('exports.employees_statement.no_authorized_companies'));
        }

        if (! empty($companyId) && ! in_array((int) $companyId, $authorizedCompanyIds, true)) {
            abort(403, __('exports.employees_statement.unauthorized_company'));
        }
    }

    protected function applyCompanyFilter(
        Builder $query,
        mixed $companyId,
        string $allKey = 'all_companies',
        string $fallbackKey = 'company_fallback'
    ): string {
        $requestedCompanyId = ($companyId !== null && $companyId !== '' && $companyId !== 'all')
            ? (int) $companyId
            : null;

        $this->authorizeCompanyRecord($requestedCompanyId);

        $user = auth()->user();
        if (! $user?->isSuperAdmin()) {
            $authorizedCompanyIds = $user
                ? array_values(array_unique(array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user))))
                : [];

            $query->whereIn('company_id', $authorizedCompanyIds);
        }

        CompanyAccessScopeService::apply($query);

        if ($requestedCompanyId === null) {
            return __("exports.common.{$allKey}");
        }

        $query->where('company_id', $requestedCompanyId);
        $company = Company::find($requestedCompanyId);

        return $company?->trade_name ?? __("exports.common.{$fallbackKey}", ['id' => $requestedCompanyId]);
    }

    protected function applyTransactionTypeFilter(Builder $query, string $transType, string $langPrefix): string
    {
        if ($transType === 'incoming') {
            $query->where('transaction_type', 'incoming');

            return __("exports.{$langPrefix}.type_incoming");
        }

        if ($transType === 'outgoing') {
            $query->where('transaction_type', 'outgoing');

            return __("exports.{$langPrefix}.type_outgoing");
        }

        return __("exports.{$langPrefix}.type_all");
    }

    protected function applyDateRangeFilter(Builder $query, string $column, ?string $fromDate, ?string $toDate): ?string
    {
        if (! empty($fromDate) && ! empty($toDate)) {
            $query->whereBetween($column, [$fromDate, $toDate]);

            return __('exports.common.date_range', ['from' => $fromDate, 'to' => $toDate]);
        }

        if (! empty($fromDate)) {
            $query->where($column, '>=', $fromDate);

            return __('exports.common.from_date', ['from' => $fromDate]);
        }

        if (! empty($toDate)) {
            $query->where($column, '<=', $toDate);

            return __('exports.common.to_date', ['to' => $toDate]);
        }

        return null;
    }

    /**
     * @param  Collection<int, Debt>  $debts
     * @return array<int, array<int, mixed>>
     */
    protected function mapDebtRows($debts): array
    {
        $dash = __('exports.common.dash');
        $currency = __('exports.common.currency_sar');

        return $debts->map(function ($debt, $index) use ($dash, $currency) {
            $debtorName = $debt->debtor_type === 'external'
                ? ($debt->external_name ?? $dash)
                : ($debt->employee?->user?->name ?? __('exports.debts.statement.internal_employee'));

            if ($debt->debtor_type === 'external' && $debt->external_phone) {
                $debtorName .= '<br><small style="color:#64748b;">'.$debt->external_phone.'</small>';
            }

            $debtorTypeLabel = $debt->debtor_type === 'external'
                ? '<span style="color:#d97706; font-weight:bold;">'.__('exports.debts.statement.debtor_external').'</span>'
                : '<span style="color:#2563eb; font-weight:bold;">'.__('exports.debts.statement.debtor_internal').'</span>';

            $statusBadge = match ($debt->status) {
                'paid' => '<span style="color:#16a34a; font-weight:bold;">'.__('exports.debts.statement.statuses.paid').'</span>',
                'partial' => '<span style="color:#0284c7; font-weight:bold;">'.__('exports.debts.statement.statuses.partial').'</span>',
                'overdue' => '<span style="color:#dc2626; font-weight:bold;">'.__('exports.debts.statement.statuses.overdue').'</span>',
                default => '<span style="color:#ca8a04; font-weight:bold;">'.__('exports.debts.statement.statuses.pending').'</span>',
            };

            return [
                $index + 1,
                "<strong>{$debt->debt_number}</strong>",
                $debtorName,
                $debtorTypeLabel,
                $debt->company?->trade_name ?? $dash,
                $debt->guarantor?->name ?? $dash,
                $debt->debt_reason ?? $dash,
                number_format((float) $debt->total_amount, 2)." {$currency}",
                number_format((float) $debt->paid_amount, 2)." {$currency}",
                '<strong style="color:#dc2626;">'.number_format((float) $debt->remaining_amount, 2)." {$currency}</strong>",
                $debt->debt_date ? $debt->debt_date->format('Y/m/d') : $dash,
                $debt->due_date ? $debt->due_date->format('Y/m/d') : $dash,
                $statusBadge,
            ];
        })->toArray();
    }

    /**
     * @param  Collection<int, Invoice>  $invoices
     * @return array<int, array<int, mixed>>
     */
    protected function mapInvoiceRows($invoices): array
    {
        $dash = __('exports.common.dash');
        $currency = __('exports.common.currency_sar');

        return $invoices->map(function ($invoice, $index) use ($dash, $currency) {
            $client = $invoice->customer?->name;
            if (! $client && $invoice->employee) {
                $client = __('exports.invoices.statement.employee_prefix', [
                    'name' => $invoice->employee->user?->name ?? '#'.$invoice->employee->id,
                ]);
            }

            $status = $invoice->payment_status?->value ?? (string) $invoice->payment_status;
            $statusBadge = match ($status) {
                'paid' => '<span style="color:#16a34a; font-weight:bold;">'.__('exports.invoices.statement.statuses.paid').'</span>',
                'partially_paid', 'partial' => '<span style="color:#0284c7; font-weight:bold;">'.__('exports.invoices.statement.statuses.partial').'</span>',
                default => '<span style="color:#dc2626; font-weight:bold;">'.__('exports.invoices.statement.statuses.unpaid').'</span>',
            };

            return [
                $index + 1,
                "<strong>{$invoice->invoice_number}</strong>",
                $invoice->company?->trade_name ?? $dash,
                $client ?? $dash,
                $invoice->invoiceType?->name ?? __('exports.invoices.statement.general_services'),
                $invoice->issue_date ? $invoice->issue_date->format('Y/m/d') : $dash,
                number_format((float) $invoice->total_amount, 2)." {$currency}",
                number_format((float) $invoice->paid_amount, 2)." {$currency}",
                '<strong style="color:#dc2626;">'.number_format((float) $invoice->remaining_amount, 2)." {$currency}</strong>",
                $statusBadge,
            ];
        })->toArray();
    }
}
