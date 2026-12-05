<?php

namespace App\Services\Installments;

use App\Enums\GeneralStatus;
use App\Enums\InstallmentCategory;
use App\Models\Company;
use App\Models\Installment;
use App\Models\InstallmentType;
use App\Models\User;
use App\Services\CompanyFormService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class InstallmentTypeService
{
    /**
     * Fields editable from the installment type forms.
     *
     * @var array<int, string>
     */
    public const EDITABLE_FIELDS = ['company_id', 'category', 'name', 'status'];

    /**
     * Per-request cache of loaded installment types keyed by ID.
     *
     * @var array<int, ?InstallmentType>
     */
    private static array $cache = [];

    /**
     * @return array<int, string>
     */
    public static function allowedCategoriesForTransaction(string $transactionType): array
    {
        return $transactionType === 'advance'
            ? [InstallmentCategory::ADVANCES->value]
            : [InstallmentCategory::DEBTS->value, InstallmentCategory::OTHERS->value];
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function optionsForTransaction(
        string $transactionType,
        mixed $companyId,
        bool $onlyActive = true,
        ?int $includeId = null,
        ?User $user = null,
    ): array {
        $user ??= auth()->user();

        if ($user === null) {
            return [];
        }

        $query = InstallmentType::query()->where(function ($outer) use ($transactionType, $companyId, $onlyActive, $includeId, $user): void {
            $outer->where(function ($scoped) use ($transactionType, $companyId, $onlyActive, $user): void {
                $scoped->whereIn('category', static::allowedCategoriesForTransaction($transactionType));

                if (filled($companyId)) {
                    $cid = (int) $companyId;

                    if (! $user->isSuperAdmin() && ! in_array($cid, CompanyFormService::getAuthorizedCompanyIds($user), true)) {
                        $scoped->whereRaw('1 = 0');

                        return;
                    }

                    $scoped->where(function ($q) use ($cid): void {
                        $q->where('company_id', $cid)
                            ->orWhereNull('company_id');
                    });
                } elseif (! $user->isSuperAdmin()) {
                    $authorizedIds = CompanyFormService::getAuthorizedCompanyIds($user);

                    $scoped->where(function ($q) use ($authorizedIds): void {
                        $q->whereIn('company_id', ! empty($authorizedIds) ? $authorizedIds : [0])
                            ->orWhereNull('company_id');
                    });
                }

                $scoped->when($onlyActive, fn ($q) => $q->where('status', GeneralStatus::ACTIVE->value));
            });

            if ($includeId !== null) {
                $outer->orWhere('id', $includeId);
            }
        });

        $grouped = [];
        foreach ($query->orderBy('name')->get() as $item) {
            $categoryLabel = $item->category instanceof InstallmentCategory
                ? $item->category->getLabel()
                : __('finance.payment_collection_items.categories.other');

            $grouped[$categoryLabel][$item->id] = $item->name;
        }

        return $grouped;
    }

    /**
     * @return array<int, string>
     */
    public static function companySelectOptions(?User $user = null): array
    {
        $user ??= auth()->user();

        if ($user === null) {
            return [];
        }

        $query = Company::query()->orderBy('trade_name');

        if (! $user->isSuperAdmin()) {
            $authorizedIds = CompanyFormService::getAuthorizedCompanyIds($user);

            if ($authorizedIds === []) {
                return [];
            }

            $query->whereIn('id', $authorizedIds);
        }

        return $query->pluck('trade_name', 'id')->all();
    }

    public static function isSelectableForTransaction(
        InstallmentType $type,
        string $transactionType,
        mixed $companyId,
        ?int $savedId = null,
    ): bool {
        if ($savedId !== null && (int) $type->id === $savedId) {
            return true;
        }

        if ($type->status !== GeneralStatus::ACTIVE) {
            return false;
        }

        $categoryValue = $type->category instanceof InstallmentCategory
            ? $type->category->value
            : (string) $type->category;

        if (! in_array($categoryValue, static::allowedCategoriesForTransaction($transactionType), true)) {
            return false;
        }

        if ($type->company_id === null || blank($companyId)) {
            return true;
        }

        return (int) $type->company_id === (int) $companyId;
    }

    public static function isValidSelectionForInstallment(
        mixed $typeId,
        string $transactionType,
        mixed $companyId,
        ?int $savedId = null,
        ?User $user = null,
    ): bool {
        if (blank($typeId)) {
            return true;
        }

        $user ??= auth()->user();
        if ($user === null) {
            return false;
        }

        $type = static::load((int) $typeId);
        if ($type === null) {
            return false;
        }

        if ($savedId !== null && (int) $type->id === $savedId) {
            return true;
        }

        if (
            $type->company_id !== null
            && ! $user->isSuperAdmin()
            && ! in_array((int) $type->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true)
        ) {
            return false;
        }

        return static::isSelectableForTransaction($type, $transactionType, $companyId);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function create(array $data, ?Installment $installment = null): InstallmentType
    {
        if (! static::canCreate($installment)) {
            throw new AuthorizationException;
        }

        $companyId = static::assertCompanyAllowed($data['company_id'] ?? null);
        $type = InstallmentType::create(static::normalize($data, $companyId));
        static::$cache[$type->id] = $type;

        return $type;
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function update(InstallmentType $type, array $data, ?Installment $installment = null): InstallmentType
    {
        if (! static::canUpdate($type, $installment)) {
            throw new AuthorizationException;
        }

        $merged = array_replace(static::formData($type), $data);
        $companyId = static::assertCompanyAllowed($merged['company_id'] ?? null);
        $normalized = static::normalize($merged, $companyId);

        try {
            $type->update($normalized);
        } catch (ValidationException $e) {
            $type->refresh();

            throw $e;
        }

        static::$cache[$type->id] = $type;

        return $type;
    }

    public static function findEditable(mixed $typeId, ?Installment $installment = null): ?InstallmentType
    {
        if (blank($typeId)) {
            return null;
        }

        $type = static::load((int) $typeId);

        return $type !== null && static::canUpdate($type, $installment) ? $type : null;
    }

    /**
     * @throws AuthorizationException
     */
    public static function findEditableOrFail(mixed $typeId, ?Installment $installment = null): InstallmentType
    {
        return static::findEditable($typeId, $installment) ?? throw new AuthorizationException;
    }

    /**
     * @return array<string, mixed>
     */
    public static function formData(InstallmentType $type): array
    {
        return Arr::only($type->attributesToArray(), static::EDITABLE_FIELDS);
    }

    public static function canManageGlobal(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && $user->isSuperAdmin();
    }

    public static function canCreate(?Installment $installment = null): bool
    {
        $user = auth()->user();

        if ($user === null || ! static::canUseInstallmentForm($user, $installment) || ! $user->can('create', InstallmentType::class)) {
            return false;
        }

        return static::canManageGlobal($user) || CompanyFormService::getAuthorizedCompanyIds($user) !== [];
    }

    public static function canUpdate(InstallmentType $type, ?Installment $installment = null): bool
    {
        $user = auth()->user();

        if ($user === null || ! static::canUseInstallmentForm($user, $installment) || ! $user->can('update', $type)) {
            return false;
        }

        if ($type->company_id === null) {
            return static::canManageGlobal($user);
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return in_array((int) $type->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true);
    }

    public static function clearCache(): void
    {
        static::$cache = [];
    }

    private static function canUseInstallmentForm(User $user, ?Installment $installment): bool
    {
        return $user->can('viewAny', Installment::class)
            && ($installment ? $user->can('update', $installment) : $user->can('create', Installment::class));
    }

    private static function load(int $id): ?InstallmentType
    {
        if (! array_key_exists($id, static::$cache)) {
            static::$cache[$id] = InstallmentType::find($id);
        }

        return static::$cache[$id];
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private static function assertCompanyAllowed(mixed $companyId, ?User $user = null): ?int
    {
        $user ??= auth()->user();

        if (blank($companyId)) {
            if (! static::canManageGlobal($user)) {
                throw new AuthorizationException;
            }

            return null;
        }

        $id = (int) $companyId;

        if ($user === null || (! $user->isSuperAdmin() && ! in_array($id, CompanyFormService::getAuthorizedCompanyIds($user), true))) {
            throw new AuthorizationException;
        }

        if (! Company::whereKey($id)->exists()) {
            throw ValidationException::withMessages([
                'company_id' => __('finance.installment_types.quick_actions.invalid_company'),
            ]);
        }

        return $id;
    }

    /**
     * Enforce company and category compatibility with linked installments on every update path.
     *
     * @throws ValidationException
     */
    public static function assertCompatibleWithLinkedInstallments(InstallmentType $type): void
    {
        $originalCompanyId = $type->getOriginal('company_id');
        $newCompanyId = $type->company_id !== null ? (int) $type->company_id : null;
        $currentCompanyId = $originalCompanyId !== null ? (int) $originalCompanyId : null;

        if ($newCompanyId !== null && $newCompanyId !== $currentCompanyId) {
            $hasIncompatible = $type->installments()
                ->where(function ($query) use ($newCompanyId): void {
                    $query->whereNotNull('company_id')
                        ->where('company_id', '!=', $newCompanyId);
                })
                ->exists();

            if ($hasIncompatible) {
                throw ValidationException::withMessages([
                    'company_id' => __('finance.installment_types.quick_actions.company_change_conflicts'),
                ]);
            }
        }

        $originalCategory = $type->getOriginal('category');
        $currentCategory = $originalCategory instanceof InstallmentCategory
            ? $originalCategory->value
            : (string) $originalCategory;

        $newCategory = $type->category instanceof InstallmentCategory
            ? $type->category->value
            : (string) $type->category;

        $wasAdvance = $currentCategory === InstallmentCategory::ADVANCES->value;
        $isAdvance = $newCategory === InstallmentCategory::ADVANCES->value;

        if ($wasAdvance !== $isAdvance) {
            $incompatibleTransactionType = $isAdvance ? 'installment' : 'advance';

            if ($type->installments()->where('transaction_type', $incompatibleTransactionType)->exists()) {
                throw ValidationException::withMessages([
                    'category' => __('finance.installment_types.quick_actions.category_change_conflicts'),
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalize(array $data, ?int $companyId): array
    {
        $rawCategory = $data['category'] ?? InstallmentCategory::ADVANCES->value;
        $category = $rawCategory instanceof InstallmentCategory
            ? $rawCategory->value
            : (InstallmentCategory::tryFrom((string) $rawCategory)?->value ?? InstallmentCategory::OTHERS->value);

        $rawStatus = $data['status'] ?? GeneralStatus::ACTIVE->value;
        $status = $rawStatus instanceof GeneralStatus
            ? $rawStatus->value
            : (GeneralStatus::tryFrom((string) $rawStatus)?->value ?? GeneralStatus::ACTIVE->value);

        return [
            'company_id' => $companyId,
            'category' => $category,
            'name' => trim((string) ($data['name'] ?? '')),
            'status' => $status,
        ];
    }
}
