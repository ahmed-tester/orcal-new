<?php

namespace App\Services\Tasks\Renewals\Approval;

use App\Models\Company;
use App\Models\Invoice;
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
     * @param  array<string, mixed>  $meta
     */
    public static function assertFingerprintMatches(
        UnifiedDeficiencyTask $locked,
        array $meta,
        Invoice $invoice,
        int $version,
        string $feeMode,
        float $amount,
        string $newExpiryDate,
        ?int $alreadyPaidTxId,
    ): void {
        $expectedFingerprint = self::computeFingerprint(
            requestId: (int) $locked->id,
            version: $version,
            feeMode: $feeMode,
            amount: $amount,
            newExpiryDate: $newExpiryDate,
            alreadyPaidTxId: $alreadyPaidTxId,
        );

        if (
            ($meta['submission_fingerprint'] ?? null) !== $expectedFingerprint
            || ($invoice->metadata['submission_fingerprint'] ?? null) !== $expectedFingerprint
        ) {
            throw ValidationException::withMessages([
                'version' => __('document_renewals.errors.submission_fingerprint_mismatch'),
            ]);
        }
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

    /**
     * Lock (lockForUpdate) and verify the source document (used by approveTreasuryReview and finalizeApprovedRenewal).
     */
    public static function lockAndVerifySource(
        UnifiedDeficiencyTask $locked,
        string $documentType,
        string $cycleExpiry,
    ): Model {
        $source = self::lockSourceModel($locked);

        return self::assertSourceMatchesCycle($source, $locked, $documentType, $cycleExpiry);
    }

    public static function applyNewExpiryToSource(string $documentType, Model $source, string $newExpiryDate): void
    {
        $def = RenewalDocumentRegistry::definition($documentType);

        if ($def['json_path'] !== null && $source instanceof Company) {
            $platform = (string) $def['platform'];
            $companyMeta = is_array($source->metadata) ? $source->metadata : [];
            $subscriptions = is_array($companyMeta['subscriptions'] ?? null) ? $companyMeta['subscriptions'] : [];
            $platformData = is_array($subscriptions[$platform] ?? null) ? $subscriptions[$platform] : [];
            $platformData['expiry_date'] = $newExpiryDate;
            $subscriptions[$platform] = $platformData;
            $companyMeta['subscriptions'] = $subscriptions;

            $source->metadata = $companyMeta;
            $source->save();

            return;
        }

        $field = $def['expiry_field'];
        $source->{$field} = $newExpiryDate;
        $source->save();
    }

    private static function lockSourceModel(UnifiedDeficiencyTask $request): ?Model
    {
        $sourceClass = $request->taskable_type;
        $sourceId = (int) $request->taskable_id;

        if (! is_string($sourceClass) || ! class_exists($sourceClass) || $sourceId <= 0) {
            return null;
        }

        /** @var class-string<Model> $sourceClass */
        return $sourceClass::query()->lockForUpdate()->find($sourceId);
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
