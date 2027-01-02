<?php

namespace App\Services\Financial\Handover;

use App\Models\CashHandover;
use App\Models\User;

class CashHandoverQrService
{
    /**
     * Parse a handover QR payload ("HANDOVER:<handover_number>") into the
     * handover number. The code identifies the handover only and carries no
     * amounts or other data. Arabic digits are normalized first.
     */
    public static function parseHandoverScanPayload(string $raw): ?string
    {
        $raw = strtr(trim($raw), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        if (preg_match('/^(?:HANDOVER\s*:\s*)?([A-Za-z0-9\-]+)$/i', $raw, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Find a submitted handover within the user's scope from a scanned code.
     * The confirming user's permission and company/branch scope are re-checked
     * on save by CashHandoverService::confirm().
     */
    public static function findSubmittedByScan(string $raw, ?User $user = null): ?CashHandover
    {
        $number = static::parseHandoverScanPayload($raw);

        if ($number === null) {
            return null;
        }

        return CashHandover::accessibleBy($user)
            ->submitted()
            ->where('handover_number', $number)
            ->first();
    }

    public static function signatureCodeForDelivery(CashHandover $handover, ?User $user = null): ?string
    {
        $user ??= auth()->user();

        if (! $user || ! $handover->isSubmitted()) {
            return null;
        }

        $requesterId = $handover->requested_by ?? $handover->metadata['submitted_by'] ?? null;
        $isRequester = $requesterId && (int) $requesterId === (int) $user->id;
        $isDeliverer = $user->employee?->id
            && (int) $handover->delivered_by_employee_id === (int) $user->employee->id;

        return $isRequester || $isDeliverer ? static::signatureCode($handover) : null;
    }

    public static function verifySignature(CashHandover $handover, string $rawSignature): bool
    {
        $signature = strtr(trim($rawSignature), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        return hash_equals(static::signatureCode($handover), $signature);
    }

    private static function signatureCode(CashHandover $handover): string
    {
        $digest = hash_hmac(
            'sha256',
            'cash-handover-signature:'.$handover->id.':'.$handover->request_key,
            app('encrypter')->getKey(),
        );

        return (string) (1000 + (hexdec(substr($digest, 0, 7)) % 9000));
    }
}
