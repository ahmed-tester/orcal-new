<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Enums\GeneralStatus;
use App\Enums\TreasuryTransactionType;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use App\Services\Financial\FinancialTreasuryService;
use Illuminate\Support\Collection;

class RenewalTreasuryAccessService
{
    /**
     * List outgoing treasury transactions eligible for linking as a previous payment
     * on a renewal request (same company, matching amount if provided, unlinked & unreserved).
     *
     * Temporary home until Phase 2 moves payment selection to RenewalPaymentService.
     *
     * @return array<int, string>
     */
    public static function linkableTreasuryTransactionOptions(
        User $user,
        UnifiedDeficiencyTask $request,
        ?float $amount = null,
    ): array {
        if (! $request->isDocumentRenewal() || ! $request->isRenewalV2() || ! RenewalDepartmentScopeService::isUserActive($user)) {
            return [];
        }

        $companyId = (int) $request->company_id;
        if (! in_array($companyId, CompanyFormService::getAuthorizedCompanyIds($user), true)
            && ! RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($user, $companyId, fresh: true)) {
            return [];
        }

        $query = TreasuryTransaction::query()
            ->where('company_id', $companyId)
            ->where('transaction_type', TreasuryTransactionType::OUTGOING->value)
            ->orderByDesc('id')
            ->limit(100);

        if ($amount !== null && $amount > 0) {
            $rounded = round($amount, 2);
            $query->whereBetween('amount', [$rounded - 0.009, $rounded + 0.009]);
        }

        $transactions = $query->get();
        if ($transactions->isEmpty()) {
            return [];
        }

        $linkedIds = FinancialTreasuryService::linkedTransactionIds(
            transactions: $transactions,
            companyId: $companyId,
            excludeRenewalRequestId: (int) $request->id,
        );

        $options = [];
        foreach ($transactions as $tx) {
            if (isset($linkedIds[(int) $tx->id])) {
                continue;
            }

            $date = $tx->transaction_date?->format('Y-m-d') ?? '—';
            $label = sprintf(
                '#%d — %s — %s (%s)',
                $tx->id,
                number_format((float) $tx->amount, 2),
                $date,
                mb_strimwidth((string) ($tx->description ?: $tx->recipient_or_payer ?: ''), 0, 45, '…'),
            );
            $options[(int) $tx->id] = $label;
        }

        return $options;
    }

    public static function canApproveTreasury(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal() || $request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY) {
            return false;
        }

        if (! RenewalDepartmentScopeService::isUserActive($user)) {
            return false;
        }

        // Strict no self-approval check
        $request->loadMissing('responsibleEmployee');
        if ((int) ($request->responsibleEmployee?->user_id ?? 0) === (int) $user->id) {
            return false;
        }

        if ((int) ($request->metadata['submitted_by_user_id'] ?? 0) === (int) $user->id) {
            return false;
        }

        $hasTreasuryPermission = $user->isSuperAdmin()
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction');
        if (! $hasTreasuryPermission) {
            return false;
        }

        $authorizedCompanyIds = CompanyFormService::getAuthorizedCompanyIds($user);
        if (! in_array((int) $request->company_id, $authorizedCompanyIds, true)) {
            return false;
        }

        $requestBranchId = filled($request->metadata['branch_id'] ?? null)
            ? (int) $request->metadata['branch_id']
            : null;
        $userBranchId = RenewalDepartmentScopeService::userRestrictedBranchId($user, (int) $request->company_id);

        if ($requestBranchId !== null && $userBranchId !== null && $userBranchId !== $requestBranchId) {
            return false;
        }

        return true;
    }

    /**
     * @return Collection<int, User>
     */
    public static function eligibleTreasuryReviewers(int $companyId, ?int $excludeUserId = null, ?int $branchId = null): Collection
    {
        $candidates = User::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->when($excludeUserId !== null, fn ($q) => $q->where('id', '!=', $excludeUserId))
            ->where(function ($query): void {
                $query->whereHas('roles', fn ($r) => $r->whereIn('name', ['super_admin', 'Super Admin', 'مدير النظام']))
                    ->orWhereHas('permissions', fn ($p) => $p->where('name', 'update_treasury_transaction'))
                    ->orWhereHas('roles.permissions', fn ($p) => $p->where('name', 'update_treasury_transaction'));
            })
            ->with('employee.department')
            ->get();

        return $candidates->filter(function (User $candidate) use ($companyId, $branchId): bool {
            if (! ($candidate->isSuperAdmin() || app(CompanyAuthorizationService::class)->hasExplicitPermission($candidate, 'update_treasury_transaction'))) {
                return false;
            }

            if (! in_array($companyId, CompanyFormService::getAuthorizedCompanyIds($candidate), true)) {
                return false;
            }

            if ($branchId !== null) {
                $userBranchId = RenewalDepartmentScopeService::userRestrictedBranchId($candidate, $companyId);
                if ($userBranchId !== null && $userBranchId !== $branchId) {
                    return false;
                }
            }

            return true;
        })->values();
    }
}
