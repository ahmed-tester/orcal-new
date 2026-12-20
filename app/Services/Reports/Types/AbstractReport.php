<?php

namespace App\Services\Reports\Types;

use App\Enums\AttendanceStatus;
use App\Enums\GeneralStatus;
use App\Enums\InstallmentPaymentSource;
use App\Enums\InstallmentStatus;
use App\Enums\LeaveStatus;
use App\Enums\OfferStatus;
use App\Enums\OfferType;
use App\Enums\PaymentStatus;
use App\Enums\PosDeviceStatus;
use App\Enums\PricingType;
use App\Enums\RewardStatus;
use App\Enums\TreasuryTransactionType;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Reports\Contracts\ReportInterface;
use Carbon\Carbon;
use Illuminate\Support\Facades\Lang;

abstract class AbstractReport implements ReportInterface
{
    /**
     * Source permission that governs every report query and export.
     */
    protected const REPORT_VIEW_PERMISSION = 'view_general_reports';

    /**
     * Get the currently authenticated user.
     */
    protected function getAuthUser(): ?User
    {
        return auth()->user();
    }

    /**
     * Apply the unified company/branch scope for the report source permission.
     * For models that have a direct 'company_id' column.
     *
     * @param  string|array<int, string>|null  $permission
     */
    protected function applyCompanyScope($query, string $companyColumn = 'company_id', string|array|null $permission = null)
    {
        $user = $this->getAuthUser();
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        return app(CompanyAuthorizationService::class)->scopeForAbility(
            $query,
            $user,
            $permission ?? self::REPORT_VIEW_PERMISSION,
            $companyColumn,
            null,
            null,
            delegatedByPolicy: true,
        );
    }

    /**
     * Apply the unified company/branch scope via a relation (e.g., 'employee').
     *
     * @param  string|array<int, string>|null  $permission
     */
    protected function applyCompanyScopeViaRelation($query, string $relation, string $companyColumn = 'company_id', string|array|null $permission = null)
    {
        $user = $this->getAuthUser();
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        return app(CompanyAuthorizationService::class)->scopeForAbility(
            $query,
            $user,
            $permission ?? self::REPORT_VIEW_PERMISSION,
            null,
            null,
            $relation,
            delegatedByPolicy: true,
        );
    }

    /**
     * Apply the optional branch filter selected in the report UI.
     * Authorization branch restrictions are already part of applyCompanyScope().
     */
    protected function applyBranchScope($query, ?int $filterBranchId, string $branchColumn = 'branch_id', string $companyColumn = 'company_id')
    {
        return $query->when($filterBranchId, fn ($q) => $q->where($branchColumn, $filterBranchId));
    }

    /**
     * Apply the optional branch filter via a relation (e.g., 'employee.branch_id').
     */
    protected function applyBranchScopeViaRelation($query, ?int $filterBranchId, string $relation = 'employee', string $branchColumn = 'branch_id', string $companyColumn = 'company_id')
    {
        return $query->when($filterBranchId, fn ($q) => $q->whereHas($relation, fn ($eq) => $eq->where($branchColumn, $filterBranchId)));
    }

    protected function parseDateFrom(?string $date): ?Carbon
    {
        return $date ? Carbon::parse($date)->startOfDay() : null;
    }

    protected function parseDateTo(?string $date): ?Carbon
    {
        return $date ? Carbon::parse($date)->endOfDay() : null;
    }

    /**
     * Apply date range filter to query.
     */
    protected function applyDateFilter($query, ?string $dateFrom, ?string $dateTo, string $dateColumn = 'created_at')
    {
        $dateFromCarbon = $this->parseDateFrom($dateFrom);
        $dateToCarbon = $this->parseDateTo($dateTo);

        return $query
            ->when($dateFrom, fn ($q) => $q->whereDate($dateColumn, '>=', $dateFromCarbon))
            ->when($dateTo, fn ($q) => $q->whereDate($dateColumn, '<=', $dateToCarbon));
    }

    /**
     * Apply status filter to query.
     */
    protected function applyStatusFilter($query, string $status, string $column = 'status')
    {
        return $query->when($status && $status !== 'all', fn ($q) => $q->where($column, $status));
    }

    /**
     * Apply branch filter via a relation (e.g. employee.branch_id).
     */
    protected function applyBranchFilter($query, ?int $branchId, string $relation = 'employee')
    {
        return $query->when($branchId, fn ($q) => $q->whereHas($relation, fn ($eq) => $eq->where('branch_id', $branchId)));
    }

    /**
     * Apply search filter with proper sub-query grouping.
     */
    protected function applySearchFilter($query, ?string $search, \Closure $searchCallback)
    {
        return $query->when($search, function ($q) use ($search, $searchCallback) {
            $q->where(function ($sub) use ($search, $searchCallback) {
                $searchCallback($sub, $search);
            });
        });
    }

    /**
     * Default stats implementation — override in subclasses that need stats.
     */
    public function getStats(?string $dateFrom = null, ?string $dateTo = null, ?int $branchId = null): array
    {
        return [];
    }

    /**
     * Translate a status value using existing Enums.
     * Supports BackedEnum instances directly, or raw string values.
     */
    protected function translateStatus(mixed $status): string
    {
        // If already a BackedEnum with getLabel(), use it directly
        if ($status instanceof \BackedEnum && method_exists($status, 'getLabel')) {
            return $status->getLabel();
        }

        // If it's a string, try to resolve it from known enums
        if (is_string($status)) {
            $enumClasses = [
                GeneralStatus::class,
                AttendanceStatus::class,
                LeaveStatus::class,
                PaymentStatus::class,
                InstallmentStatus::class,
                RewardStatus::class,
                OfferStatus::class,
                PosDeviceStatus::class,
                TreasuryTransactionType::class,
                OfferType::class,
                PricingType::class,
                InstallmentPaymentSource::class,
            ];

            foreach ($enumClasses as $enumClass) {
                $resolved = $enumClass::tryFrom($status);
                if ($resolved) {
                    return $resolved->getLabel();
                }
            }

            if (Lang::has('reports.status.'.$status)) {
                return __('reports.status.'.$status);
            }
        }

        return $status ?? '—';
    }
}
