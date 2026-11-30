<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Directives\Directive;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class OwnerAuthorizationService
{
    /**
     * Stack of spl_object_id values for non-owned model records currently being authorized.
     *
     * @var list<int>
     */
    protected static array $nonOwnedSubjectStack = [];

    /**
     * Gate::before hook that preserves full bypass for Super Admins and limits
     * Owner bypass strictly to records belonging to companies the user actually owns.
     *
     * @param  array<int, mixed>  $arguments
     */
    public static function beforeGate(mixed $user, string $ability, array $arguments = []): ?bool
    {
        if (! $user instanceof User) {
            return null;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->isOwner()) {
            return null;
        }

        // While evaluating a policy for a non-owned record, do not grant owner bypass
        // to nested permission checks (e.g. $user->can('delete_company')).
        if (static::$nonOwnedSubjectStack !== []) {
            return null;
        }

        $subject = $arguments[0] ?? null;
        if ($subject instanceof Model && ! static::shouldGrantOwnerBypassForRecord($user, $subject)) {
            static::$nonOwnedSubjectStack[] = spl_object_id($subject);

            return null;
        }

        return true;
    }

    /**
     * Gate::after hook that pops the non-owned record context once authorization finishes.
     *
     * @param  array<int, mixed>  $arguments
     */
    public static function afterGate(mixed $user, string $ability, ?bool $result, array $arguments = []): void
    {
        if (static::$nonOwnedSubjectStack === []) {
            return;
        }

        $subject = $arguments[0] ?? null;
        if ($subject instanceof Model && end(static::$nonOwnedSubjectStack) === spl_object_id($subject)) {
            array_pop(static::$nonOwnedSubjectStack);
        }
    }

    /**
     * Determine whether an owner should receive automatic bypass for the given model record.
     */
    public static function shouldGrantOwnerBypassForRecord(User $user, Model $record): bool
    {
        if ($record instanceof Directive) {
            if ((int) $record->created_by === (int) $user->id) {
                return true;
            }

            $ownedCompanyIds = array_map('intval', $user->getOwnedCompanyIds());
            if ($ownedCompanyIds === []) {
                return false;
            }

            return $record->recipients()->exists()
                && ! $record->recipients()
                    ->whereHas('employee', fn ($emp) => $emp->whereNotIn('company_id', $ownedCompanyIds))
                    ->exists();
        }

        $recordCompanyId = static::resolveRecordCompanyId($record);

        if ($recordCompanyId !== null) {
            return $user->ownsCompany($recordCompanyId);
        }

        return true;
    }

    /**
     * Resolve the owning company ID for a model record if applicable.
     */
    public static function resolveRecordCompanyId(Model $record): ?int
    {
        if ($record instanceof Company) {
            $id = $record->getKey();

            return is_numeric($id) ? (int) $id : null;
        }

        $companyId = $record->getAttribute('company_id');
        if (is_numeric($companyId)) {
            return (int) $companyId;
        }

        if (method_exists($record, 'employee')) {
            $employee = $record->relationLoaded('employee')
                ? $record->getRelation('employee')
                : $record->employee()->select('id', 'company_id')->first();

            if ($employee && is_numeric($employee->company_id)) {
                return (int) $employee->company_id;
            }
        }

        return null;
    }
}
