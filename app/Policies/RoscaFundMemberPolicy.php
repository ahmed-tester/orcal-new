<?php

namespace App\Policies;

use App\Models\RoscaFundMember;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class RoscaFundMemberPolicy
{
    use HasSuperAdminBypass {
        HasSuperAdminBypass::before as private superAdminBefore;
    }

    public function before(User $user, string $ability): ?bool
    {
        if ($ability === 'deletePermanently') {
            return null;
        }

        return $this->superAdminBefore($user, $ability);
    }

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_rosca_fund_member');
    }

    public function view(User $user, RoscaFundMember $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_rosca_fund_member');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_rosca_fund_member');
    }

    public function update(User $user, RoscaFundMember $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_rosca_fund_member');
    }

    public function delete(User $user, RoscaFundMember $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_rosca_fund_member');
    }

    public function deletePermanently(User $user, ?RoscaFundMember $model = null): bool
    {
        $freshUser = User::query()->find($user->getKey());

        return $freshUser !== null
            && $freshUser->status === 'active'
            && $freshUser->isSuperAdmin();
    }
}
