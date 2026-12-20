<?php

namespace App\Policies;

use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Services\Financial\FinancialSurplusRefundService;

class TreasuryTransactionPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public static function isGloballyHardDenied(string $ability, mixed $subject): bool
    {
        $subjectClass = is_object($subject) ? $subject::class : (is_string($subject) ? $subject : null);

        if ($subjectClass === TreasuryTransaction::class && in_array($ability, ['delete', 'deleteAny'], true)) {
            return true;
        }

        if ($subject instanceof TreasuryTransaction
            && $ability === 'update'
            && ($subject->metadata['source'] ?? null) === FinancialSurplusRefundService::TREASURY_SOURCE) {
            return true;
        }

        return false;
    }

    public function before(User $user, string $ability, mixed $record = null): ?bool
    {
        if (self::isGloballyHardDenied($ability, $record ?? TreasuryTransaction::class)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return null;
    }

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_treasury_transaction');
    }

    public function view(User $user, TreasuryTransaction $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_treasury_transaction', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_treasury_transaction');
    }

    public function update(User $user, TreasuryTransaction $model): bool
    {
        if (($model->metadata['source'] ?? null) === FinancialSurplusRefundService::TREASURY_SOURCE) {
            return false;
        }

        return $this->allowsCompanyAction($user, 'update_treasury_transaction', $model);
    }

    public function delete(User $user, TreasuryTransaction $model): bool
    {
        // return $user->can('delete_treasury_transaction');
        return false;
    }

    public function deleteAny(User $user): bool
    {
        // return $user->can('delete_treasury_transaction');
        return false;
    }
}
