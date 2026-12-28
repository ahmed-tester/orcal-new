<?php

namespace App\Services\Payroll;

use App\Enums\UserType;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class PayrollBeneficiaryCategoryService
{
    public const CATEGORY_SAUDI = 'saudi';

    public const CATEGORY_OWNER = 'owner';

    public const CATEGORY_FOREIGN = 'foreign';

    /**
     * @var list<string>
     */
    public const CATEGORIES = [
        self::CATEGORY_SAUDI,
        self::CATEGORY_OWNER,
        self::CATEGORY_FOREIGN,
    ];

    public static function isValid(string $category): bool
    {
        return in_array($category, self::CATEGORIES, true);
    }

    public static function assertValid(string $category): string
    {
        if (! static::isValid($category)) {
            throw ValidationException::withMessages([
                'nationality_scope' => __('finance.payroll_records.sheet.invalid_beneficiary_category'),
            ]);
        }

        return $category;
    }

    /**
     * Mutually exclusive beneficiary classification for payroll and collection sheets.
     * Priority: Owner -> explicit employee UserType -> nationality fallback.
     */
    public static function resolveCategory(Employee $employee): ?string
    {
        $userType = $employee->user?->user_type;

        if ($userType === UserType::OWNER) {
            return self::CATEGORY_OWNER;
        }

        if ($userType === UserType::FOREIGN_EMPLOYEE) {
            return self::CATEGORY_FOREIGN;
        }

        if ($userType === UserType::SAUDI_EMPLOYEE || $userType === UserType::EMPLOYEE) {
            return self::CATEGORY_SAUDI;
        }

        $nationality = trim((string) ($employee->details?->nationality ?? ''));
        if ($nationality === '') {
            return null;
        }

        if (str_contains(mb_strtolower($nationality), 'سعود') || str_contains(strtolower($nationality), 'saudi')) {
            return self::CATEGORY_SAUDI;
        }

        return self::CATEGORY_FOREIGN;
    }

    /**
     * Apply mutually exclusive beneficiary category scope on an Employee query.
     * Reuses Employee::scopeSaudi() / scopeForeign() with owner & conflict exclusions
     * without modifying the global scopes used outside the payroll module.
     */
    public static function applyScope(Builder $query, string $category): Builder
    {
        $category = static::assertValid($category);

        if ($category === self::CATEGORY_OWNER) {
            return $query->whereHas('user', fn (Builder $u) => $u->where('user_type', UserType::OWNER));
        }

        if ($category === self::CATEGORY_FOREIGN) {
            return $query
                ->foreign()
                ->whereDoesntHave('user', fn (Builder $u) => $u->whereIn('user_type', [
                    UserType::OWNER,
                    UserType::SAUDI_EMPLOYEE,
                    UserType::EMPLOYEE,
                ]))
                ->where(fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->where('user_type', UserType::FOREIGN_EMPLOYEE))
                    ->orWhereHas('details', fn (Builder $d) => $d->whereRaw("TRIM(nationality) <> ''")));
        }

        // CATEGORY_SAUDI (non-owner Saudi employees)
        return $query
            ->saudi()
            ->whereDoesntHave('user', fn (Builder $u) => $u->whereIn('user_type', [
                UserType::OWNER,
                UserType::FOREIGN_EMPLOYEE,
            ]));
    }
}
