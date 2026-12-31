<?php

namespace App\Services\AI;

use App\Models\Employee;
use App\Models\LoanFund;
use App\Models\LoanFundMember;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Services\CompanyAuthorizationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class SharedFundImport
{
    /**
     * Fund names are shared across companies. Serialize both explicit creation
     * and the implicit creation that may accompany the first membership.
     *
     * @param  class-string<LoanFund|RoscaFund>  $model
     */
    public static function withFund(string $model, string $name, callable $write): array
    {
        $key = 'smart-import:fund:'.sha1($model.'|'.mb_strtolower($name));

        return Cache::lock($key, 120)->block(5, static function () use ($model, $name, $write): array {
            return DB::transaction(static function () use ($model, $name, $write): array {
                $funds = $model::where('fund_name', $name)->limit(2)->lockForUpdate()->get();
                if ($funds->count() > 1) {
                    return ['success' => false, 'message' => __('smart_import.security.ambiguous_fund')];
                }

                return $write($funds->first());
            });
        });
    }

    public static function canCreate(string $permission): bool
    {
        $actor = auth()->user();

        return $actor && ($actor->isSuperAdmin()
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($actor, $permission, fresh: true));
    }

    /** @param class-string<LoanFundMember|RoscaFundMember> $model */
    public static function member(string $model, string $identifier): LoanFundMember|RoscaFundMember|null
    {
        $matches = $model::query()
            ->where('full_name', $identifier)
            ->orWhere('national_id', $identifier)
            ->when(ctype_digit($identifier), fn ($q) => $q->orWhere('id', (int) $identifier))
            ->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public static function employee(?int $companyId, string $name): ?Employee
    {
        if (! $companyId || ! ($actor = auth()->user())) {
            return null;
        }
        $auth = app(CompanyAuthorizationService::class);
        $branch = $auth->canAccessAllBranchesForCompany($actor, $companyId, fresh: true)
            ? null : $auth->restrictedBranchId($actor, fresh: true);
        $matches = Employee::where('company_id', $companyId)
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->whereHas('user', fn ($q) => $q->where('name', $name))
            ->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
