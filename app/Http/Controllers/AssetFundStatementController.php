<?php

namespace App\Http\Controllers;

use App\Enums\AssetFundVoucherType;
use App\Models\AssetFund;
use App\Models\AssetFundVoucher;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\Funds\AssetFundStatementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class AssetFundStatementController extends Controller
{
    /**
     * Generate and stream the Asset Fund Statement as a PDF.
     */
    public function pdf(Request $request)
    {
        $fundId = $request->query('fund_id');
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');
        $filterType = $request->query('filter_type', 'all');
        $companyFilter = $request->query('company_filter');
        $contractorFilter = $request->query('contractor_filter');

        $companyFilter = is_string($companyFilter) && trim($companyFilter) !== '' ? trim($companyFilter) : null;
        $contractorFilter = $companyFilter === null && is_string($contractorFilter) && trim($contractorFilter) !== ''
            ? trim($contractorFilter)
            : null;

        $fund = AssetFund::findOrFail($fundId);

        $user = auth()->user();
        $auth = app(CompanyAuthorizationService::class);
        $hasPermission = $user !== null && (
            $user->isSuperAdmin()
            || $auth->hasExplicitPermission($user, 'view_asset_fund_statement')
            || $auth->hasExplicitPermission($user, 'view_any_asset_fund')
        );

        if (! ($hasPermission && $fund->isAccessibleBy($user))) {
            abort(403, __('asset_funds.statement.unauthorized'));
        }

        $baseQuery = fn () => AssetFundVoucher::with(['company', 'creator', 'linkedDepositVoucher'])
            ->where('asset_fund_id', $fund->id)
            ->when($dateFrom, fn ($q) => $q->whereDate('voucher_date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('voucher_date', '<=', $dateTo));

        $depositQuery = (clone $baseQuery())
            ->where(function ($q) {
                $q->where('type', 'deposit')
                    ->orWhere('type', AssetFundVoucherType::DEPOSIT->value);
            });
        AssetFundStatementService::applyPartyFilter($depositQuery, 'deposit', $companyFilter, $contractorFilter);
        $depositVouchers = $depositQuery->get();

        $withdrawalQuery = (clone $baseQuery())
            ->where(function ($q) {
                $q->where('type', 'withdrawal')
                    ->orWhere('type', AssetFundVoucherType::WITHDRAWAL->value);
            });
        AssetFundStatementService::applyPartyFilter($withdrawalQuery, 'withdrawal', $companyFilter, $contractorFilter);
        $withdrawalVouchers = $withdrawalQuery->get();

        // Selected columns/cards; missing parameters fall back to every available column.
        $depositColumns = AssetFundStatementService::sanitizeColumns(
            $request->query('deposit_cols'),
            array_keys(AssetFundStatementService::depositColumns()),
        );

        $withdrawalColumns = AssetFundStatementService::sanitizeColumns(
            $request->query('withdrawal_cols'),
            array_keys(AssetFundStatementService::withdrawalColumns()),
        );

        $depositVouchers = AssetFundStatementService::sortVouchers(
            $depositVouchers, 'deposit',
            AssetFundStatementService::resolveSort('deposit', $request->query('deposit_sort'), $depositColumns),
        );
        $withdrawalVouchers = AssetFundStatementService::sortVouchers(
            $withdrawalVouchers, 'withdrawal',
            AssetFundStatementService::resolveSort('withdrawal', $request->query('withdrawal_sort'), $withdrawalColumns),
        );

        $vouchers = match ($filterType) {
            'deposit' => $depositVouchers,
            'withdrawal' => $withdrawalVouchers,
            default => $depositVouchers->concat($withdrawalVouchers)->sortBy('voucher_date')->values(),
        };

        $depositsSummary = AssetFundStatementService::depositsSummary($depositVouchers);
        $withdrawalsSummary = AssetFundStatementService::withdrawalsSummary($withdrawalVouchers);
        $summary = AssetFundStatementService::summary($depositVouchers, $withdrawalVouchers);

        $cards = AssetFundStatementService::resolveActiveCards(
            $request->query('cards'),
            $filterType,
        );

        $mpdf = $this->buildPdf(
            fund: $fund,
            vouchers: $vouchers,
            depositVouchers: $depositVouchers,
            withdrawalVouchers: $withdrawalVouchers,
            depositsSummary: $depositsSummary,
            withdrawalsSummary: $withdrawalsSummary,
            summary: $summary,
            depositColumns: $depositColumns,
            withdrawalColumns: $withdrawalColumns,
            cards: $cards,
            filters: [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'filter_type' => $filterType,
                'preset' => $request->query('preset', 'all'),
                'party_filter' => AssetFundStatementService::resolvePartyFilterLabel(
                    $fund->id,
                    $companyFilter,
                    $contractorFilter,
                ),
            ]
        );

        $filename = 'asset-fund-statement-'.$fund->fund_number.'.pdf';

        return response($mpdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    private function buildPdf(
        AssetFund $fund,
        $vouchers,
        $depositVouchers,
        $withdrawalVouchers,
        array $depositsSummary,
        array $withdrawalsSummary,
        array $summary,
        array $depositColumns,
        array $withdrawalColumns,
        array $cards,
        array $filters
    ): Mpdf {
        $defaultConfig = (new ConfigVariables)->getDefaults();
        $defaultFonts = (new FontVariables)->getDefaults();

        $tempDir = storage_path('app/mpdf');
        File::ensureDirectoryExists($tempDir);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'tempDir' => $tempDir,
            'margin_top' => 10,
            'margin_bottom' => 10,
            'margin_left' => 8,
            'margin_right' => 8,
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'autoArabic' => true,
            'baseScript' => 1,
            'biDirectional' => true,
            'fontDir' => array_merge($defaultConfig['fontDir'], [storage_path('fonts')]),
            'fontdata' => $defaultFonts['fontdata'],
        ]);

        $mpdf->SetDirectionality('rtl');
        $mpdf->autoScriptToLang = true;
        $mpdf->autoLangToFont = true;

        $html = view('pdf.asset-fund-statement', compact(
            'fund',
            'vouchers',
            'depositVouchers',
            'withdrawalVouchers',
            'depositsSummary',
            'withdrawalsSummary',
            'summary',
            'depositColumns',
            'withdrawalColumns',
            'cards',
            'filters'
        ))->render();

        $html = preg_replace('/^\xEF\xBB\xBF/', '', $html);

        $mpdf->WriteHTML($html);

        return $mpdf;
    }
}
