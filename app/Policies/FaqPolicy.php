<?php

namespace App\Policies;

use App\Models\Faq;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class FaqPolicy
{
    use HasSuperAdminBypass;

    /**
     * Can the user browse the FAQ list page?
     */
    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_faq');
    }

    /**
     * Can the user view a single FAQ record?
     */
    public function view(User $user, Faq $faq): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_faq');
    }

    /**
     * Can the user create a new FAQ?
     */
    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_faq');
    }

    /**
     * Can the user edit an existing FAQ?
     */
    public function update(User $user, Faq $faq): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_faq');
    }

    /**
     * Can the user delete an FAQ?
     */
    public function delete(User $user, Faq $faq): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_faq');
    }

    /**
     * Can the user delete multiple FAQs at once?
     */
    public function deleteAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_faq');
    }
}
