<?php

namespace App\Services\Tasks\Renewals;

use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\UnifiedDeficiencyTask;
use App\Services\Operations\OperationsAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class DocumentRenewalMigrationService
{
    public static function isEnabled(): bool
    {
        return (bool) config('document_renewals.enabled', false) && RenewalDocumentRegistry::isV2WorkflowEnabled();
    }

    /** @param list<string> $codes */
    public static function run(array $codes, bool $apply, callable $report, bool $diagnose = false): array
    {
        if ($apply && $diagnose) {
            throw new \InvalidArgumentException('Source diagnostics are read-only.');
        }
        $summary = ['checked' => 0, 'eligible' => 0, 'migrated' => 0, 'skipped' => 0, 'failed' => 0];
        if ($diagnose) {
            $summary['source_conflicts_by_reason'] = [];
        }
        $found = [];
        $query = UnifiedDeficiencyTask::query()->documentRenewals();
        if ($codes !== []) {
            $query->whereIn('task_code', $codes);
        }

        $query->chunkById(100, function ($requests) use ($codes, $apply, $report, $diagnose, &$summary, &$found): void {
            foreach ($requests as $request) {
                if ($codes !== []) {
                    $found[$request->task_code] = true;
                }
                $summary['checked']++;
                try {
                    $result = $apply ? self::migrate((int) $request->id) : self::inspect($request);
                    if ($diagnose && ($result['reason'] ?? null) === 'source_conflict') {
                        $result['diagnosis'] = self::diagnoseSourceConflict($request);
                        $cause = $result['diagnosis']['cause'];
                        $summary['source_conflicts_by_reason'][$cause] = ($summary['source_conflicts_by_reason'][$cause] ?? 0) + 1;
                    }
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

    /** Explain the existing source guard without changing its decision or persisting anything. */
    private static function diagnoseSourceConflict(UnifiedDeficiencyTask $request): array
    {
        $type = (string) ($request->metadata['document_type'] ?? '');
        $details = [
            'cause' => 'source_binding_invalid',
            'document_type' => $type,
            'source_id' => $request->taskable_id,
            'request_company_id' => $request->company_id,
            'source_company_id' => null,
            'request_expiry' => $request->metadata['cycle_expiry_date'] ?? null,
            'current_expiry' => null,
        ];

        if (! RenewalDocumentRegistry::isValidType($type)
            || $request->taskable_type !== RenewalDocumentRegistry::definition($type)['source_class']
            || (int) $request->taskable_id <= 0) {
            return $details;
        }

        $source = $request->taskable;
        if (! $source) {
            $details['cause'] = 'source_missing';

            return $details;
        }

        $details['current_expiry'] = RenewalDocumentRegistry::extractExpiryDate($type, $source);
        $details['source_company_id'] = RenewalDocumentRegistry::extractSourceCompanyId($type, $source);

        if (! RenewalDocumentRegistry::isSourceActiveForCompany($type, $source, (int) $request->company_id)) {
            $details['cause'] = match (true) {
                $details['source_company_id'] === null || $details['source_company_id'] <= 0 => 'source_company_or_employee_unavailable',
                $details['source_company_id'] !== (int) $request->company_id => 'source_company_changed',
                default => 'source_inactive',
            };
        } elseif ($details['current_expiry'] === null) {
            $details['cause'] = 'source_expiry_missing_or_invalid';
        } elseif ($details['current_expiry'] !== (string) $details['request_expiry']) {
            $details['cause'] = 'source_expiry_changed';
        } else {
            $details['cause'] = 'source_state_changed_during_diagnosis';
        }

        return $details;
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

        return DocumentRenewalPristineGuard::requestHistoryBlocker($request);
    }

    private static function requestStateBlocker(UnifiedDeficiencyTask $request): ?string
    {
        $bindingReason = DocumentRenewalPristineGuard::requestSourceBindingBlocker($request);
        if ($bindingReason !== null) {
            return $bindingReason === 'source_binding_invalid' ? 'source_conflict' : $bindingReason;
        }

        return DocumentRenewalPristineGuard::requestPristineStateBlocker($request);
    }

    private static function invoiceBlocker(UnifiedDeficiencyTask $request, ?Invoice $invoice): ?string
    {
        return DocumentRenewalPristineGuard::invoiceBlocker($request, $invoice);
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
