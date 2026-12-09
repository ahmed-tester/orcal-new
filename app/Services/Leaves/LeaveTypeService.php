<?php

namespace App\Services\Leaves;

use App\Models\LeaveType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;

class LeaveTypeService
{
    /**
     * Fields editable from the leave type forms.
     *
     * @var array<int, string>
     */
    public const EDITABLE_FIELDS = ['name', 'annual_balance', 'status', 'is_paid', 'requires_approval'];

    /**
     * Per-request cache of loaded leave types keyed by ID.
     *
     * @var array<int, ?LeaveType>
     */
    private static array $cache = [];

    /**
     * @throws AuthorizationException
     */
    public static function create(array $data): LeaveType
    {
        if (! static::canCreate()) {
            throw new AuthorizationException;
        }

        $leaveType = LeaveType::create(static::normalize($data));
        static::$cache[$leaveType->id] = $leaveType;

        return $leaveType;
    }

    /**
     * @throws AuthorizationException
     */
    public static function update(LeaveType $leaveType, array $data): LeaveType
    {
        if (! static::canUpdate($leaveType)) {
            throw new AuthorizationException;
        }

        $leaveType->update(static::normalize(array_replace(static::formData($leaveType), $data)));
        static::$cache[$leaveType->id] = $leaveType;
        LeaveBalanceService::clearBalanceCache();

        return $leaveType;
    }

    /**
     * Resolve the leave type the current user may edit, or null.
     */
    public static function findEditable(mixed $leaveTypeId): ?LeaveType
    {
        if (blank($leaveTypeId)) {
            return null;
        }

        $id = (int) $leaveTypeId;

        if (! array_key_exists($id, static::$cache)) {
            static::$cache[$id] = LeaveType::find($id);
        }

        $leaveType = static::$cache[$id];

        return $leaveType !== null && static::canUpdate($leaveType) ? $leaveType : null;
    }

    /**
     * @throws AuthorizationException
     */
    public static function findEditableOrFail(mixed $leaveTypeId): LeaveType
    {
        return static::findEditable($leaveTypeId) ?? throw new AuthorizationException;
    }

    public static function clearCache(): void
    {
        static::$cache = [];
    }

    /**
     * Editable attributes in their form representation (enum casts as raw values).
     *
     * @return array<string, mixed>
     */
    public static function formData(LeaveType $leaveType): array
    {
        return Arr::only($leaveType->attributesToArray(), static::EDITABLE_FIELDS);
    }

    /**
     * Whether the current user may open the leave types management screen from the leaves pages.
     */
    public static function canManage(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->can('viewAny', LeaveType::class) && (
            $user->isSuperAdmin()
            || $user->canAny(['view_any_leave_type', 'create_leave_type', 'update_leave_type', 'delete_leave_type'])
        );
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('create', LeaveType::class) ?? false;
    }

    public static function canUpdate(LeaveType $leaveType): bool
    {
        return auth()->user()?->can('update', $leaveType) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalize(array $data): array
    {
        return [
            'name' => trim((string) ($data['name'] ?? '')),
            'annual_balance' => (int) ($data['annual_balance'] ?? 0),
            'status' => $data['status'] ?? 'active',
            'is_paid' => (bool) ($data['is_paid'] ?? true),
            'requires_approval' => (bool) ($data['requires_approval'] ?? true),
        ];
    }
}
