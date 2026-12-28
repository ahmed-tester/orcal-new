<?php

namespace App\Services\Financial\Funds;

use App\Models\RoscaFundPayment;

/** Keeps individual collections on a voucher without changing its cumulative balance. */
final class RoscaPaymentHistory
{
    public const KEY = 'collection_receipts';

    /** @return list<array{amount_cents: int, date: ?string, received_by: ?int}> */
    public static function receipts(RoscaFundPayment $payment): array
    {
        $stored = $payment->metadata[self::KEY] ?? null;
        $paid = RoscaFundCalculator::toCents($payment->paid_amount);

        if (is_array($stored) && array_sum(array_column($stored, 'amount_cents')) === $paid) {
            return $stored;
        }

        if ($stored === null && ($recovered = self::recoverConfirmedReceipts($payment, $paid)) !== null) {
            return $recovered;
        }

        // Vouchers created before receipt tracking retain their recorded aggregate/date.
        return $paid > 0 ? [[
            'amount_cents' => $paid,
            'date' => $payment->payment_date?->toDateString(),
            'received_by' => $payment->received_by === null ? null : (int) $payment->received_by,
        ]] : [];
    }

    /** Recover the old quick-confirm audit chain only when it matches the current voucher. */
    private static function recoverConfirmedReceipts(RoscaFundPayment $payment, int $paid): ?array
    {
        $receipts = [];
        $running = null;
        $last = null;
        foreach ($payment->metadata['audit_log'] ?? [] as $entry) {
            if (($entry['action'] ?? null) !== 'payment_confirmed') {
                continue;
            }
            $before = $entry['before'] ?? [];
            $after = $entry['after'] ?? [];
            $old = RoscaFundCalculator::toCents($before['paid_amount'] ?? 0);
            $added = RoscaFundCalculator::toCents($entry['added_amount'] ?? 0);
            if ($added <= 0 || ($running !== null && $running !== $old)
                || RoscaFundCalculator::toCents($after['paid_amount'] ?? 0) !== $old + $added || empty($after['payment_date'])) {
                return null;
            }
            if ($running === null && $old > 0) {
                $receipts[] = ['amount_cents' => $old, 'date' => $before['payment_date'] ?? null, 'received_by' => isset($before['received_by']) ? (int) $before['received_by'] : null];
            }
            $receipts[] = ['amount_cents' => $added, 'date' => $after['payment_date'], 'received_by' => isset($after['received_by']) ? (int) $after['received_by'] : null];
            $running = $old + $added;
            $last = $after;
        }

        return $running === $paid && $last !== null && ($last['payment_date'] ?? null) === $payment->payment_date?->toDateString()
            && (string) ($last['received_by'] ?? '') === (string) $payment->received_by ? $receipts : null;
    }

    public static function append(RoscaFundPayment $payment, int $amountCents, string $date, ?int $receiver): array
    {
        $metadata = $payment->metadata ?? [];
        $receipts = self::receipts($payment);
        $receipts[] = ['amount_cents' => $amountCents, 'date' => $date, 'received_by' => $receiver];
        $metadata[self::KEY] = $receipts;

        return $metadata;
    }

    public static function replaceSingle(RoscaFundPayment $payment, int $amountCents, ?string $date, ?int $receiver): array
    {
        $metadata = $payment->metadata ?? [];
        $metadata[self::KEY] = $amountCents > 0 ? [[
            'amount_cents' => $amountCents,
            'date' => $date,
            'received_by' => $receiver,
        ]] : [];

        return $metadata;
    }

    public static function inPeriod(RoscaFundPayment $payment, ?string $from, ?string $to): array
    {
        return array_values(array_filter(self::receipts($payment), static function (array $receipt) use ($from, $to): bool {
            $date = $receipt['date'];

            return $date !== null && ($from === null || $date >= $from) && ($to === null || $date <= $to);
        }));
    }
}
