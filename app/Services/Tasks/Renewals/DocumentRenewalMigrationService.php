<?php

namespace App\Services\Tasks\Renewals;

use App\Enums\PaymentStatus;
use App\Models\EmployeeDetail;
use App\Models\FinancialDisbursement;
use App\Models\Invoice;
use App\Models\ServiceTransaction;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedDeficiencyTask;
use App\Services\Operations\OperationsAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class DocumentRenewalMigrationService
{
    private const REQUEST_DRAFT_KEYS = [
        'workflow_version', 'document_type', 'cycle_expiry_date', 'document_number', 'source_label',
        'branch_id', 'settings_snapshot', 'unassignable', 'eligible_claimants_count', 'submission_version',
        'submission_history', 'invoice_id', 'hijri_dates',
    ];

    private const INVOICE_DRAFT_KEYS = [
        'document_purpose', 'workflow_version', 'renewal_request_id', 'document_type', 'cycle_expiry_date',
        'renewal_workflow_status', 'renewal_fee_mode', 'hijri_dates',
    ];

    public static function isEnabled(): bool
    {
        return (bool) config('document_renewals.enabled', false) && RenewalDocumentRegistry::isV2WorkflowEnabled();
    }

    /** @param list<string> $codes */
    public static function run(array $codes, bool $apply, callable $report): array
    {
        $summary = ['checked' => 0, 'eligible' => 0, 'migrated' => 0, 'skipped' => 0, 'failed' => 0];
        $found = [];
        $query = UnifiedDeficiencyTask::query()->documentRenewals();
        if ($codes !== []) {
            $query->whereIn('task_code', $codes);
        }

        $query->chunkById(100, function ($requests) use ($codes, $apply, $report, &$summary, &$found): void {
            foreach ($requests as $request) {
                if ($codes !== []) {
                    $found[$request->task_code] = true;
                }
                $summary['checked']++;
                try {
                    $result = $apply ? self::migrate((int) $request->id) : self::inspect($request);
                    if ($result['outcome'] === 'skipped') {
                        $summary['skipped']++;
                    } else {
                        $summary['eligible']++;
                        $summary['migrated'] += (int) $apply;
                        if ($result['outcome'] === 'committed_notification_error') {
                            $summary['failed']++;
                        }
                    }
                } catch (Throwable $e) {
                    report($e);
                    $summary['failed']++;
                    $result = ['outcome' => 'failed', 'reason' => 'unexpected_error'];
                }

                if (! in_array($result['outcome'], ['skipped', 'failed'], true)) {
                    $summary[$result['outcome']] = ($summary[$result['outcome']] ?? 0) + 1;
                }
                $report($request->task_code, $result);
            }
        });

        $summary['missing'] = array_values(array_diff($codes, array_keys($found)));

        return $summary;
    }

    private static function inspect(UnifiedDeficiencyTask $request): array
    {
        $reason = self::requestBlocker($request);
        if ($reason !== null) {
            return self::skipped($reason);
        }
        $invoice = Invoice::query()->find($request->metadata['invoice_id'] ?? null);
        $reason = self::invoiceBlocker($request, $invoice);
        if ($reason !== null) {
            return self::skipped($reason);
        }
        try {
            DocumentRenewalClaimService::assertSourceConsistent($request);
        } catch (ValidationException) {
            return self::skipped('source_conflict');
        }

        return self::previewOutcome(DocumentRenewalAccessService::eligibleClaimantsForCompany((int) $request->company_id)->count());
    }

    private static function migrate(int $id): array
    {
        $completed = false;
        try {
            return DB::transaction(function () use ($id, &$completed): array {
                $completed = false;
                $request = UnifiedDeficiencyTask::query()->lockForUpdate()->find($id);
                if (! $request || ! self::isEnabled()) {
                    return self::skipped('request_missing_or_disabled');
                }
                // Lock the source before reading eligibility/financial evidence.
                $reason = self::requestStateBlocker($request);
                if ($reason !== null) {
                    return self::skipped($reason);
                }
                $source = $request->taskable()->lockForUpdate()->first();
                if ($source instanceof EmployeeDetail) {
                    $source->employee()->lockForUpdate()->first();
                }
                $request->setRelation('taskable', $source);
                $invoice = Invoice::query()->lockForUpdate()->find($request->metadata['invoice_id'] ?? null);
                $reason = self::requestBlocker($request) ?? self::invoiceBlocker($request, $invoice);
                if ($reason !== null) {
                    return self::skipped($reason);
                }
                try {
                    DocumentRenewalClaimService::assertSourceConsistent($request);
                } catch (ValidationException) {
                    return self::skipped('source_conflict');
                }

                $request->update(['metadata' => array_merge($request->metadata, [
                    'workflow_version' => 2,
                    'workflow_migrated_from' => 1,
                    'workflow_migrated_at' => now()->toIso8601String(),
                ])]);
                $invoice->update(['metadata' => array_merge($invoice->metadata, ['workflow_version' => 2])]);

                $evaluation = DocumentRenewalClaimService::evaluateLockedV2Request($request);
                if ($evaluation['outcome'] === 'source_conflict') {
                    throw ValidationException::withMessages(['source' => 'source_conflict']);
                }
                OperationsAuditService::recordFor($request, 'document_renewal_workflow_migrated', payload: [
                    'renewal_request_id' => $request->id,
                    'invoice_id' => $invoice->id,
                    'previous_workflow_version' => 1,
                    'workflow_version' => 2,
                    'outcome' => $evaluation['outcome'],
                ]);
                $completed = true;

                return ['outcome' => $evaluation['outcome'], 'eligible_count' => $evaluation['eligible_count']];
            }, 3);
        } catch (Throwable $e) {
            // An afterCommit notification can fail after the database work succeeded.
            if ($completed && UnifiedDeficiencyTask::query()->find($id)?->isRenewalV2()) {
                report($e);

                return ['outcome' => 'committed_notification_error', 'reason' => 'notification_failed_after_commit'];
            }
            if ($e instanceof ValidationException && ($e->errors()['source'] ?? null) === ['source_conflict']) {
                return self::skipped('source_conflict');
            }

            throw $e;
        }
    }

    private static function requestBlocker(UnifiedDeficiencyTask $request): ?string
    {
        $reason = self::requestStateBlocker($request);
        if ($reason !== null) {
            return $reason;
        }
        if (TaskAssignmentItem::query()->where('renewal_request_id', $request->id)->exists()
            || TaskAssignment::query()->whereIn('metadata->renewal_request_id', [$request->id, (string) $request->id])->exists()) {
            return 'existing_assignment';
        }
        if (UnifiedAuditLog::query()->where('action_type', 'like', 'document_renewal_%')
            ->where(function ($query) use ($request): void {
                $query->whereIn('payload->renewal_request_id', [$request->id, (string) $request->id])
                    ->orWhere(fn ($audit) => $audit->where('auditable_type', $request->getMorphClass())->where('auditable_id', $request->id));
            })->exists()) {
            return 'previous_renewal_audit';
        }

        return null;
    }

    private static function requestStateBlocker(UnifiedDeficiencyTask $request): ?string
    {
        $meta = $request->metadata ?? [];
        if (! $request->isDocumentRenewal() || ! self::legacyVersion($meta)) {
            return 'not_v1';
        }
        $type = (string) ($meta['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($type)) {
            return 'invalid_document_type';
        }
        if ($request->taskable_type !== RenewalDocumentRegistry::definition($type)['source_class'] || (int) $request->taskable_id <= 0) {
            return 'source_conflict';
        }
        if ($request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE
            || $request->responsible_employee_id !== null || $request->assigned_by_user_id !== null
            || $request->due_date !== null || $request->resolved_at !== null || $request->resolved_by_user_id !== null
            || filled($request->resolution_notes) || $request->service_transaction_id !== null
            || ! in_array($meta['submission_version'] ?? 0, [0, '0'], true)
            || ! empty($meta['submission_history']) || self::hasUnknownEvidence($meta, self::REQUEST_DRAFT_KEYS)) {
            return 'request_not_pristine';
        }

        return null;
    }

    private static function invoiceBlocker(UnifiedDeficiencyTask $request, ?Invoice $invoice): ?string
    {
        if (! $invoice || ! $invoice->isRenewalExpense()) {
            return 'missing_or_invalid_invoice';
        }
        $meta = $invoice->metadata ?? [];
        if (! self::legacyVersion($meta) || (int) ($meta['renewal_request_id'] ?? 0) !== (int) $request->id
            || (int) $invoice->company_id !== (int) $request->company_id
            || ($meta['document_type'] ?? null) !== ($request->metadata['document_type'] ?? null)
            || ($meta['cycle_expiry_date'] ?? null) !== ($request->metadata['cycle_expiry_date'] ?? null)
            || Invoice::query()->whereIn('metadata->renewal_request_id', [$request->id, (string) $request->id])->whereKeyNot($invoice->id)->exists()
            || UnifiedDeficiencyTask::query()->whereIn('metadata->invoice_id', [$invoice->id, (string) $invoice->id])->whereKeyNot($request->id)->exists()) {
            return 'invoice_link_conflict';
        }
        if (($meta['renewal_workflow_status'] ?? 'draft') !== 'draft' || filled($meta['renewal_fee_mode'] ?? null)
            || $invoice->payment_status !== PaymentStatus::UNPAID || $invoice->is_paid_by_applicant
            || $invoice->total_amount !== '0.00' || $invoice->paid_amount !== '0.00' || $invoice->remaining_amount !== '0.00'
            || self::hasUnknownEvidence($meta, self::INVOICE_DRAFT_KEYS) || $invoice->items()->exists()
            || $invoice->hasFinancialImpact() || self::hasTreasuryEvidence($request, $invoice)) {
            return 'invoice_not_pristine';
        }

        return null;
    }

    private static function hasTreasuryEvidence(UnifiedDeficiencyTask $request, Invoice $invoice): bool
    {
        return TreasuryTransaction::query()->where(function ($query) use ($request, $invoice): void {
            $requestIds = [$request->id, (string) $request->id];
            $query->whereIn('metadata->renewal_request_id', $requestIds)
                ->orWhereIn('metadata->reserved_by_renewal_request_id', $requestIds)
                ->orWhereIn('metadata->linked_renewal_request_id', $requestIds)
                ->orWhereIn('metadata->invoice_id', [$invoice->id, (string) $invoice->id]);
        })->exists() || FinancialDisbursement::query()->where('source_type', 'invoice')->where('source_id', $invoice->id)->exists()
            || ServiceTransaction::query()->whereIn('metadata->auto_invoice_id', [$invoice->id, (string) $invoice->id])->exists();
    }

    /** Unknown nonempty metadata is conservatively deferred for manual review. */
    private static function hasUnknownEvidence(array $meta, array $allowed): bool
    {
        foreach (array_diff_key($meta, array_flip($allowed)) as $value) {
            if ($value !== null && $value !== '' && $value !== []) {
                return true;
            }
        }

        return false;
    }

    private static function legacyVersion(array $meta): bool
    {
        return in_array($meta['workflow_version'] ?? null, [null, 1, '1'], true);
    }

    private static function skipped(string $reason): array
    {
        return ['outcome' => 'skipped', 'reason' => $reason];
    }

    private static function previewOutcome(int $count): array
    {
        return ['outcome' => match ($count) {
            0 => 'unassignable',
            1 => 'auto_assigned',
            default => 'available_multiple',
        }, 'eligible_count' => $count];
    }
}
