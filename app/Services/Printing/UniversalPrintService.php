<?php

namespace App\Services\Printing;

use App\Models\DebtCollection;
use App\Models\InstallmentPayment;
use App\Services\CompanyAccessScopeService;
use App\Services\Financial\Receivables\DebtSummaryService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class UniversalPrintService
{
    /**
     * Render and return a printable document response based on type and ID.
     */
    public static function render(string $type, $id, array $params = []): Response
    {
        return match ($type) {
            'installment-payment', 'installment_payment' => self::renderInstallmentPayment($id, $params),
            'debt-collection', 'debt_collection' => self::renderDebtCollection($id, $params),
            default => throw new NotFoundHttpException(__('المستند المطلوب غير معرف في محرك الطباعة الموحد.')),
        };
    }

    /**
     * Render an official voucher for an Installment Payment.
     */
    protected static function renderInstallmentPayment($id, array $params = []): Response
    {
        Gate::authorize('viewAny', InstallmentPayment::class);

        $payment = CompanyAccessScopeService::apply(InstallmentPayment::with([
            'company',
            'employee.user',
            'installment.installmentType',
            'installment.employee.user',
            'schedule',
            'executor.user',
        ]))->findOrFail($id);

        Gate::authorize('view', $payment);

        return ExportPdfService::exportVoucher($payment);
    }

    /**
     * Render an official voucher for a Debt Collection.
     */
    protected static function renderDebtCollection($id, array $params = []): Response
    {
        Gate::authorize('viewAny', DebtCollection::class);
        $collection = DebtSummaryService::collections()->with([
            'company',
            'employee.user',
            'debt.employee.user',
            'debt.company',
            'executor.user',
        ])->findOrFail($id);

        Gate::authorize('view', $collection);

        return ExportPdfService::exportVoucher($collection);
    }
}
