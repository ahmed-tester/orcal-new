<?php

namespace App\Services\Printing;

use App\Models\Violation;
use App\Models\ViolationCategory;
use App\Models\ViolationRegulation;
use App\Models\ViolationType;
use App\Services\CompanyAccessScopeService;
use App\Services\CompanyFormService;
use App\Services\HijriDateService;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class ViolationsExportService
{
    /**
     * Export a Violations module section report as PDF.
     */
    public function exportSection(string $section, mixed $companyId = null): Response
    {
        return match ($section) {
            'categories' => $this->exportCategories(),
            'types' => $this->exportTypes(),
            'regulations' => $this->exportRegulations(),
            default => $this->exportViolationsLog($companyId),
        };
    }

    protected function exportCategories(): Response
    {
        $dash = __('exports.common.dash');
        $categories = ViolationCategory::withCount('types')->orderBy('name')->get();

        $rows = $categories->map(fn ($category, $index) => [
            $index + 1,
            "<strong>{$category->name}</strong>",
            $category->category_code ?? $dash,
            $category->description ?? $dash,
            '<span class="badge badge-info">'.__('exports.violations.categories.types_count_badge', ['count' => $category->types_count]).'</span>',
        ])->toArray();

        return ExportPdfService::exportTableReport(
            title: __('exports.violations.categories.title'),
            headers: __('exports.violations.categories.headers'),
            rows: $rows,
            options: [
                'filename' => 'violation-categories-'.date('Ymd'),
                'totals' => [
                    __('exports.violations.categories.total_label') => __('exports.violations.categories.total_value', ['count' => count($rows)]),
                ],
            ]
        );
    }

    protected function exportTypes(): Response
    {
        $dash = __('exports.common.dash');
        $currency = __('exports.common.currency_sar');
        $types = ViolationType::with('category')->orderBy('name')->get();

        $rows = $types->map(fn ($type, $index) => [
            $index + 1,
            "<strong>{$type->name}</strong>",
            $type->category?->name ?? $dash,
            $type->type_code ?? $dash,
            number_format((float) ($type->default_fine_amount ?? 0), 2)." {$currency}",
        ])->toArray();

        return ExportPdfService::exportTableReport(
            title: __('exports.violations.types.title'),
            headers: __('exports.violations.types.headers'),
            rows: $rows,
            options: [
                'filename' => 'violation-types-'.date('Ymd'),
                'totals' => [
                    __('exports.violations.types.total_label') => __('exports.violations.types.total_value', ['count' => count($rows)]),
                ],
            ]
        );
    }

    protected function exportRegulations(): Response
    {
        $dash = __('exports.common.dash');
        $regulations = ViolationRegulation::orderBy('sort_order')->orderBy('title')->get();

        $rows = $regulations->map(fn ($regulation, $index) => [
            $index + 1,
            "<strong>{$regulation->title}</strong>",
            $regulation->content ? Str::limit(strip_tags($regulation->content), 120) : $dash,
            $regulation->is_active
                ? '<span class="badge badge-success">'.__('exports.common.active').'</span>'
                : '<span class="badge badge-danger">'.__('exports.common.inactive').'</span>',
        ])->toArray();

        return ExportPdfService::exportTableReport(
            title: __('exports.violations.regulations.title'),
            headers: __('exports.violations.regulations.headers'),
            rows: $rows,
            options: [
                'filename' => 'violation-regulations-'.date('Ymd'),
                'totals' => [
                    __('exports.violations.regulations.total_label') => __('exports.violations.regulations.total_value', ['count' => count($rows)]),
                ],
            ]
        );
    }

    protected function exportViolationsLog(mixed $companyId = null): Response
    {
        $dash = __('exports.common.dash');
        $currency = __('exports.common.currency_sar');

        $query = Violation::with(['company', 'category', 'type', 'recorder']);
        $requestedCompanyId = ($companyId !== null && $companyId !== '' && $companyId !== 'all')
            ? (int) $companyId
            : null;

        $user = auth()->user();
        if (! $user?->isSuperAdmin()) {
            $authorizedCompanyIds = $user
                ? array_values(array_unique(array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user))))
                : [];

            if ($authorizedCompanyIds === []) {
                abort(403, __('exports.employees_statement.no_authorized_companies'));
            }

            if ($requestedCompanyId !== null && ! in_array($requestedCompanyId, $authorizedCompanyIds, true)) {
                abort(403, __('exports.employees_statement.unauthorized_company'));
            }

            $query->whereIn('company_id', $authorizedCompanyIds);
        }

        CompanyAccessScopeService::apply($query);

        if ($requestedCompanyId !== null) {
            $query->where('company_id', $requestedCompanyId);
        }

        $violations = $query->orderBy('violation_date', 'desc')->get();

        $rows = $violations->map(fn ($violation, $index) => [
            $index + 1,
            "<strong>{$violation->violation_number}</strong>",
            ($violation->violation_date ? $violation->violation_date->format('Y/m/d') : $dash)
                .'<br><small style="color:#64748b;">'.HijriDateService::toHijriNumeric($violation->violation_date).'</small>',
            $violation->company?->trade_name ?? $dash,
            $violation->type?->name ?? ($violation->category?->name ?? $dash),
            $violation->issuing_authority ?? $dash,
            number_format((float) $violation->violation_amount, 2)." {$currency}",
            $violation->payment_status?->getLabel() ?? $dash,
        ])->toArray();

        $totalAmount = (float) $violations->sum('violation_amount');

        return ExportPdfService::exportTableReport(
            title: __('exports.violations.log.title'),
            headers: __('exports.violations.log.headers'),
            rows: $rows,
            options: [
                'filename' => 'violations-log-'.date('Ymd'),
                'totals' => [
                    __('exports.violations.log.total_count_label') => count($rows),
                    __('exports.violations.log.total_amount_label') => number_format($totalAmount, 2)." {$currency}",
                ],
            ]
        );
    }
}
