<?php

namespace App\Services\Payroll;

use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Company;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollTreasuryPreviewService
{
    /** Items must have been validated and authorized by the payroll approval service. */
    public static function forPreparedItems(iterable $items, User $actor, ?int $excludeRequestId = null): array
    {
        $groups = self::groupItems($items);
        if ($groups->isEmpty()) {
            return [];
        }

        $companyIds = $groups->keys()->all();
        $companies = Company::query()->whereIn('id', $companyIds)->pluck('trade_name', 'id');
        // Same latest-ID running balance used by FinancialTreasuryService::post().
        $latestIds = TreasuryTransaction::query()->whereIn('company_id', $companyIds)
            ->selectRaw('MAX(id)')->groupBy('company_id');
        $balances = TreasuryTransaction::query()->whereIn('id', $latestIds)->pluck('balance_after', 'company_id');
        $pending = self::pendingAmounts($companyIds, $excludeRequestId);
        $authorization = app(CompanyAuthorizationService::class);

        return $groups->map(function ($group, $companyId) use ($companies, $balances, $pending, $authorization, $actor): array {
            $required = round((float) $group->sum('requested_amount'), 2);
            $balance = round((float) ($balances[$companyId] ?? 0), 2);
            $otherPending = round((float) ($pending[$companyId] ?? 0), 2);
            $canSeeBalance = $authorization->can($actor, 'view_any_treasury_transaction', (int) $companyId, delegatedByPolicy: true)
                && $authorization->canAccessAllBranchesForCompany($actor, (int) $companyId);

            return [
                'company_id' => (int) $companyId,
                'company_name' => $companies[$companyId] ?? '#'.$companyId,
                'count' => $group->count(),
                'required' => $required,
                'sufficient' => $balance + 0.009 >= $required,
                'pending_risk' => $canSeeBalance && $balance + 0.009 < $required + $otherPending && $otherPending > 0,
                'balance' => $canSeeBalance ? $balance : null,
                'other_pending' => $canSeeBalance ? $otherPending : null,
                'shortfall' => $canSeeBalance ? round(max(0, $required - $balance), 2) : null,
                'after_payment' => $canSeeBalance && $balance + 0.009 >= $required ? round($balance - $required, 2) : null,
            ];
        })->values()->all();
    }

    public static function forRequest(FinancialApprovalRequest $request, User $actor): array
    {
        if (! $request->isPayroll() || ! in_array($request->status, [FinancialApprovalStatus::PENDING_TREASURY, FinancialApprovalStatus::PENDING_MANAGER], true)) {
            return [];
        }

        if (! PayrollApprovalScopeService::canViewRequest($actor, $request)) {
            throw new AuthorizationException(__('financial.errors.unauthorized_submit_request'));
        }

        $items = $request->items()->where('version', $request->version)
            ->where('status', FinancialApprovalItemStatus::PENDING->value)
            ->get(['company_id', 'requested_amount']);

        return self::forPreparedItems($items, $actor, (int) $request->id);
    }

    public static function assertSufficient(array $preview): void
    {
        $messages = [];
        foreach ($preview as $row) {
            if ($row['sufficient']) {
                continue;
            }

            $messages[] = $row['balance'] === null
                ? __('financial.payroll_treasury.insufficient_company', ['company' => $row['company_name']])
                : __('financial.payroll_treasury.insufficient_details', [
                    'company' => $row['company_name'],
                    'required' => number_format($row['required'], 2),
                    'balance' => number_format($row['balance'], 2),
                    'shortfall' => number_format($row['shortfall'], 2),
                ]);
        }

        if ($messages !== []) {
            throw ValidationException::withMessages(['amount' => implode(' | ', $messages)]);
        }
    }

    /** Final approval already owns the company locks; use current reads, never a stale preview. */
    public static function assertSufficientForExecution(iterable $items): void
    {
        $groups = self::groupItems($items)->sortKeys();
        $companies = Company::query()->whereIn('id', $groups->keys()->all())->pluck('trade_name', 'id');
        $messages = [];

        foreach ($groups as $companyId => $group) {
            $balance = (float) (TreasuryTransaction::query()->where('company_id', $companyId)
                ->orderByDesc('id')->lockForUpdate()->first(['balance_after'])?->balance_after ?? 0);
            if ($balance + 0.009 < round((float) $group->sum('requested_amount'), 2)) {
                // This error is stored on the shared request; do not persist confidential balances.
                $messages[] = __('financial.payroll_treasury.insufficient_company', ['company' => $companies[$companyId] ?? '#'.$companyId]);
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages(['amount' => implode(' | ', $messages)]);
        }
    }

    private static function groupItems(iterable $items): Collection
    {
        return collect($items)->groupBy('company_id');
    }

    private static function pendingAmounts(array $companyIds, ?int $excludeRequestId): Collection
    {
        return DB::table('financial_approval_request_items as item')
            ->join('financial_approval_requests as request', 'request.id', '=', 'item.request_id')
            ->whereIn('item.company_id', $companyIds)
            ->where('request.source_type', FinancialApprovalRequest::SOURCE_PAYROLL)
            ->whereColumn('item.version', 'request.version')
            ->where('item.status', FinancialApprovalItemStatus::PENDING->value)
            ->whereIn('request.status', [FinancialApprovalStatus::PENDING_TREASURY->value, FinancialApprovalStatus::PENDING_MANAGER->value])
            ->when($excludeRequestId !== null, fn ($query) => $query->where('request.id', '!=', $excludeRequestId))
            ->groupBy('item.company_id')
            ->selectRaw('item.company_id, SUM(item.requested_amount) as total')
            ->pluck('total', 'item.company_id');
    }
}
