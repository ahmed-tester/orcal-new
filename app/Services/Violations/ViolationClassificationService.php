<?php

namespace App\Services\Violations;

use App\Models\Violation;
use App\Models\ViolationCategory;
use App\Models\ViolationType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class ViolationClassificationService
{
    /**
     * Fields editable from the violation category quick-manage forms.
     *
     * @var array<int, string>
     */
    public const CATEGORY_EDITABLE_FIELDS = ['name', 'sort_order', 'description', 'is_active'];

    /**
     * Fields editable from the violation type quick-manage forms (parent category stays fixed).
     *
     * @var array<int, string>
     */
    public const TYPE_EDITABLE_FIELDS = ['name', 'sort_order', 'is_active', 'description'];

    /**
     * @var array<int, ?ViolationCategory>
     */
    private static array $categoryCache = [];

    /**
     * @var array<int, ?ViolationType>
     */
    private static array $typeCache = [];

    /**
     * @return array<int, string>
     */
    public static function categoryOptions(bool $onlyActive = true, ?int $includeId = null): array
    {
        return ViolationCategory::query()
            ->when($onlyActive, function ($query) use ($includeId): void {
                $query->where(function ($inner) use ($includeId): void {
                    $inner->where('is_active', true);

                    if ($includeId !== null) {
                        $inner->orWhere('id', $includeId);
                    }
                });
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function typeOptions(mixed $categoryId, bool $onlyActive = true, ?int $includeId = null): array
    {
        if (blank($categoryId)) {
            return [];
        }

        return ViolationType::query()
            ->where('violation_category_id', (int) $categoryId)
            ->when($onlyActive, function ($query) use ($includeId): void {
                $query->where(function ($inner) use ($includeId): void {
                    $inner->where('is_active', true);

                    if ($includeId !== null) {
                        $inner->orWhere('id', $includeId);
                    }
                });
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    public static function typeBelongsToCategory(mixed $typeId, mixed $categoryId): bool
    {
        if (blank($typeId) || blank($categoryId)) {
            return false;
        }

        $type = static::loadType((int) $typeId);

        return $type !== null && (int) $type->violation_category_id === (int) $categoryId;
    }

    /**
     * @throws AuthorizationException
     */
    public static function createCategory(array $data, ?Violation $violation = null): ViolationCategory
    {
        if (! static::canCreateCategory($violation)) {
            throw new AuthorizationException;
        }

        $category = ViolationCategory::create(static::normalizeCategory($data));
        static::$categoryCache[$category->id] = $category;

        return $category;
    }

    /**
     * @throws AuthorizationException
     */
    public static function updateCategory(ViolationCategory $category, array $data, ?Violation $violation = null): ViolationCategory
    {
        if (! static::canUpdateCategory($category, $violation)) {
            throw new AuthorizationException;
        }

        $merged = array_replace(static::categoryFormData($category), $data);
        $category->update(static::normalizeCategory($merged));
        static::$categoryCache[$category->id] = $category;

        return $category;
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function createType(mixed $categoryId, array $data, ?Violation $violation = null): ViolationType
    {
        if (! static::canCreateType($violation)) {
            throw new AuthorizationException;
        }

        $category = blank($categoryId) ? null : static::loadCategory((int) $categoryId);
        if ($category === null) {
            throw ValidationException::withMessages([
                'violation_category_id' => __('violations.quick_actions.select_category_first'),
            ]);
        }

        $type = ViolationType::create([
            'violation_category_id' => $category->id,
            ...static::normalizeType($data),
        ]);
        static::$typeCache[$type->id] = $type;

        return $type;
    }

    /**
     * @throws AuthorizationException
     */
    public static function updateType(ViolationType $type, array $data, ?Violation $violation = null): ViolationType
    {
        if (! static::canUpdateType($type, $violation)) {
            throw new AuthorizationException;
        }

        $merged = array_replace(static::typeFormData($type), Arr::only($data, static::TYPE_EDITABLE_FIELDS));
        $type->update(static::normalizeType($merged));
        static::$typeCache[$type->id] = $type;

        return $type;
    }

    public static function findEditableCategory(mixed $categoryId, ?Violation $violation): ?ViolationCategory
    {
        if (blank($categoryId)) {
            return null;
        }

        $category = static::loadCategory((int) $categoryId);

        return $category !== null && static::canUpdateCategory($category, $violation) ? $category : null;
    }

    /**
     * @throws AuthorizationException
     */
    public static function findEditableCategoryOrFail(mixed $categoryId, ?Violation $violation): ViolationCategory
    {
        return static::findEditableCategory($categoryId, $violation) ?? throw new AuthorizationException;
    }

    public static function findEditableType(mixed $typeId, mixed $expectedCategoryId, ?Violation $violation): ?ViolationType
    {
        if (blank($typeId) || blank($expectedCategoryId)) {
            return null;
        }

        $type = static::loadType((int) $typeId);

        if ($type === null || ! static::canUpdateType($type, $violation)) {
            return null;
        }

        if ((int) $type->violation_category_id !== (int) $expectedCategoryId) {
            return null;
        }

        return $type;
    }

    /**
     * @throws AuthorizationException
     */
    public static function findEditableTypeOrFail(mixed $typeId, mixed $expectedCategoryId, ?Violation $violation): ViolationType
    {
        return static::findEditableType($typeId, $expectedCategoryId, $violation) ?? throw new AuthorizationException;
    }

    /**
     * @return array<string, mixed>
     */
    public static function categoryFormData(ViolationCategory $category): array
    {
        return Arr::only($category->attributesToArray(), static::CATEGORY_EDITABLE_FIELDS);
    }

    /**
     * @return array<string, mixed>
     */
    public static function typeFormData(ViolationType $type): array
    {
        return Arr::only($type->attributesToArray(), static::TYPE_EDITABLE_FIELDS);
    }

    public static function canCreateCategory(?Violation $violation): bool
    {
        return static::canUseViolationForm($violation)
            && auth()->user()->can('create', ViolationCategory::class);
    }

    public static function canUpdateCategory(ViolationCategory $category, ?Violation $violation): bool
    {
        return static::canUseViolationForm($violation)
            && auth()->user()->can('update', $category);
    }

    private static function canCreateType(?Violation $violation): bool
    {
        return static::canUseViolationForm($violation)
            && auth()->user()->can('create', ViolationType::class);
    }

    public static function canCreateTypeForCategory(mixed $categoryId, ?Violation $violation): bool
    {
        return filled($categoryId)
            && static::canCreateType($violation)
            && static::loadCategory((int) $categoryId) !== null;
    }

    public static function canUpdateType(ViolationType $type, ?Violation $violation): bool
    {
        return static::canUseViolationForm($violation)
            && auth()->user()->can('update', $type);
    }

    private static function canUseViolationForm(?Violation $violation): bool
    {
        $user = auth()->user();

        return $user !== null && $user->can('viewAny', Violation::class)
            && ($violation ? $user->can('update', $violation) : $user->can('create', Violation::class));
    }

    public static function clearCache(): void
    {
        static::$categoryCache = [];
        static::$typeCache = [];
    }

    private static function loadCategory(int $id): ?ViolationCategory
    {
        if (! array_key_exists($id, static::$categoryCache)) {
            static::$categoryCache[$id] = ViolationCategory::find($id);
        }

        return static::$categoryCache[$id];
    }

    private static function loadType(int $id): ?ViolationType
    {
        if (! array_key_exists($id, static::$typeCache)) {
            static::$typeCache[$id] = ViolationType::find($id);
        }

        return static::$typeCache[$id];
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizeCategory(array $data): array
    {
        $description = isset($data['description']) ? trim((string) $data['description']) : null;

        return [
            'name' => trim((string) ($data['name'] ?? '')),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'description' => $description !== '' ? $description : null,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizeType(array $data): array
    {
        $description = isset($data['description']) ? trim((string) $data['description']) : null;

        return [
            'name' => trim((string) ($data['name'] ?? '')),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'description' => $description !== '' ? $description : null,
        ];
    }
}
