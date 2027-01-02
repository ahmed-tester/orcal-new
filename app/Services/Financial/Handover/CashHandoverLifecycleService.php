<?php

namespace App\Services\Financial\Handover;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialHandoverStatus;
use App\Models\CashHandover;
use App\Models\FinancialReceipt;
use App\Models\UnifiedSuspenseAmount;
use App\Models\User;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Operations\OperationsNotificationService;
use App\Services\Payroll\PayrollCollectionHandoverService;
use App\Services\ServiceTransactions\ServiceFinancialWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashHandoverLifecycleService
{
    public static function reject(CashHandover $handover, string $reason, ?User $user = null): CashHandover
    {
        $user = ServiceFinancialWorkflowService::authorizeRecord($handover, 'confirm_cash_handover', $user);

        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => __('financial.errors.rejection_reason_required'),
            ]);
        }

        $transitioned = false;

        $handover = DB::transaction(function () use ($handover, $reason, $user, &$transitioned): CashHandover {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $locked = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();

            ServiceFinancialWorkflowService::authorizeRecord($locked, 'confirm_cash_handover', $user);

            if ($locked->status === FinancialHandoverStatus::REJECTED) {
                return $locked;
            }

            if ($locked->status !== FinancialHandoverStatus::SUBMITTED) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.handover_not_submitted'),
                ]);
            }

            $meta = $locked->metadata ?? [];
            $meta['rejected_by'] = $user->id;
            $meta['rejected_at'] = now()->toDateTimeString();

            $locked->update([
                'status' => FinancialHandoverStatus::REJECTED->value,
                'rejection_reason' => $reason,
                'metadata' => $meta,
            ]);

            CashHandoverAuditService::audit($locked, 'financial_cash_handover_rejected', $user->id);

            $transitioned = true;

            return $locked;
        });

        if ($transitioned) {
            $actorId = $user->id;
            DB::afterCommit(function () use ($handover, $reason, $actorId): void {
                OperationsNotificationService::notifyCashHandoverRejected($handover, $reason, $actorId);
            });
        }

        return $handover->refresh();
    }

    public static function cancel(CashHandover $handover, ?User $user = null, ?string $reason = null): CashHandover
    {
        $user = ServiceFinancialWorkflowService::authorizeRecord($handover, 'request_cash_handover', $user);

        if (! $user->isSuperAdmin() && (int) $handover->requested_by !== (int) $user->id) {
            throw new AuthorizationException(__('financial.errors.only_requester_can_cancel'));
        }

        $handover = DB::transaction(function () use ($handover, $user, $reason): CashHandover {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $locked = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();

            ServiceFinancialWorkflowService::authorizeRecord($locked, 'request_cash_handover', $user);

            if (! $user->isSuperAdmin() && (int) $locked->requested_by !== (int) $user->id) {
                throw new AuthorizationException(__('financial.errors.only_requester_can_cancel'));
            }

            if ($locked->status === FinancialHandoverStatus::CANCELLED) {
                return $locked;
            }

            if ($locked->status !== FinancialHandoverStatus::SUBMITTED) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.handover_not_submitted'),
                ]);
            }

            $meta = $locked->metadata ?? [];
            $meta['cancelled_by'] = $user->id;
            $meta['cancelled_at'] = now()->toDateTimeString();
            $meta['cancel_reason'] = $reason;

            $locked->update([
                'status' => FinancialHandoverStatus::CANCELLED->value,
                'metadata' => $meta,
            ]);

            return $locked;
        });

        return $handover->refresh();
    }

    /**
     * Approved reversal of a confirmed handover: opposite treasury movement,
     * custody returns to the collector.
     */
    public static function reverse(
        CashHandover $handover,
        string $reason,
        ?User $user = null,
        bool $suppressSideEffects = false,
    ): CashHandover {
        $user = ServiceFinancialWorkflowService::authorizeRecord($handover, 'confirm_cash_handover', $user);

        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => __('financial.errors.reversal_reason_required'),
            ]);
        }

        $transitioned = false;

        $handover = DB::transaction(function () use ($handover, $reason, $user, $suppressSideEffects, &$transitioned): CashHandover {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $locked = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();

            ServiceFinancialWorkflowService::authorizeRecord($locked, 'confirm_cash_handover', $user);

            if (! empty($locked->metadata['reversed_at'])) {
                return $locked;
            }

            if ($locked->status !== FinancialHandoverStatus::CONFIRMED) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.only_confirmed_handover_can_be_reversed'),
                ]);
            }

            $receipts = static::lockReversibleReceipts($locked, $user);
            static::cancelAssociatedSuspense($locked);

            $amount = round((float) $locked->total_confirmed_amount + (float) ($locked->metadata['extra_amount'] ?? 0), 2);
            $reversal = FinancialTreasuryService::post(
                companyId: (int) $locked->company_id,
                direction: FinancialCashDirection::OUTGOING,
                amount: $amount,
                description: __('financial.descriptions.handover_reversed', ['number' => $locked->handover_number]),
                metadata: [
                    'source' => 'cash_handover_reversal',
                    'cash_handover_id' => $locked->id,
                    'reversal_of_treasury_transaction_id' => $locked->treasury_transaction_id,
                ],
                executedByEmployeeId: $locked->delivered_by_employee_id,
                category: CashHandoverAuditService::resolveCategory($locked, $receipts->first()?->source_type),
            );

            $meta = $locked->metadata ?? [];
            $meta['reversed_at'] = now()->toDateTimeString();
            $meta['reversed_by'] = $user->id;
            $meta['reversal_reason'] = $reason;
            $meta['reversal_treasury_transaction_id'] = $reversal->id;

            $locked->update([
                'status' => FinancialHandoverStatus::REVERSED->value,
                'metadata' => $meta,
            ]);

            if (! $suppressSideEffects) {
                CashHandoverAuditService::syncAffectedTransactions($locked);
                CashHandoverAuditService::audit($locked, 'financial_cash_handover_reversed', $user->id);
            }

            $transitioned = true;

            return $locked;
        });

        if ($transitioned && ! $suppressSideEffects) {
            $actorId = $user->id;
            DB::afterCommit(function () use ($handover, $reason, $actorId): void {
                OperationsNotificationService::notifyCashHandoverReversed($handover, $reason, $actorId);
            });
        }

        return $handover->refresh();
    }

    /**
     * @return Collection<int, FinancialReceipt>
     */
    private static function lockReversibleReceipts(CashHandover $locked, User $user): Collection
    {
        if (PayrollCollectionHandoverService::containsPayrollCollection($locked)) {
            $allItems = $locked->items()->orderBy('id')->lockForUpdate()->get();
            $allReceipts = FinancialReceipt::whereIn('id', $allItems->pluck('financial_receipt_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            PayrollCollectionHandoverService::validateStoredContext($locked, $allReceipts, $allItems->count());
            ServiceFinancialWorkflowService::authorizeRecord($locked, 'confirm_cash_handover', $user);
            $receipts = $allReceipts->whereIn('id', $allItems->where('confirmed_amount', '>', 0)->pluck('financial_receipt_id'))->values();
        } else {
            $receiptIds = $locked->items()->where('confirmed_amount', '>', 0)->pluck('financial_receipt_id');
            $receipts = FinancialReceipt::whereIn('id', $receiptIds)->orderBy('id')->lockForUpdate()->get();
        }

        if ($receipts->contains(fn (FinancialReceipt $receipt) => $receipt->refundedAmount() > 0)) {
            throw ValidationException::withMessages([
                'status' => __('financial.errors.cannot_reverse_refunded_handover'),
            ]);
        }

        return $receipts;
    }

    private static function cancelAssociatedSuspense(CashHandover $locked): void
    {
        $suspenseId = $locked->metadata['suspense_amount_id'] ?? null;
        if (! $suspenseId) {
            return;
        }

        $suspense = UnifiedSuspenseAmount::whereKey($suspenseId)->lockForUpdate()->first();
        if (! $suspense) {
            return;
        }

        if ($suspense->status === 'allocated') {
            throw ValidationException::withMessages([
                'status' => __('financial.errors.cannot_reverse_allocated_surplus'),
            ]);
        }

        $suspense->update([
            'status' => 'cancelled',
            'notes' => trim(($suspense->notes ? $suspense->notes.' | ' : '').'Cancelled by handover reversal '.$locked->handover_number),
        ]);
    }
}
