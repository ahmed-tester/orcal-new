<?php

namespace App\Services\Financial;

use App\Models\CashHandover;
use App\Models\FinancialReceipt;
use App\Models\ServiceTransaction;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\Financial\Handover\CashHandoverCalculator;
use App\Services\Financial\Handover\CashHandoverConfirmationService;
use App\Services\Financial\Handover\CashHandoverLifecycleService;
use App\Services\Financial\Handover\CashHandoverQrService;
use App\Services\Financial\Handover\CashHandoverRequestService;
use App\Services\ServiceTransactions\ServiceFinancialWorkflowService;
use Illuminate\Support\Collection;

class CashHandoverService
{
    /**
     * Compute available-for-handover balances for already-locked receipts in a single grouped query.
     *
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @return array<int, float>
     */
    public static function availableAmountsForLockedReceipts(Collection $receipts): array
    {
        return CashHandoverCalculator::availableAmountsForLockedReceipts($receipts);
    }

    public static function authorizeHandover(CashHandover $handover, string $permission, ?User $user = null): User
    {
        return ServiceFinancialWorkflowService::authorizeRecord($handover, $permission, $user);
    }

    /**
     * Request a cash handover for confirmed cash receipts of the same collector.
     *
     * @param  array<int|string, float>  $receiptAmounts  receipt_id => requested amount
     * @param  array<string, mixed>  $options
     */
    public static function request(array $receiptAmounts, array $options = [], ?User $user = null): CashHandover
    {
        return CashHandoverRequestService::request($receiptAmounts, $options, $user);
    }

    public static function requestForTransaction(ServiceTransaction $transaction, array $items, array $options = [], ?User $user = null): CashHandover
    {
        return CashHandoverRequestService::requestForTransaction($transaction, $items, $options, $user);
    }

    /**
     * Confirm the received cash, distribute it per handover item and create
     * exactly one incoming treasury movement.
     *
     * @param  array<string, mixed>  $data
     */
    public static function confirm(CashHandover $handover, array $data = [], ?User $user = null): CashHandover
    {
        return CashHandoverConfirmationService::confirm($handover, $data, $user);
    }

    public static function reject(CashHandover $handover, string $reason, ?User $user = null): CashHandover
    {
        return CashHandoverLifecycleService::reject($handover, $reason, $user);
    }

    public static function cancel(CashHandover $handover, ?User $user = null, ?string $reason = null): CashHandover
    {
        return CashHandoverLifecycleService::cancel($handover, $user, $reason);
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
        return CashHandoverLifecycleService::reverse($handover, $reason, $user, $suppressSideEffects);
    }

    /**
     * Link an already existing treasury movement to a confirmed handover
     * without creating a new movement.
     */
    public static function linkExisting(CashHandover $handover, TreasuryTransaction $treasury, ?User $user = null): CashHandover
    {
        return CashHandoverConfirmationService::linkExisting($handover, $treasury, $user);
    }

    public static function newRequestKey(): string
    {
        return CashHandoverRequestService::newRequestKey();
    }

    /**
     * Split the counted cash into receipt amounts and unattributed surplus.
     *
     * @return array{0: array<int, float>, 1: float}
     */
    public static function splitCountedAmounts(array $countedAmounts, array $requestedAmounts): array
    {
        return CashHandoverCalculator::splitCountedAmounts($countedAmounts, $requestedAmounts);
    }

    /**
     * Parse a handover QR payload ("HANDOVER:<handover_number>") into the
     * handover number. The code identifies the handover only and carries no
     * amounts or other data. Arabic digits are normalized first.
     */
    public static function parseHandoverScanPayload(string $raw): ?string
    {
        return CashHandoverQrService::parseHandoverScanPayload($raw);
    }

    /**
     * Find a submitted handover within the user's scope from a scanned code.
     * The confirming user's permission and company/branch scope are re-checked
     * on save by CashHandoverService::confirm().
     */
    public static function findSubmittedByScan(string $raw, ?User $user = null): ?CashHandover
    {
        return CashHandoverQrService::findSubmittedByScan($raw, $user);
    }

    public static function signatureCodeForDelivery(CashHandover $handover, ?User $user = null): ?string
    {
        return CashHandoverQrService::signatureCodeForDelivery($handover, $user);
    }

    public static function newConfirmationKey(): string
    {
        return CashHandoverConfirmationService::newConfirmationKey();
    }
}
