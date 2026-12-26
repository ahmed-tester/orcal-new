<?php

namespace App\Http\Controllers;

use App\Models\LoanFund;
use App\Models\LoanFundLoan;
use App\Models\LoanFundLoanPayment;
use App\Models\LoanFundMember;
use App\Models\LoanFundMemberPayment;
use App\Services\Financial\Funds\FundPdfRenderer;
use App\Services\Financial\Funds\LoanFundStatementService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class LoanFundPrintController extends Controller
{
    public function statementPdf(Request $request): Response
    {
        abort_unless(LoanFundStatementService::canAccessStatement(auth()->user()), 403, __('funds.print.unauthorized'));

        $fundId = $request->query('fund_id');
        abort_unless(is_numeric($fundId) && (int) $fundId > 0, 404);
        $fund = LoanFund::findOrFail((int) $fundId);

        $memberId = $request->query('member_id');
        if ($memberId !== null && $memberId !== '') {
            $member = LoanFundStatementService::resolveMemberForFund($fund->id, $memberId);
            abort_unless($member !== null, 404);
        }

        $range = LoanFundStatementService::normalizeDateRange(
            $request->query('date_from'),
            $request->query('date_to'),
        );
        abort_if($range['error'] !== null, 422, $range['error']);

        $filterType = (string) $request->query('filter_type', 'all');
        abort_unless(array_key_exists($filterType, LoanFundStatementService::filterTypes()), 422);

        $cards = LoanFundStatementService::sanitizeSelection(
            $request->query('cards'),
            array_keys(LoanFundStatementService::summaryCards()),
            $request->has('cards'),
        );
        $membersCols = LoanFundStatementService::sanitizeSelection(
            $request->query('members_cols'),
            array_keys(LoanFundStatementService::membersColumns()),
            $request->has('members_cols'),
        );
        $subsCols = LoanFundStatementService::sanitizeSelection(
            $request->query('subs_cols'),
            array_keys(LoanFundStatementService::subscriptionsColumns()),
            $request->has('subs_cols'),
        );
        $loansCols = LoanFundStatementService::sanitizeSelection(
            $request->query('loans_cols'),
            array_keys(LoanFundStatementService::loansColumns()),
            $request->has('loans_cols'),
        );
        $loanPaysCols = LoanFundStatementService::sanitizeSelection(
            $request->query('loan_pays_cols'),
            array_keys(LoanFundStatementService::loanPaymentsColumns()),
            $request->has('loan_pays_cols'),
        );
        $overdueCols = LoanFundStatementService::sanitizeSelection(
            $request->query('overdue_cols'),
            array_keys(LoanFundStatementService::overdueColumns()),
            $request->has('overdue_cols'),
        );

        $sections = [
            'members' => in_array($filterType, ['all', 'members'], true) && $membersCols !== [],
            'subscriptions' => in_array($filterType, ['all', 'subscriptions'], true) && $subsCols !== [],
            'loans' => in_array($filterType, ['all', 'loans'], true) && $loansCols !== [],
            'loan_payments' => in_array($filterType, ['all', 'loan_payments'], true) && $loanPaysCols !== [],
            'overdue' => in_array($filterType, ['all', 'overdue'], true) && $overdueCols !== [],
        ];

        $queryFilters = [
            'member_id' => $memberId,
            'date_from' => $range['date_from'],
            'date_to' => $range['date_to'],
            'filter_type' => $filterType,
            'payment_status' => $request->query('payment_status'),
            'loan_status' => $request->query('loan_status'),
            'closure_status' => $request->query('closure_status'),
            'sections' => $sections,
            'sorts' => [
                'members' => LoanFundStatementService::resolveSort('members', $request->query('members_sort'), $membersCols),
                'subscriptions' => LoanFundStatementService::resolveSort('subscriptions', $request->query('subs_sort'), $subsCols),
                'loans' => LoanFundStatementService::resolveSort('loans', $request->query('loans_sort'), $loansCols),
                'loan_payments' => LoanFundStatementService::resolveSort('loan_payments', $request->query('loan_pays_sort'), $loanPaysCols),
                'overdue' => LoanFundStatementService::resolveSort('overdue', $request->query('overdue_sort'), $overdueCols),
            ],
        ];

        // Pre-load SQL row count check before hydrating rows
        $estimatedRows = LoanFundStatementService::countExportRows($fund, $queryFilters, $sections);
        if ($estimatedRows > LoanFundStatementService::MAX_EXPORT_ROWS) {
            abort(422, __('funds.print.export_limit_exceeded', [
                'count' => $estimatedRows,
                'max' => LoanFundStatementService::MAX_EXPORT_ROWS,
            ]));
        }

        $data = LoanFundStatementService::buildStatement($fund, $queryFilters);

        $totalRows = $data['members']->count()
            + $data['subscriptions']->count()
            + $data['loans']->count()
            + $data['loan_payments']->count()
            + $data['overdue']->count();

        if ($totalRows > LoanFundStatementService::MAX_EXPORT_ROWS) {
            abort(422, __('funds.print.export_limit_exceeded', [
                'count' => $totalRows,
                'max' => LoanFundStatementService::MAX_EXPORT_ROWS,
            ]));
        }

        $download = $request->boolean('download');
        $filename = 'loan-fund-statement-'.$fund->fund_number.'.pdf';

        return FundPdfRenderer::render('pdf.loan-funds.statement', [
            'data' => $data,
            'cards' => $cards,
            'membersCols' => $membersCols,
            'subsCols' => $subsCols,
            'loansCols' => $loansCols,
            'loanPaysCols' => $loanPaysCols,
            'overdueCols' => $overdueCols,
            'preset' => (string) $request->query('preset', 'all'),
        ], $filename, $download);
    }

    public function membersPdf(Request $request, LoanFund $fund): Response
    {
        $user = auth()->user();
        $hasStatementAccess = LoanFundStatementService::canAccessStatement($user);
        $hasMemberAccess = $user !== null && Gate::forUser($user)->allows('viewAny', LoanFundMember::class);

        abort_unless($hasStatementAccess || $hasMemberAccess, 403, __('funds.print.unauthorized'));

        $memberId = $request->query('member_id');
        if ($memberId !== null && $memberId !== '') {
            $member = LoanFundStatementService::resolveMemberForFund($fund->id, $memberId);
            abort_unless($member !== null, 404);
        }

        $range = LoanFundStatementService::normalizeDateRange(
            $request->query('date_from'),
            $request->query('date_to'),
        );
        abort_if($range['error'] !== null, 422, $range['error']);

        // Restrict columns to non-loan data when the user lacks full statement permission
        $allowedCols = $hasStatementAccess
            ? array_keys(LoanFundStatementService::membersColumns())
            : LoanFundStatementService::memberBasicColumnKeys();

        $columns = LoanFundStatementService::sanitizeSelection(
            $request->query('members_cols'),
            $allowedCols,
            $request->has('members_cols'),
        );
        if ($columns === []) {
            $columns = $allowedCols;
        }

        $sections = [
            'members' => true,
            'subscriptions' => false,
            'loans' => false,
            'loan_payments' => false,
            'overdue' => false,
        ];

        $queryFilters = [
            'member_id' => $memberId,
            'date_from' => $range['date_from'],
            'date_to' => $range['date_to'],
            'filter_type' => 'members',
            'include_loan_metrics' => $hasStatementAccess,
            'sections' => $sections,
            'sorts' => [
                'members' => LoanFundStatementService::resolveSort('members', $request->query('members_sort'), $columns),
            ],
        ];

        $estimatedRows = LoanFundStatementService::countExportRows($fund, $queryFilters, $sections);
        if ($estimatedRows > LoanFundStatementService::MAX_EXPORT_ROWS) {
            abort(422, __('funds.print.export_limit_exceeded', [
                'count' => $estimatedRows,
                'max' => LoanFundStatementService::MAX_EXPORT_ROWS,
            ]));
        }

        $data = LoanFundStatementService::buildStatement($fund, $queryFilters);

        $download = $request->boolean('download');
        $filename = 'loan-fund-members-'.$fund->fund_number.'.pdf';

        return FundPdfRenderer::render('pdf.loan-funds.members', [
            'data' => $data,
            'columns' => $columns,
        ], $filename, $download);
    }

    public function vouchersPdf(Request $request, LoanFund $fund): Response
    {
        $user = auth()->user();
        abort_unless($user !== null, 403, __('funds.print.unauthorized'));

        $type = (string) $request->query('type', 'all');
        $allowedTypes = ['subscriptions', 'loans', 'loan_payments', 'all'];
        abort_unless(in_array($type, $allowedTypes, true), 422);

        $hasStatementAccess = LoanFundStatementService::canAccessStatement($user);

        if ($type === 'all') {
            abort_unless($hasStatementAccess, 403, __('funds.print.unauthorized'));
        } elseif ($type === 'subscriptions') {
            abort_unless($hasStatementAccess || Gate::forUser($user)->allows('viewAny', LoanFundMemberPayment::class), 403, __('funds.print.unauthorized'));
        } elseif ($type === 'loans') {
            abort_unless($hasStatementAccess || Gate::forUser($user)->allows('viewAny', LoanFundLoan::class), 403, __('funds.print.unauthorized'));
        } elseif ($type === 'loan_payments') {
            abort_unless($hasStatementAccess || Gate::forUser($user)->allows('viewAny', LoanFundLoanPayment::class), 403, __('funds.print.unauthorized'));
        }

        $memberId = $request->query('member_id');
        if ($memberId !== null && $memberId !== '') {
            $member = LoanFundStatementService::resolveMemberForFund($fund->id, $memberId);
            abort_unless($member !== null, 404);
        }

        $voucherId = $request->query('voucher_id');
        if ($voucherId !== null && $voucherId !== '') {
            abort_unless(is_numeric($voucherId) && (int) $voucherId > 0 && $type !== 'all', 422);
            $voucherId = (int) $voucherId;
            $belongs = match ($type) {
                'subscriptions' => LoanFundMemberPayment::where('loan_fund_id', $fund->id)->whereKey($voucherId)->exists(),
                'loans' => LoanFundLoan::where('loan_fund_id', $fund->id)->whereKey($voucherId)->exists(),
                'loan_payments' => LoanFundLoanPayment::whereHas('loan', fn ($q) => $q->where('loan_fund_id', $fund->id))->whereKey($voucherId)->exists(),
                default => false,
            };
            abort_unless($belongs, 404);
        } else {
            $voucherId = null;
        }

        $range = LoanFundStatementService::normalizeDateRange(
            $request->query('date_from'),
            $request->query('date_to'),
        );
        abort_if($range['error'] !== null, 422, $range['error']);

        $sections = [
            'members' => false,
            'subscriptions' => in_array($type, ['all', 'subscriptions'], true),
            'loans' => in_array($type, ['all', 'loans'], true),
            'loan_payments' => in_array($type, ['all', 'loan_payments'], true),
            'overdue' => false,
        ];

        $queryFilters = [
            'member_id' => $memberId,
            'date_from' => $range['date_from'],
            'date_to' => $range['date_to'],
            'payment_status' => $request->query('payment_status'),
            'loan_status' => $request->query('loan_status'),
            'closure_status' => $request->query('closure_status'),
            'sections' => $sections,
        ];

        if ($voucherId === null) {
            $estimatedRows = LoanFundStatementService::countExportRows($fund, $queryFilters, $sections);
            if ($estimatedRows > LoanFundStatementService::MAX_EXPORT_ROWS) {
                abort(422, __('funds.print.export_limit_exceeded', [
                    'count' => $estimatedRows,
                    'max' => LoanFundStatementService::MAX_EXPORT_ROWS,
                ]));
            }
        }

        $data = LoanFundStatementService::buildStatement($fund, $queryFilters);

        if ($voucherId !== null) {
            if ($type === 'subscriptions') {
                $data['subscriptions'] = $data['subscriptions']->where('id', $voucherId)->values();
            } elseif ($type === 'loans') {
                $data['loans'] = $data['loans']->where('id', $voucherId)->values();
            } elseif ($type === 'loan_payments') {
                $data['loan_payments'] = $data['loan_payments']->where('id', $voucherId)->values();
            }
        }

        $download = $request->boolean('download');
        $filename = 'loan-fund-vouchers-'.$type.'-'.$fund->fund_number.($voucherId ? '-'.$voucherId : '').'.pdf';

        return FundPdfRenderer::render('pdf.loan-funds.vouchers', [
            'data' => $data,
            'type' => $type,
            'voucherId' => $voucherId,
        ], $filename, $download);
    }
}
