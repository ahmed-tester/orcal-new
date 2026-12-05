<?php

namespace App\Services\Offers;

use App\Models\Company;
use App\Models\ContractCategory;
use App\Models\Offer;
use App\Models\User;
use App\Services\CompanyFormService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class ContractCategoryService
{
    /**
     * Fields editable from the contract category quick-manage forms.
     *
     * @var array<int, string>
     */
    public const EDITABLE_FIELDS = ['company_id', 'name', 'sort_order', 'is_active', 'default_template'];

    /**
     * Per-request cache of loaded contract categories keyed by ID.
     *
     * @var array<int, ?ContractCategory>
     */
    private static array $cache = [];

    /**
     * @return array<int, string>
     */
    public static function optionsForCompany(
        mixed $companyId,
        bool $onlyActive = true,
        ?int $includeId = null,
        ?User $user = null,
    ): array {
        $user ??= auth()->user();

        if ($user === null) {
            return [];
        }

        $query = ContractCategory::query()->where(function ($outer) use ($companyId, $onlyActive, $includeId, $user): void {
            $outer->where(function ($scoped) use ($companyId, $onlyActive, $user): void {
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

                $scoped->when($onlyActive, fn ($q) => $q->where('is_active', true));
            });

            if ($includeId !== null) {
                $outer->orWhere('id', $includeId);
            }
        });

        return $query
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    public static function defaultCategoryId(mixed $companyId = null, ?User $user = null): ?int
    {
        $options = static::optionsForCompany($companyId, onlyActive: true, includeId: null, user: $user);
        if ($options === []) {
            return null;
        }

        $optionIds = array_keys($options);

        $quotationId = ContractCategory::query()
            ->whereIn('id', $optionIds)
            ->where('code', ContractCategory::PROTECTED_QUOTATION_CODE)
            ->value('id');

        return $quotationId !== null ? (int) $quotationId : (int) $optionIds[0];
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

    public static function isSelectableForCompany(
        ContractCategory $category,
        mixed $companyId,
        ?int $savedId = null,
    ): bool {
        if ($savedId !== null && (int) $category->id === $savedId) {
            return true;
        }

        if (! $category->is_active) {
            return false;
        }

        if ($category->company_id === null || blank($companyId)) {
            return true;
        }

        return (int) $category->company_id === (int) $companyId;
    }

    public static function isValidSelectionForOffer(
        mixed $categoryId,
        mixed $companyId,
        ?int $savedId = null,
        ?User $user = null,
    ): bool {
        if (blank($categoryId)) {
            return false;
        }

        $user ??= auth()->user();
        if ($user === null) {
            return false;
        }

        $category = static::load((int) $categoryId);
        if ($category === null) {
            return false;
        }

        if ($savedId !== null && (int) $category->id === $savedId) {
            return true;
        }

        if (
            $category->company_id !== null
            && ! $user->isSuperAdmin()
            && ! in_array((int) $category->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true)
        ) {
            return false;
        }

        return static::isSelectableForCompany($category, $companyId);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function create(array $data, ?Offer $offer = null): ContractCategory
    {
        if (! static::canCreate($offer)) {
            throw new AuthorizationException;
        }

        $companyId = static::assertCompanyAllowed($data['company_id'] ?? null);
        $category = ContractCategory::create(static::normalize($data, $companyId));
        static::$cache[$category->id] = $category;

        return $category;
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function update(ContractCategory $category, array $data, ?Offer $offer = null): ContractCategory
    {
        if (! static::canUpdate($category, $offer)) {
            throw new AuthorizationException;
        }

        $merged = array_replace(static::formData($category), Arr::only($data, static::EDITABLE_FIELDS));
        $companyId = static::assertCompanyAllowed($merged['company_id'] ?? null);

        try {
            $category->update(static::normalize($merged, $companyId));
        } catch (ValidationException $e) {
            $category->refresh();

            throw $e;
        }

        static::$cache[$category->id] = $category;

        return $category;
    }

    /**
     * Enforce QUOTATION protection and linked-offer company compatibility on every update path.
     *
     * @throws ValidationException
     */
    public static function assertUpdateCompatible(ContractCategory $category): void
    {
        $originalCode = strtoupper((string) $category->getOriginal('code'));
        $originalCompanyId = $category->getOriginal('company_id');
        $newCompanyId = $category->company_id !== null ? (int) $category->company_id : null;
        $currentCompanyId = $originalCompanyId !== null ? (int) $originalCompanyId : null;

        if ($originalCode === ContractCategory::PROTECTED_QUOTATION_CODE) {
            $newCode = strtoupper((string) $category->code);
            if ($newCode !== ContractCategory::PROTECTED_QUOTATION_CODE) {
                throw ValidationException::withMessages([
                    'code' => __('contract_categories.quick_actions.quotation_code_protected'),
                ]);
            }

            if (! (bool) $category->is_active) {
                throw ValidationException::withMessages([
                    'is_active' => __('contract_categories.quick_actions.quotation_cannot_disable'),
                ]);
            }

            if ($currentCompanyId === null && $newCompanyId !== null) {
                throw ValidationException::withMessages([
                    'company_id' => __('contract_categories.quick_actions.quotation_company_protected'),
                ]);
            }
        }

        if ($newCompanyId !== null && $newCompanyId !== $currentCompanyId) {
            $hasIncompatible = $category->offers()
                ->where(function ($query) use ($newCompanyId): void {
                    $query->whereNull('company_id')
                        ->orWhere('company_id', '!=', $newCompanyId);
                })
                ->exists();

            if ($hasIncompatible) {
                throw ValidationException::withMessages([
                    'company_id' => __('contract_categories.quick_actions.company_change_conflicts'),
                ]);
            }
        }
    }

    /**
     * Prevent deleting the protected QUOTATION category or any category linked to existing offers.
     *
     * @throws ValidationException
     */
    public static function assertDeletable(ContractCategory $category): void
    {
        if ($category->isProtectedQuotation()) {
            throw ValidationException::withMessages([
                'name' => __('contract_categories.quick_actions.quotation_cannot_delete'),
            ]);
        }

        if ($category->offers()->exists()) {
            throw ValidationException::withMessages([
                'name' => __('contract_categories.quick_actions.category_has_offers'),
            ]);
        }
    }

    public static function findEditable(mixed $categoryId, ?Offer $offer = null): ?ContractCategory
    {
        if (blank($categoryId)) {
            return null;
        }

        $category = static::load((int) $categoryId);

        return $category !== null && static::canUpdate($category, $offer) ? $category : null;
    }

    /**
     * @throws AuthorizationException
     */
    public static function findEditableOrFail(mixed $categoryId, ?Offer $offer = null): ContractCategory
    {
        return static::findEditable($categoryId, $offer) ?? throw new AuthorizationException;
    }

    /**
     * @return array<string, mixed>
     */
    public static function formData(ContractCategory $category): array
    {
        return Arr::only($category->attributesToArray(), static::EDITABLE_FIELDS);
    }

    public static function canManageGlobal(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && $user->isSuperAdmin();
    }

    public static function canCreate(?Offer $offer = null): bool
    {
        $user = auth()->user();

        if ($user === null || ! static::canUseOfferForm($user, $offer) || ! $user->can('create', ContractCategory::class)) {
            return false;
        }

        return static::canManageGlobal($user) || CompanyFormService::getAuthorizedCompanyIds($user) !== [];
    }

    public static function canUpdate(ContractCategory $category, ?Offer $offer = null): bool
    {
        $user = auth()->user();

        if ($user === null || ! static::canUseOfferForm($user, $offer) || ! $user->can('update', $category)) {
            return false;
        }

        if ($category->company_id === null) {
            return static::canManageGlobal($user);
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return in_array((int) $category->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true);
    }

    public static function clearCache(): void
    {
        static::$cache = [];
    }

    private static function canUseOfferForm(User $user, ?Offer $offer): bool
    {
        return $user->can('viewAny', Offer::class)
            && ($offer ? $user->can('update', $offer) : $user->can('create', Offer::class));
    }

    private static function load(int $id): ?ContractCategory
    {
        if (! array_key_exists($id, static::$cache)) {
            static::$cache[$id] = ContractCategory::find($id);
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
                'company_id' => __('contract_categories.quick_actions.invalid_company'),
            ]);
        }

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalize(array $data, ?int $companyId): array
    {
        $template = isset($data['default_template']) ? trim((string) $data['default_template']) : null;

        return [
            'company_id' => $companyId,
            'name' => trim((string) ($data['name'] ?? '')),
            'sort_order' => max(0, (int) ($data['sort_order'] ?? 0)),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'default_template' => $template !== '' ? $template : null,
        ];
    }
}
