<?php

namespace App\Services\Tasks\Renewals\Approval;

use App\Models\UnifiedDeficiencyTask;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class RenewalApprovalSupport
{
    public static function computeFingerprint(
        int $requestId,
        int $version,
        string $feeMode,
        float $amount,
        string $newExpiryDate,
        ?int $alreadyPaidTxId,
    ): string {
        return hash('sha256', implode('|', [
            $requestId,
            $version,
            $feeMode,
            number_format($amount, 2, '.', ''),
            $newExpiryDate,
            (string) ($alreadyPaidTxId ?? 'none'),
        ]));
    }

    /**
     * Read and verify the source document WITHOUT lockForUpdate() (used by submitForTreasury).
     */
    public static function verifyUnlockedSource(
        UnifiedDeficiencyTask $locked,
        string $documentType,
        string $cycleExpiry,
    ): Model {
        $source = $locked->taskable;

        return self::assertSourceMatchesCycle($source, $locked, $documentType, $cycleExpiry);
    }

    private static function assertSourceMatchesCycle(
        ?Model $source,
        UnifiedDeficiencyTask $locked,
        string $documentType,
        string $cycleExpiry,
    ): Model {
        if (! $source) {
            throw ValidationException::withMessages([
                'request' => __('document_renewals.errors.source_missing'),
            ]);
        }

        if (! RenewalDocumentRegistry::isSourceActiveForCompany($documentType, $source, (int) $locked->company_id)) {
            throw ValidationException::withMessages([
                'request' => __('document_renewals.errors.source_company_or_status_changed'),
            ]);
        }

        if (RenewalDocumentRegistry::extractExpiryDate($documentType, $source) !== $cycleExpiry) {
            throw ValidationException::withMessages([
                'request' => __('document_renewals.errors.source_expiry_changed'),
            ]);
        }

        return $source;
    }
}
