<?php

namespace App\Services\Payroll\Deletion;

use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use Illuminate\Support\Collection;

class PayrollTransferInspector
{
    /**
     * Inspect pending_bank_transfers and disbursement_requests metadata on a payroll record.
     *
     * @param  Collection<int, PayrollPayment>  $recPayments
     */
    public static function inspectPayrollTransfers(PayrollRecord $record, Collection $recPayments, callable $addBlocker): void
    {
        $meta = is_array($record->metadata) ? $record->metadata : [];

        $pendingTransfers = $meta['pending_bank_transfers'] ?? [];
        if (is_array($pendingTransfers) && $pendingTransfers !== []) {
            foreach ($pendingTransfers as $key => $entry) {
                $status = is_array($entry) ? (string) ($entry['status'] ?? 'pending') : 'pending';
                if (! in_array($status, ['cancelled', 'rejected'], true)) {
                    $addBlocker(
                        'unresolved_payroll_transfer',
                        __('finance.payroll_records.permanent_deletion.blockers.unresolved_payroll_transfer', [
                            'number' => $record->record_number,
                            'key' => (string) $key,
                        ]),
                        $record,
                    );

                    return;
                }
            }
        }

        $disbursementRequests = $meta['disbursement_requests'] ?? [];
        if (is_array($disbursementRequests) && $disbursementRequests !== []) {
            $paymentsById = $recPayments->keyBy('id');

            foreach ($disbursementRequests as $key => $entry) {
                if (! is_array($entry)) {
                    $addBlocker(
                        'unresolved_payroll_transfer',
                        __('finance.payroll_records.permanent_deletion.blockers.unresolved_payroll_transfer', [
                            'number' => $record->record_number,
                            'key' => (string) $key,
                        ]),
                        $record,
                    );

                    return;
                }

                $status = (string) ($entry['status'] ?? '');
                if (in_array($status, ['cancelled', 'rejected'], true)) {
                    continue;
                }

                if ($status === 'executed') {
                    $pid = (int) ($entry['payment_id'] ?? 0);
                    /** @var PayrollPayment|null $matchedPayment */
                    $matchedPayment = $pid > 0 ? $paymentsById->get($pid) : null;
                    $entryReqKey = (string) ($entry['request_key'] ?? $key);
                    $paymentReqKey = (string) ($matchedPayment?->metadata['request_key'] ?? '');

                    if (! $matchedPayment || trim($paymentReqKey) === ''
                        || $paymentReqKey !== $entryReqKey || $entryReqKey !== (string) $key) {
                        $addBlocker(
                            'unresolved_payroll_transfer',
                            __('finance.payroll_records.permanent_deletion.blockers.unresolved_payroll_transfer', [
                                'number' => $record->record_number,
                                'key' => (string) $key,
                            ]),
                            $record,
                        );

                        return;
                    }

                    continue;
                }

                $addBlocker(
                    'unresolved_payroll_transfer',
                    __('finance.payroll_records.permanent_deletion.blockers.unresolved_payroll_transfer', [
                        'number' => $record->record_number,
                        'key' => (string) $key,
                    ]),
                    $record,
                );

                return;
            }
        }
    }
}
