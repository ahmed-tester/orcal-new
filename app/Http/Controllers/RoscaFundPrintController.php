<?php

namespace App\Http\Controllers;

use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Services\Financial\Funds\FundPdfRenderer;
use App\Services\Financial\Funds\RoscaFundStatementService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class RoscaFundPrintController extends Controller
{
    public function statementPdf(Request $request): Response
    {
        abort_unless(RoscaFundStatementService::canAccessStatement(auth()->user()), 403, __('funds.print.unauthorized'));

        $fundId = $request->query('fund_id');
        abort_unless(is_numeric($fundId) && (int) $fundId > 0, 404);
        $fund = RoscaFund::findOrFail((int) $fundId);

        $memberId = $request->query('member_id');
        if ($memberId !== null && $memberId !== '') {
            $member = RoscaFundStatementService::resolveMemberForFund($fund->id, $memberId);
            abort_unless($member !== null, 404);
        }

        $range = RoscaFundStatementService::normalizeDateRange(
            $request->query('date_from'),
            $request->query('date_to'),
        );
        abort_if($range['error'] !== null, 422, $range['error']);

        $filterType = (string) $request->query('filter_type', 'all');
        abort_unless(array_key_exists($filterType, RoscaFundStatementService::filterTypes()), 422);

        $cards = RoscaFundStatementService::sanitizeSelection(
            $request->query('cards'),
            array_keys(RoscaFundStatementService::summaryCards()),
            $request->has('cards'),
        );
        $membersCols = RoscaFundStatementService::sanitizeSelection(
            $request->query('members_cols'),
            array_keys(RoscaFundStatementService::membersColumns()),
            $request->has('members_cols'),
        );
        $paymentsCols = RoscaFundStatementService::sanitizeSelection(
            $request->query('payments_cols'),
            array_keys(RoscaFundStatementService::paymentsColumns()),
            $request->has('payments_cols'),
        );

        $sections = [
            'members' => in_array($filterType, ['all', 'members'], true) && $membersCols !== [],
            'payments' => in_array($filterType, ['all', 'payments'], true) && $paymentsCols !== [],
        ];

        $queryFilters = [
            'member_id' => $memberId,
            'date_from' => $range['date_from'],
            'date_to' => $range['date_to'],
            'filter_type' => $filterType,
            'payment_status' => $request->query('payment_status'),
            'payout_status' => $request->query('payout_status'),
            'sections' => $sections,
            'sorts' => [
                'members' => RoscaFundStatementService::resolveSort('members', $request->query('members_sort'), $membersCols),
                'payments' => RoscaFundStatementService::resolveSort('payments', $request->query('payments_sort'), $paymentsCols),
            ],
        ];

        $estimatedRows = RoscaFundStatementService::countExportRows($fund, $queryFilters, $sections);
        if ($estimatedRows > RoscaFundStatementService::MAX_EXPORT_ROWS) {
            abort(422, __('funds.print.export_limit_exceeded', [
                'count' => $estimatedRows,
                'max' => RoscaFundStatementService::MAX_EXPORT_ROWS,
            ]));
        }

        $data = RoscaFundStatementService::buildStatement($fund, $queryFilters);

        $download = $request->boolean('download');
        $filename = 'rosca-fund-statement-'.$fund->fund_number.'.pdf';

        return FundPdfRenderer::render('pdf.rosca-funds.statement', [
            'data' => $data,
            'cards' => $cards,
            'membersCols' => $membersCols,
            'paymentsCols' => $paymentsCols,
            'preset' => (string) $request->query('preset', 'all'),
        ], $filename, $download);
    }

    public function membersPdf(Request $request, RoscaFund $fund): Response
    {
        $user = auth()->user();
        abort_unless(
            $user !== null && (
                RoscaFundStatementService::canAccessStatement($user)
                || Gate::forUser($user)->allows('viewAny', RoscaFundMember::class)
            ),
            403,
            __('funds.print.unauthorized'),
        );

        $memberId = $request->query('member_id');
        if ($memberId !== null && $memberId !== '') {
            $member = RoscaFundStatementService::resolveMemberForFund($fund->id, $memberId);
            abort_unless($member !== null, 404);
        }

        $columns = RoscaFundStatementService::sanitizeSelection(
            $request->query('members_cols'),
            array_keys(RoscaFundStatementService::membersColumns()),
            $request->has('members_cols'),
        );
        if ($columns === []) {
            $columns = array_keys(RoscaFundStatementService::membersColumns());
        }

        $sections = ['members' => true, 'payments' => false];
        $queryFilters = [
            'member_id' => $memberId,
            'payout_status' => $request->query('payout_status'),
            'filter_type' => 'members',
            'sections' => $sections,
            'sorts' => [
                'members' => RoscaFundStatementService::resolveSort('members', $request->query('members_sort'), $columns),
            ],
        ];

        $estimatedRows = RoscaFundStatementService::countExportRows($fund, $queryFilters, $sections);
        if ($estimatedRows > RoscaFundStatementService::MAX_EXPORT_ROWS) {
            abort(422, __('funds.print.export_limit_exceeded', [
                'count' => $estimatedRows,
                'max' => RoscaFundStatementService::MAX_EXPORT_ROWS,
            ]));
        }

        $data = RoscaFundStatementService::buildStatement($fund, $queryFilters);

        $download = $request->boolean('download');
        $filename = 'rosca-fund-members-'.$fund->fund_number.'.pdf';

        return FundPdfRenderer::render('pdf.rosca-funds.members', [
            'data' => $data,
            'columns' => $columns,
        ], $filename, $download);
    }

    public function vouchersPdf(Request $request, RoscaFund $fund): Response
    {
        $user = auth()->user();
        abort_unless(
            $user !== null && (
                RoscaFundStatementService::canAccessStatement($user)
                || Gate::forUser($user)->allows('viewAny', RoscaFundPayment::class)
            ),
            403,
            __('funds.print.unauthorized'),
        );

        $memberId = $request->query('member_id');
        if ($memberId !== null && $memberId !== '') {
            $member = RoscaFundStatementService::resolveMemberForFund($fund->id, $memberId);
            abort_unless($member !== null, 404);
        }

        $voucherId = $request->query('voucher_id');
        if ($voucherId !== null && $voucherId !== '') {
            abort_unless(is_numeric($voucherId) && (int) $voucherId > 0, 422);
            $voucherId = (int) $voucherId;
            $belongs = RoscaFundPayment::where('rosca_fund_id', $fund->id)->whereKey($voucherId)->exists();
            abort_unless($belongs, 404);
        } else {
            $voucherId = null;
        }

        $range = RoscaFundStatementService::normalizeDateRange(
            $request->query('date_from'),
            $request->query('date_to'),
        );
        abort_if($range['error'] !== null, 422, $range['error']);

        $sections = ['members' => false, 'payments' => true];
        $queryFilters = [
            'member_id' => $memberId,
            'date_from' => $range['date_from'],
            'date_to' => $range['date_to'],
            'payment_status' => $request->query('payment_status'),
            'sections' => $sections,
        ];

        if ($voucherId === null) {
            $estimatedRows = RoscaFundStatementService::countExportRows($fund, $queryFilters, $sections);
            if ($estimatedRows > RoscaFundStatementService::MAX_EXPORT_ROWS) {
                abort(422, __('funds.print.export_limit_exceeded', [
                    'count' => $estimatedRows,
                    'max' => RoscaFundStatementService::MAX_EXPORT_ROWS,
                ]));
            }
        }

        $data = RoscaFundStatementService::buildStatement($fund, $queryFilters);

        if ($voucherId !== null) {
            $data['payments'] = $data['payments']->where('id', $voucherId)->values();
        }

        $download = $request->boolean('download');
        $filename = 'rosca-fund-vouchers-'.$fund->fund_number.($voucherId ? '-'.$voucherId : '').'.pdf';

        return FundPdfRenderer::render('pdf.rosca-funds.vouchers', [
            'data' => $data,
            'voucherId' => $voucherId,
        ], $filename, $download);
    }
}
