<?php

namespace App\Services\Installments;

use App\Enums\InstallmentStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Installment;
use App\Models\InstallmentSchedule;
use App\Models\Payroll\FinancialApprovalRequest;
use Illuminate\Validation\ValidationException;

class InstallmentApprovalReservationService
{
    /**
     * @return list<string>
     */
    public static function activeStatuses(): array
    {
        return [
            FinancialApprovalStatus::PENDING_TREASURY->value,
            FinancialApprovalStatus::PENDING_MANAGER->value,
        ];
    }

    public static function constrainReservations($query): void
    {
        $query->where(function ($q) {
            $q->whereIn('status', static::activeStatuses())
                ->orWhere(function ($held) {
                    $held->whereIn('status', [FinancialApprovalStatus::RETURNED->value, FinancialApprovalStatus::REJECTED->value])
                        ->where('metadata->direct_cash->state', 'held');
                });
        });
    }

    public static function reservedForInstallmentHalalas(int $installmentId, ?int $excludeRequestId = null): int
    {
        $sum = FinancialApprovalRequest::query()
            ->where('source_type', FinancialApprovalRequest::SOURCE_INSTALLMENT)
            ->where('installment_id', $installmentId)
            ->tap(static::constrainReservations(...))
            ->when($excludeRequestId !== null, fn ($q) => $q->where('id', '!=', $excludeRequestId))
            ->sum('total_amount');

        return InstallmentApprovalData::toHalalas($sum);
    }

    public static function reservedForScheduleHalalas(int $scheduleId, ?int $excludeRequestId = null): int
    {
        $sum = FinancialApprovalRequest::query()
            ->where('source_type', FinancialApprovalRequest::SOURCE_INSTALLMENT)
            ->where('installment_schedule_id', $scheduleId)
            ->tap(static::constrainReservations(...))
            ->when($excludeRequestId !== null, fn ($q) => $q->where('id', '!=', $excludeRequestId))
            ->sum('total_amount');

        return InstallmentApprovalData::toHalalas($sum);
    }

    /**
     * Verify that the contract's stored paid_amount matches its actual payments ledger
     * before accepting a new repayment (prevents silent overwriting of legacy unbacked paid_amount).
     */
    public static function assertContractBalanceConsistent(Installment $installment): void
    {
        $storedPaidHalalas = InstallmentApprovalData::toHalalas($installment->paid_amount);
        $ledgerPaidHalalas = InstallmentApprovalData::toHalalas($installment->payments()->sum('amount'));

        if (abs($storedPaidHalalas - $ledgerPaidHalalas) > 1) {
            throw ValidationException::withMessages([
                'installment_id' => __('finance.installments.approval.errors.contract_ledger_mismatch', [
                    'stored' => number_format(InstallmentApprovalData::fromHalalas($storedPaidHalalas), 2),
                    'ledger' => number_format(InstallmentApprovalData::fromHalalas($ledgerPaidHalalas), 2),
                ]),
            ]);
        }
    }

    /**
     * Validate contract & schedule eligibility and compute remaining, reserved, and available halalas.
     *
     * @return array{
     *     contract_remaining_halalas: int,
     *     contract_reserved_halalas: int,
     *     contract_available_halalas: int,
     *     schedule_remaining_halalas: ?int,
     *     schedule_reserved_halalas: int,
     *     schedule_available_halalas: ?int,
     *     effective_available_halalas: int,
     * }
     */
    public static function computeRepaymentAvailability(
        Installment $installment,
        ?InstallmentSchedule $schedule = null,
        ?int $excludeRequestId = null,
    ): array {
        if (! $installment->company_id || (int) $installment->company_id <= 0) {
            throw ValidationException::withMessages([
                'company_id' => __('finance.installments.approval.errors.legacy_contract_missing_company'),
            ]);
        }

        if (in_array($installment->status, [InstallmentStatus::CANCELLED, InstallmentStatus::COMPLETED], true)) {
            throw ValidationException::withMessages([
                'installment_id' => __('finance.installments.approval.errors.contract_not_payable'),
            ]);
        }

        static::assertContractBalanceConsistent($installment);

        $hasSchedules = $installment->schedules()->exists();
        if ($hasSchedules && ! $schedule) {
            throw ValidationException::withMessages([
                'installment_schedule_id' => __('finance.installments.approval.errors.schedule_required_for_scheduled_contract'),
            ]);
        }

        if ($schedule && (int) $schedule->installment_id !== (int) $installment->id) {
            throw ValidationException::withMessages([
                'installment_schedule_id' => __('finance.installments.approval.errors.schedule_contract_mismatch'),
            ]);
        }

        $contractRemaining = InstallmentApprovalData::toHalalas($installment->remaining_amount);
        $contractReserved = static::reservedForInstallmentHalalas((int) $installment->id, $excludeRequestId);
        $contractAvailable = max(0, $contractRemaining - $contractReserved);

        $scheduleRemaining = null;
        $scheduleReserved = 0;
        $scheduleAvailable = null;

        if ($schedule) {
            $scheduleRemaining = InstallmentApprovalData::toHalalas($schedule->remaining_amount);
            $scheduleReserved = static::reservedForScheduleHalalas((int) $schedule->id, $excludeRequestId);
            $scheduleAvailable = max(0, $scheduleRemaining - $scheduleReserved);
        }

        $effectiveAvailable = $scheduleAvailable !== null
            ? min($contractAvailable, $scheduleAvailable)
            : $contractAvailable;

        return [
            'contract_remaining_halalas' => $contractRemaining,
            'contract_reserved_halalas' => $contractReserved,
            'contract_available_halalas' => $contractAvailable,
            'schedule_remaining_halalas' => $scheduleRemaining,
            'schedule_reserved_halalas' => $scheduleReserved,
            'schedule_available_halalas' => $scheduleAvailable,
            'effective_available_halalas' => $effectiveAvailable,
        ];
    }

    public static function assertAmountWithinAvailability(
        int $amountHalalas,
        Installment $installment,
        ?InstallmentSchedule $schedule = null,
        ?int $excludeRequestId = null,
    ): array {
        $availability = static::computeRepaymentAvailability($installment, $schedule, $excludeRequestId);

        if ($amountHalalas <= 0 || $amountHalalas > $availability['effective_available_halalas']) {
            throw ValidationException::withMessages([
                'amount' => __('finance.installments.approval.errors.exceeds_available_remaining', [
                    'amount' => number_format(InstallmentApprovalData::fromHalalas($availability['effective_available_halalas']), 2),
                ]),
            ]);
        }

        return $availability;
    }
}
