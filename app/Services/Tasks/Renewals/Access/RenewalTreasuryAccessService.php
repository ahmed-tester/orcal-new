<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Enums\GeneralStatus;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use Illuminate\Support\Collection;

class RenewalTreasuryAccessService
{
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
