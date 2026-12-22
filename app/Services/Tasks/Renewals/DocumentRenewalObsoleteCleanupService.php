<?php

namespace App\Services\Tasks\Renewals;

use App\Models\Invoice;
use App\Models\UnifiedDeficiencyTask;
use App\Services\Operations\OperationsAuditService;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class DocumentRenewalObsoleteCleanupService
{
    public const AUDIT_ACTION_DELETED = 'document_renewal_obsolete_v1_deleted';

    /** @var list<string> */
    public const DELETABLE_CAUSES = [
        'source_expiry_changed',
    ];

    /** @var list<string> */
    public const NEEDS_CONFIRMATION_CAUSES = [
        'source_company_changed',
        'source_company_or_employee_unavailable',
        'source_missing',
        'source_inactive',
        'source_expiry_missing_or_invalid',
        'source_soft_deleted',
        'employee_soft_deleted',
    ];

    /** @var (Closure(UnifiedDeficiencyTask, Invoice): void)|null */
    private static ?Closure $beforeRequestDeleteHookForTesting = null;

    /**
     * Test-only hook invoked after invoice deletion and before request deletion
     * to verify atomic transaction rollback on partial failure.
     *
     * @param  (Closure(UnifiedDeficiencyTask, Invoice): void)|null  $hook
     */
    public static function setBeforeRequestDeleteHookForTesting(?Closure $hook): void
    {
        self::$beforeRequestDeleteHookForTesting = $hook;
    }

    public static function isEnabled(): bool
    {
        return (bool) config('document_renewals.enabled', false)
            && RenewalDocumentRegistry::isV2WorkflowEnabled();
    }

    /**
     * Read-only preview of obsolete V1 renewal requests and their draft invoices.
     *
     * @param  list<string>  $codes
     * @return array{
     *     checked: int,
     *     deletable: int,
     *     needs_confirmation: int,
     *     skipped: int,
     *     not_found: list<string>,
     *     deletable_codes: list<string>,
     *     needs_confirmation_codes: list<string>,
     *     preview_hash: string,
     *     items: list<array<string, mixed>>
     * }
     */
    public static function preview(array $codes = []): array
    {
        $normalizedCodes = self::normalizeCodes($codes);
        $found = [];
        $items = [];

        $query = UnifiedDeficiencyTask::query()->documentRenewals();
        if ($normalizedCodes !== []) {
            $query->whereIn('task_code', $normalizedCodes);
        }

        $query->chunkById(100, function ($requests) use ($normalizedCodes, &$found, &$items): void {
            foreach ($requests as $request) {
                if ($normalizedCodes !== []) {
                    $found[$request->task_code] = true;
                }
                $items[] = self::assess($request);
            }
        });

        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['task_code'], (string) $b['task_code']));

        $notFound = array_values(array_diff($normalizedCodes, array_keys($found)));
        sort($notFound);

        $deletableCodes = [];
        $needsConfirmationCodes = [];
        $skipped = 0;

        foreach ($items as $item) {
            if ($item['classification'] === 'deletable') {
                $deletableCodes[] = $item['task_code'];
            } elseif ($item['classification'] === 'needs_confirmation') {
                $needsConfirmationCodes[] = $item['task_code'];
            } else {
                $skipped++;
            }
        }

        $previewHash = self::computePreviewHash($normalizedCodes, $notFound, $items);

        return [
            'checked' => count($items),
            'deletable' => count($deletableCodes),
            'needs_confirmation' => count($needsConfirmationCodes),
            'skipped' => $skipped,
            'not_found' => $notFound,
            'deletable_codes' => $deletableCodes,
            'needs_confirmation_codes' => $needsConfirmationCodes,
            'preview_hash' => $previewHash,
            'items' => $items,
        ];
    }

    /**
     * Atomically delete explicitly approved obsolete V1 renewal request + draft invoice pairs
     * only after verifying the preview hash and re-checking all guards under row locks.
     *
     * @param  list<string>  $codes
     * @param  (callable(string, array<string, mixed>): void)|null  $report
     * @return array<string, mixed>
     */
    public static function apply(
        array $codes,
        string $confirmPreviewHash,
        bool $allowConfirmedReview = false,
        ?callable $report = null,
    ): array {
        $normalizedCodes = self::normalizeCodes($codes);
        if ($normalizedCodes === []) {
            throw new InvalidArgumentException('Explicit request codes are required for cleanup apply.');
        }

        $preview = self::preview($normalizedCodes);
        $providedHash = trim($confirmPreviewHash);

        if ($providedHash === '' || ! hash_equals($preview['preview_hash'], $providedHash)) {
            return [
                'checked' => $preview['checked'],
                'deletable' => $preview['deletable'],
                'needs_confirmation' => $preview['needs_confirmation'],
                'deleted' => 0,
                'skipped' => 0,
                'failed' => 0,
                'not_found' => $preview['not_found'],
                'preview_hash' => $preview['preview_hash'],
                'preview_mismatch' => true,
            ];
        }

        $summary = [
            'checked' => 0,
            'deletable' => 0,
            'needs_confirmation' => 0,
            'deleted' => 0,
            'skipped' => 0,
            'failed' => 0,
            'not_found' => $preview['not_found'],
            'preview_hash' => $preview['preview_hash'],
            'preview_mismatch' => false,
        ];

        foreach ($preview['items'] as $item) {
            $summary['checked']++;
            if ($item['classification'] === 'deletable') {
                $summary['deletable']++;
            } elseif ($item['classification'] === 'needs_confirmation') {
                $summary['needs_confirmation']++;
            }

            if ($item['classification'] === 'skipped') {
                $summary['skipped']++;
                if ($report !== null) {
                    $report($item['task_code'], [
                        'outcome' => 'skipped',
                        'reason' => $item['reason'],
                        'item' => $item,
                    ]);
                }

                continue;
            }

            if ($item['classification'] === 'needs_confirmation' && ! $allowConfirmedReview) {
                $summary['skipped']++;
                if ($report !== null) {
                    $report($item['task_code'], [
                        'outcome' => 'skipped',
                        'reason' => 'needs_confirmation_not_allowed',
                        'item' => $item,
                    ]);
                }

                continue;
            }

            try {
                $result = self::deleteLockedPair(
                    requestId: (int) $item['request_id'],
                    expectedFingerprint: (string) $item['fingerprint'],
                    allowConfirmedReview: $allowConfirmedReview,
                );

                if ($result['outcome'] === 'deleted') {
                    $summary['deleted']++;
                } else {
                    $summary['skipped']++;
                }
            } catch (Throwable $e) {
                report($e);
                $summary['failed']++;
                $result = [
                    'outcome' => 'failed',
                    'reason' => 'unexpected_error',
                ];
            }

            if ($report !== null) {
                $report($item['task_code'], array_merge($result, ['item' => $item]));
            }
        }

        return $summary;
    }

    /**
     * Evaluate a single request against all pristine, link, financial, audit, and source-conflict guards.
     *
     * @return array<string, mixed>
     */
    public static function assess(
        UnifiedDeficiencyTask $request,
        ?Invoice $preloadedInvoice = null,
        ?Model $preloadedSource = null,
    ): array {
        $invoiceId = isset($request->metadata['invoice_id']) && is_numeric($request->metadata['invoice_id'])
            ? (int) $request->metadata['invoice_id']
            : null;
        $invoice = $preloadedInvoice ?? ($invoiceId !== null ? Invoice::query()->find($invoiceId) : null);

        $diagnosis = DocumentRenewalPristineGuard::inspectSourceState($request, $preloadedSource);

        $blocker = DocumentRenewalPristineGuard::requestSourceBindingBlocker($request)
            ?? DocumentRenewalPristineGuard::requestPristineStateBlocker($request)
            ?? DocumentRenewalPristineGuard::requestHistoryBlocker($request, anyAuditAction: true)
            ?? DocumentRenewalPristineGuard::invoiceBlocker($request, $invoice, checkInvoiceAudit: true);

        if ($blocker !== null) {
            return self::buildAssessment($request, $invoice, $diagnosis, 'skipped', $blocker);
        }

        $cause = $diagnosis['cause'];
        if (in_array($cause, self::DELETABLE_CAUSES, true)) {
            return self::buildAssessment($request, $invoice, $diagnosis, 'deletable', $cause);
        }

        if (in_array($cause, self::NEEDS_CONFIRMATION_CAUSES, true)) {
            return self::buildAssessment($request, $invoice, $diagnosis, 'needs_confirmation', $cause);
        }

        return self::buildAssessment($request, $invoice, $diagnosis, 'skipped', $cause);
    }

    /**
     * @return array<string, mixed>
     */
    private static function deleteLockedPair(
        int $requestId,
        string $expectedFingerprint,
        bool $allowConfirmedReview,
    ): array {
        return DB::transaction(function () use ($requestId, $expectedFingerprint, $allowConfirmedReview): array {
            $request = UnifiedDeficiencyTask::query()->lockForUpdate()->find($requestId);
            if (! $request || ! self::isEnabled()) {
                return ['outcome' => 'skipped', 'reason' => 'request_missing_or_disabled'];
            }

            $bindingBlocker = DocumentRenewalPristineGuard::requestSourceBindingBlocker($request);
            if ($bindingBlocker !== null) {
                return ['outcome' => 'skipped', 'reason' => $bindingBlocker];
            }

            // Lock order: Request -> Source (+ Employee withTrashed) -> Invoice.
            $source = DocumentRenewalPristineGuard::lockSourceForUpdate($request);
            $invoiceId = isset($request->metadata['invoice_id']) && is_numeric($request->metadata['invoice_id'])
                ? (int) $request->metadata['invoice_id']
                : null;
            $invoice = $invoiceId !== null ? Invoice::query()->lockForUpdate()->find($invoiceId) : null;

            $lockedAssessment = self::assess($request, $invoice, $source);
            if ($lockedAssessment['classification'] === 'skipped') {
                return ['outcome' => 'skipped', 'reason' => $lockedAssessment['reason']];
            }

            if ($lockedAssessment['classification'] === 'needs_confirmation' && ! $allowConfirmedReview) {
                return ['outcome' => 'skipped', 'reason' => 'needs_confirmation_not_allowed'];
            }

            if (! hash_equals($expectedFingerprint, (string) $lockedAssessment['fingerprint'])) {
                return ['outcome' => 'skipped', 'reason' => 'state_changed_after_preview'];
            }

            if (! $invoice instanceof Invoice) {
                return ['outcome' => 'skipped', 'reason' => 'missing_or_invalid_invoice'];
            }

            $auditLog = OperationsAuditService::recordFor(
                model: $request,
                actionType: self::AUDIT_ACTION_DELETED,
                oldStatus: (string) $request->status,
                newStatus: 'deleted',
                payload: [
                    'actor_channel' => 'artisan_cli',
                    'command' => 'documents:cleanup-obsolete-v1',
                    'renewal_request_id' => (int) $request->id,
                    'task_code' => (string) $request->task_code,
                    'invoice_id' => (int) $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'company_id' => (int) $request->company_id,
                    'document_type' => (string) ($request->metadata['document_type'] ?? ''),
                    'taskable_type' => (string) $request->taskable_type,
                    'taskable_id' => (int) $request->taskable_id,
                    'cycle_expiry_date' => $lockedAssessment['request_expiry'],
                    'current_source_expiry' => $lockedAssessment['current_expiry'],
                    'source_company_id' => $lockedAssessment['source_company_id'],
                    'source_soft_deleted' => (bool) $lockedAssessment['source_soft_deleted'],
                    'employee_soft_deleted' => (bool) $lockedAssessment['employee_soft_deleted'],
                    'classification' => $lockedAssessment['classification'],
                    'conflict_cause' => $lockedAssessment['cause'],
                    'confirmed_review' => $lockedAssessment['classification'] === 'needs_confirmation',
                    'deleted_at' => now()->toIso8601String(),
                ],
                userId: null,
                companyId: (int) $request->company_id,
            );

            if (! $auditLog->exists) {
                throw new RuntimeException('Failed to persist cleanup audit log.');
            }

            if (! $invoice->delete()) {
                throw new RuntimeException('Failed to delete draft renewal invoice.');
            }

            if (self::$beforeRequestDeleteHookForTesting !== null) {
                (self::$beforeRequestDeleteHookForTesting)($request, $invoice);
            }

            if (! $request->delete()) {
                throw new RuntimeException('Failed to delete obsolete V1 renewal request.');
            }

            return [
                'outcome' => 'deleted',
                'reason' => $lockedAssessment['cause'],
                'audit_log_id' => (int) $auditLog->id,
                'invoice_id' => (int) $invoice->id,
            ];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $diagnosis
     * @return array<string, mixed>
     */
    private static function buildAssessment(
        UnifiedDeficiencyTask $request,
        ?Invoice $invoice,
        array $diagnosis,
        string $classification,
        string $reason,
    ): array {
        $canonicalState = [
            'task_code' => (string) $request->task_code,
            'request_id' => (int) $request->id,
            'company_id' => $request->company_id !== null ? (int) $request->company_id : null,
            'status' => (string) $request->status,
            'taskable_type' => (string) $request->taskable_type,
            'taskable_id' => $request->taskable_id !== null ? (int) $request->taskable_id : null,
            'document_type' => (string) $diagnosis['document_type'],
            'cycle_expiry_date' => $diagnosis['request_expiry'],
            'invoice_id' => $invoice ? (int) $invoice->id : null,
            'invoice_total_amount' => $invoice ? (string) $invoice->total_amount : null,
            'invoice_paid_amount' => $invoice ? (string) $invoice->paid_amount : null,
            'invoice_payment_status' => $invoice?->payment_status?->value,
            'classification' => $classification,
            'reason' => $reason,
            'source_company_id' => $diagnosis['source_company_id'],
            'current_expiry' => $diagnosis['current_expiry'],
            'source_soft_deleted' => (bool) $diagnosis['source_soft_deleted'],
            'employee_soft_deleted' => (bool) $diagnosis['employee_soft_deleted'],
        ];

        $fingerprint = hash('sha256', json_encode($canonicalState, JSON_THROW_ON_ERROR));

        return [
            'task_code' => (string) $request->task_code,
            'request_id' => (int) $request->id,
            'invoice_id' => $invoice ? (int) $invoice->id : null,
            'document_type' => (string) $diagnosis['document_type'],
            'request_company_id' => $diagnosis['request_company_id'],
            'source_company_id' => $diagnosis['source_company_id'],
            'request_expiry' => $diagnosis['request_expiry'],
            'current_expiry' => $diagnosis['current_expiry'],
            'source_soft_deleted' => (bool) $diagnosis['source_soft_deleted'],
            'employee_soft_deleted' => (bool) $diagnosis['employee_soft_deleted'],
            'classification' => $classification,
            'cause' => $reason,
            'reason' => $reason,
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private static function normalizeCodes(array $codes): array
    {
        $normalized = array_values(array_unique(array_filter(
            array_map(static fn ($code): string => is_string($code) ? trim($code) : '', $codes),
            static fn (string $code): bool => $code !== '',
        )));
        sort($normalized);

        return $normalized;
    }

    /**
     * @param  list<string>  $codes
     * @param  list<string>  $notFound
     * @param  list<array<string, mixed>>  $items
     */
    private static function computePreviewHash(array $codes, array $notFound, array $items): string
    {
        $itemFingerprints = array_map(
            static fn (array $item): array => [
                'task_code' => $item['task_code'],
                'fingerprint' => $item['fingerprint'],
            ],
            $items,
        );

        return hash('sha256', json_encode([
            'codes' => $codes,
            'not_found' => $notFound,
            'items' => $itemFingerprints,
        ], JSON_THROW_ON_ERROR));
    }
}
