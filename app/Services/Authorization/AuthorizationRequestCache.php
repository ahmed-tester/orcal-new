<?php

namespace App\Services\Authorization;

use App\Enums\GeneralStatus;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Single request/job-scoped cache shared by CompanyAuthorizationService,
 * Layer3CompanySupervisionService, LivePermissionReader, and AuthorizationContextResolver.
 *
 * Registered via Laravel's `$app->scoped(...)` so state never persists across requests.
 */
class AuthorizationRequestCache
{
    /** @var array<int, list<int>> */
    public array $managedCompanies = [];

    /** @var array<int, list<int>> */
    public array $ownedCompanies = [];

    /** @var array<int, list<int>> */
    public array $accessibleCompanies = [];

    /** @var array<int, list<int>> */
    public array $supervisedCompanies = [];

    /** @var array<int, array<string, bool>> */
    public array $explicitPermissions = [];

    /** @var array<int, ?int> */
    public array $restrictedBranch = [];

    /** @var array<string, bool> */
    public array $branchCompany = [];

    /** @var array<string, bool> */
    public array $tableExists = [];

    /** @var array<string, bool> */
    public array $columnExists = [];

    /** @var array<int, true> */
    public array $liveDeniedUserIds = [];

    /** @var array<int, true> */
    public array $dirtyUserIds = [];

    /** @var array<int, ?User> */
    public array $reloadedUsers = [];

    public function invalidate(?int $userId = null): void
    {
        if ($userId !== null) {
            unset(
                $this->managedCompanies[$userId],
                $this->ownedCompanies[$userId],
                $this->accessibleCompanies[$userId],
                $this->supervisedCompanies[$userId],
                $this->explicitPermissions[$userId],
                $this->restrictedBranch[$userId],
                $this->liveDeniedUserIds[$userId],
                $this->reloadedUsers[$userId],
            );
            $this->dirtyUserIds[$userId] = true;

            return;
        }

        foreach ([
            $this->managedCompanies,
            $this->ownedCompanies,
            $this->accessibleCompanies,
            $this->supervisedCompanies,
            $this->explicitPermissions,
            $this->restrictedBranch,
            $this->reloadedUsers,
        ] as $bucket) {
            foreach (array_keys($bucket) as $cachedUserId) {
                $this->dirtyUserIds[$cachedUserId] = true;
            }
        }

        $this->managedCompanies = [];
        $this->ownedCompanies = [];
        $this->accessibleCompanies = [];
        $this->supervisedCompanies = [];
        $this->explicitPermissions = [];
        $this->restrictedBranch = [];
        $this->branchCompany = [];
        $this->tableExists = [];
        $this->columnExists = [];
        $this->liveDeniedUserIds = [];
        $this->reloadedUsers = [];
    }

    public function cacheResolvedUser(int $userId, ?User $user): void
    {
        if ($userId <= 0) {
            return;
        }

        unset($this->dirtyUserIds[$userId]);
        $this->reloadedUsers[$userId] = $user;
    }

    /**
     * Resolve the latest user instance respecting dirty invalidation and request-scoped snapshots.
     */
    public function resolveUser(User $user, bool $fresh): ?User
    {
        $userId = (int) $user->getKey();

        if (! $fresh) {
            if ($userId > 0 && isset($this->dirtyUserIds[$userId])) {
                $reloaded = User::query()->find($userId);
                unset($this->dirtyUserIds[$userId]);
                $this->reloadedUsers[$userId] = $reloaded;

                return $reloaded;
            }

            if ($userId > 0 && array_key_exists($userId, $this->reloadedUsers)) {
                return $this->reloadedUsers[$userId];
            }

            return $user;
        }

        if ($userId <= 0) {
            return null;
        }

        $reloaded = User::query()->find($userId);
        unset($this->dirtyUserIds[$userId]);
        $this->reloadedUsers[$userId] = $reloaded;

        return $reloaded;
    }

    /**
     * Resolve an active user with live-denial enforcement when a fresh/dirty check fails.
     */
    public function resolveActiveUser(User $user, bool $fresh): ?User
    {
        $userId = (int) $user->getKey();
        if (! $fresh && $userId > 0 && isset($this->liveDeniedUserIds[$userId])) {
            return null;
        }

        $shouldReload = $fresh || ($userId > 0 && isset($this->dirtyUserIds[$userId]));

        if ($shouldReload) {
            $resolvedUser = $userId > 0 ? User::query()->find($userId) : null;
        } elseif ($userId > 0 && array_key_exists($userId, $this->reloadedUsers)) {
            $resolvedUser = $this->reloadedUsers[$userId];
        } else {
            $resolvedUser = $user;
        }

        if (! $resolvedUser || ! self::isActiveStatus($resolvedUser->status)) {
            if ($shouldReload && $userId > 0) {
                $this->invalidate($userId);
                unset($this->dirtyUserIds[$userId]);
                $this->liveDeniedUserIds[$userId] = true;
                $this->reloadedUsers[$userId] = $resolvedUser;
            }

            return null;
        }

        if ($shouldReload && $userId > 0) {
            unset($this->dirtyUserIds[$userId], $this->liveDeniedUserIds[$userId]);
            $this->reloadedUsers[$userId] = $resolvedUser;
        }

        return $resolvedUser;
    }

    public function hasTable(string $table): bool
    {
        return $this->tableExists[$table] ??= Schema::hasTable($table);
    }

    public function hasColumn(string $table, string $column): bool
    {
        $key = "{$table}.{$column}";

        return $this->columnExists[$key] ??= Schema::hasColumn($table, $column);
    }

    public static function isActiveStatus(mixed $status): bool
    {
        if ($status instanceof \BackedEnum) {
            return (string) $status->value === GeneralStatus::ACTIVE->value;
        }

        if ($status === null) {
            return false;
        }

        return (string) $status === GeneralStatus::ACTIVE->value;
    }
}
