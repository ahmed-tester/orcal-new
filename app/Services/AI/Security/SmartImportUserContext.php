<?php

namespace App\Services\AI\Security;

use App\Models\User;
use App\Services\CompanyAuthorizationService;

final readonly class SmartImportUserContext
{
    /**
     * @param  list<int>  $accessibleCompanyIds
     * @param  list<int>  $managedCompanyIds
     * @param  list<int>  $ownedCompanyIds
     */
    public function __construct(
        public User $user,
        public bool $isSuperAdmin,
        public bool $isActive,
        public array $accessibleCompanyIds,
        public array $managedCompanyIds,
        public array $ownedCompanyIds,
        public ?int $restrictedBranchId,
    ) {}

    public static function forUser(
        User $user,
        ?CompanyAuthorizationService $auth = null,
        bool $fresh = false,
    ): self {
        $auth ??= app(CompanyAuthorizationService::class);
        $isSuperAdmin = $user->isSuperAdmin();
        $isActive = (string) ($user->status ?? '') === 'active';

        return new self(
            user: $user,
            isSuperAdmin: $isSuperAdmin,
            isActive: $isActive,
            accessibleCompanyIds: array_values(array_unique(array_map('intval', $auth->accessibleCompanyIds($user, $fresh)))),
            managedCompanyIds: array_values(array_unique(array_map('intval', $auth->managedCompanyIds($user, $fresh)))),
            ownedCompanyIds: array_values(array_unique(array_map('intval', $auth->ownedCompanyIds($user, $fresh)))),
            restrictedBranchId: $auth->restrictedBranchId($user, $fresh),
        );
    }

    public function canAccessCompany(int $companyId): bool
    {
        if (! $this->isActive || $companyId <= 0) {
            return false;
        }

        if ($this->isSuperAdmin) {
            return true;
        }

        return in_array($companyId, $this->accessibleCompanyIds, true);
    }

    public function hasSingleAccessibleCompany(): bool
    {
        return ! $this->isSuperAdmin && count($this->accessibleCompanyIds) === 1;
    }

    public function singleAccessibleCompanyId(): ?int
    {
        return $this->hasSingleAccessibleCompany() ? $this->accessibleCompanyIds[0] : null;
    }
}
