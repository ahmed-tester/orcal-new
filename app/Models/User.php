<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserType;
use App\Observers\CompanyAuthorizationCacheObserver;
use App\Services\Authorization\AuthorizationRequestCache;
use App\Services\CompanyAuthorizationService;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

#[ObservedBy(CompanyAuthorizationCacheObserver::class)]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'avatar_url',
        'password',
        'user_type',
        'status',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'user_type' => UserType::class,
        ];
    }

    /**
     * Determine if the user can access the Filament admin panel.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        if ($this->isSuperAdmin() || $this->user_type === UserType::ADMIN || $this->isOwner()) {
            return true;
        }

        if (! $this->employee()->exists() && $this->employee()->withTrashed()->exists()) {
            return false;
        }

        return true;
    }

    public function owner()
    {
        return $this->hasOne(Owner::class);
    }

    public function owners()
    {
        return $this->hasMany(Owner::class);
    }

    public function favorites()
    {
        return $this->hasMany(UserFavorite::class)->orderBy('sort_order')->orderBy('id');
    }

    public function employee()
    {
        return $this->hasOne(Employee::class);
    }

    public function getBranchIdAttribute(): ?int
    {
        return $this->employee?->branch_id;
    }

    public function getCompanyIdAttribute(): ?int
    {
        if ($this->isOwner()) {
            return $this->owners()->value('company_id');
        }

        return $this->employee?->company_id;
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole('Super Admin')
            || $this->user_type === UserType::SUPER_ADMIN;
    }

    public function isOwner(): bool
    {
        return $this->user_type === UserType::OWNER
            || ($this->relationLoaded('owners') ? $this->owners->isNotEmpty() : $this->owners()->exists());
    }

    public function getOwnedCompanyIds(): array
    {
        if ($this->relationLoaded('owners')) {
            return $this->owners->pluck('company_id')->filter()->unique()->values()->toArray();
        }

        return $this->owners()->pluck('company_id')->filter()->unique()->toArray();
    }

    public function ownsCompany(?int $companyId): bool
    {
        if ($companyId === null) {
            return false;
        }

        return in_array($companyId, array_map('intval', $this->getOwnedCompanyIds()), true);
    }

    public function isSuperAdminOrOwner(): bool
    {
        return $this->isSuperAdmin() || $this->isOwner();
    }

    public function getAccessibleCompanyIds(): array
    {
        if ($this->isSuperAdmin()) {
            return Company::pluck('id')->toArray();
        }

        $accessibleIds = [];

        if ($this->isOwner()) {
            $accessibleIds = array_map('intval', $this->getOwnedCompanyIds());
        } elseif ($this->company_id) {
            $accessibleIds[] = (int) $this->company_id;
        }

        if ($this->employee?->department && ! $this->employee->department->trashed()) {
            $departmentCompanyIds = $this->employee->department->getAssignedCompanyIds();
            if (! empty($departmentCompanyIds)) {
                $accessibleIds = array_merge($accessibleIds, array_map('intval', $departmentCompanyIds));
            }
        }

        return array_values(array_unique(array_filter($accessibleIds)));
    }

    /**
     * @return list<int>
     */
    public function getManagedCompanyIds(bool $fresh = false): array
    {
        return app(CompanyAuthorizationService::class)->managedCompanyIds($this, $fresh);
    }

    public function managesCompany(?int $companyId, bool $fresh = false): bool
    {
        return app(CompanyAuthorizationService::class)->managesCompany($this, $companyId, $fresh);
    }

    public function hasMultipleCompanies(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return count($this->getAccessibleCompanyIds()) > 1;
    }

    public function canAccessAllBranches(): bool
    {
        return $this->isSuperAdminOrOwner()
            || $this->can('view_any_branch')
            || $this->branch_id === null;
    }

    public function canAccessAllCompanies(): bool
    {
        if ($this->isSuperAdmin() || $this->isOwner()) {
            return true;
        }

        if ($this->employee?->department?->isGlobal()) {
            $totalCount = Company::count();
            if ($totalCount === 0) {
                return false;
            }

            $accessibleCount = count($this->getAccessibleCompanyIds());

            return $accessibleCount >= $totalCount;
        }

        return false;
    }

    public function forgetCachedPermissions(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if (app()->resolved(AuthorizationRequestCache::class)) {
            app(AuthorizationRequestCache::class)->invalidate((int) $this->getKey());
        }
    }

    public function unsetRelation($relation)
    {
        if (in_array($relation, ['permissions', 'roles'], true)
            && app()->resolved(AuthorizationRequestCache::class)) {
            app(AuthorizationRequestCache::class)->invalidate((int) $this->getKey());
        }

        return parent::unsetRelation($relation);
    }
}
