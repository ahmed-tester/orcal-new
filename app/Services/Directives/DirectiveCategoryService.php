<?php

namespace App\Services\Directives;

use App\Models\Directives\Directive;
use App\Models\Directives\DirectiveCategory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;

class DirectiveCategoryService
{
    /**
     * Fields editable from the directive category forms.
     *
     * @var array<int, string>
     */
    public const EDITABLE_FIELDS = ['name_ar', 'name_en', 'color', 'sort_order', 'is_active'];

    /**
     * Per-request cache of loaded directive categories keyed by ID.
     *
     * @var array<int, ?DirectiveCategory>
     */
    private static array $cache = [];

    /**
     * @throws AuthorizationException
     */
    public static function create(array $data, ?Directive $directive = null): DirectiveCategory
    {
        if (! static::canCreate($directive)) {
            throw new AuthorizationException;
        }

        $category = DirectiveCategory::create(static::normalize($data));
        static::$cache[$category->id] = $category;

        return $category;
    }

    /**
     * @throws AuthorizationException
     */
    public static function update(DirectiveCategory $category, array $data, ?Directive $directive = null): DirectiveCategory
    {
        if (! static::canUpdate($category, $directive)) {
            throw new AuthorizationException;
        }

        $existing = static::formData($category);
        $merged = array_replace($existing, $data);

        if (! array_key_exists('name_en', $data) && $existing['name_en'] === $existing['name_ar']) {
            $merged['name_en'] = $merged['name_ar'];
        }

        $category->update(static::normalize($merged));
        static::$cache[$category->id] = $category;

        return $category;
    }

    /**
     * Resolve the directive category the current user may edit, or null.
     */
    public static function findEditable(mixed $categoryId, ?Directive $directive): ?DirectiveCategory
    {
        if (blank($categoryId)) {
            return null;
        }

        $id = (int) $categoryId;

        if (! array_key_exists($id, static::$cache)) {
            static::$cache[$id] = DirectiveCategory::find($id);
        }

        $category = static::$cache[$id];

        return $category !== null && static::canUpdate($category, $directive) ? $category : null;
    }

    /**
     * @throws AuthorizationException
     */
    public static function findEditableOrFail(mixed $categoryId, ?Directive $directive): DirectiveCategory
    {
        return static::findEditable($categoryId, $directive) ?? throw new AuthorizationException;
    }

    public static function clearCache(): void
    {
        static::$cache = [];
    }

    /**
     * Editable attributes in their form representation.
     *
     * @return array<string, mixed>
     */
    public static function formData(DirectiveCategory $category): array
    {
        return Arr::only($category->attributesToArray(), static::EDITABLE_FIELDS);
    }

    public static function canCreate(?Directive $directive): bool
    {
        return static::canUseDirectiveForm($directive)
            && auth()->user()->can('create', DirectiveCategory::class);
    }

    public static function canUpdate(DirectiveCategory $category, ?Directive $directive): bool
    {
        return static::canUseDirectiveForm($directive)
            && auth()->user()->can('update', $category);
    }

    private static function canUseDirectiveForm(?Directive $directive): bool
    {
        $user = auth()->user();

        return $user !== null && $user->can('viewAny', Directive::class)
            && ($directive ? $user->can('update', $directive) : $user->can('create', Directive::class));
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalize(array $data): array
    {
        $color = (string) ($data['color'] ?? 'info');
        if (! in_array($color, DirectiveCategory::ALLOWED_COLORS, true)) {
            $color = 'info';
        }

        return [
            'name_ar' => trim((string) ($data['name_ar'] ?? '')),
            'name_en' => trim((string) ($data['name_en'] ?? '')),
            'color' => $color,
            'sort_order' => max(0, (int) ($data['sort_order'] ?? 0)),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }
}
