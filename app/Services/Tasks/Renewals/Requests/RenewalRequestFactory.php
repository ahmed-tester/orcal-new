<?php

namespace App\Services\Tasks\Renewals\Requests;

use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\UnifiedDeficiencyTask;
use App\Services\Tasks\Renewals\Access\RenewalClaimantResolver;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RenewalRequestFactory
{
    /**
     * Create or retrieve the single shared renewal request and its draft expense invoice
     * for a specific source document and expiry cycle.
     *
     * Preserves the three distinct existing-request return paths:
     * 1. Found before transaction (live eligible count).
     * 2. Found under lockForUpdate inside transaction (stored metadata count).
     * 3. Found after QueryException unique-key collision (stored metadata count).
     *
     * @param  Collection<int, Employee>|null  $precomputedEligibleManagers
     * @return array{request: UnifiedDeficiencyTask, created: bool, eligible_count: int}
     */
    public static function ensureRequest(
        string $documentType,
        Model $source,
        int $companyId,
        ?int $branchId,
        string $expiryDate,
        string $sourceLabel,
        ?Collection $precomputedEligibleManagers = null,
    ): array {
        $normalizedExpiry = Carbon::parse($expiryDate)->toDateString();
        $taskKey = RenewalDocumentRegistry::buildTaskKey(
            companyId: $companyId,
            sourceClass: $source::class,
            sourceId: (int) $source->getKey(),
            documentType: $documentType,
            expiryDate: $normalizedExpiry,
        );

        $workflowVersion = RenewalDocumentRegistry::configuredWorkflowVersion();
        $isV2 = $workflowVersion >= UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2;
        $v1EligibleManagers = ! $isV2
            ? ($precomputedEligibleManagers ?? RenewalClaimantResolver::eligibleManagersFor($companyId, $documentType))
            : null;

        // Path 1: Pre-transaction check — preserves live/precomputed eligible_count semantics
        $existing = UnifiedDeficiencyTask::query()->where('task_key', $taskKey)->first();
        if ($existing) {
            $existingCount = $isV2
                ? ($precomputedEligibleManagers !== null
                    ? $precomputedEligibleManagers->count()
                    : RenewalClaimantResolver::eligibleClaimantsForCompany($companyId)->count())
                : $v1EligibleManagers->count();

            return ['request' => $existing, 'created' => false, 'eligible_count' => $existingCount];
        }

        try {
            return DB::transaction(function () use (
                $documentType, $source, $companyId, $branchId, $normalizedExpiry, $sourceLabel,
                $taskKey, $workflowVersion, $isV2, $v1EligibleManagers
            ): array {
                $freshSource = self::assertFreshSourceValid($source, $documentType, $companyId, $normalizedExpiry);

                // Path 2: Found under row lock inside transaction — preserves metadata count semantics
                $already = UnifiedDeficiencyTask::query()->where('task_key', $taskKey)->lockForUpdate()->first();
                if ($already) {
                    return [
                        'request' => $already,
                        'created' => false,
                        'eligible_count' => (int) ($already->metadata['eligible_claimants_count'] ?? 0),
                    ];
                }

                return self::createLockedRequestWithInvoice(
                    documentType: $documentType,
                    freshSource: $freshSource,
                    sourceClass: $source::class,
                    sourceId: (int) $source->getKey(),
                    companyId: $companyId,
                    branchId: $branchId,
                    normalizedExpiry: $normalizedExpiry,
                    sourceLabel: $sourceLabel,
                    taskKey: $taskKey,
                    workflowVersion: $workflowVersion,
                    isV2: $isV2,
                    v1EligibleManagers: $v1EligibleManagers,
                );
            });
        } catch (QueryException $e) {
            // Path 3: Concurrent unique task_key collision — preserves metadata count semantics
            $duplicate = UnifiedDeficiencyTask::query()->where('task_key', $taskKey)->first();
            if ($duplicate) {
                return [
                    'request' => $duplicate,
                    'created' => false,
                    'eligible_count' => (int) ($duplicate->metadata['eligible_claimants_count'] ?? 0),
                ];
            }

            throw $e;
        }
    }

    /**
     * Create the renewal request and its draft expense invoice atomically inside the active
     * locked transaction, then finalize V2 evaluation or schedule V1 after-commit notifications.
     *
     * @param  Collection<int, Employee>|null  $v1EligibleManagers
     * @return array{request: UnifiedDeficiencyTask, created: bool, eligible_count: int}
     */
    private static function createLockedRequestWithInvoice(
        string $documentType,
        Model $freshSource,
        string $sourceClass,
        int $sourceId,
        int $companyId,
        ?int $branchId,
        string $normalizedExpiry,
        string $sourceLabel,
        string $taskKey,
        int $workflowVersion,
        bool $isV2,
        ?Collection $v1EligibleManagers,
    ): array {
        $typeLabel = RenewalDocumentRegistry::label($documentType);

        $task = self::createRenewalTaskRecord(
            companyId: $companyId,
            sourceClass: $sourceClass,
            sourceId: $sourceId,
            taskKey: $taskKey,
            documentType: $documentType,
            typeLabel: $typeLabel,
            sourceLabel: $sourceLabel,
            normalizedExpiry: $normalizedExpiry,
            branchId: $branchId,
            freshSource: $freshSource,
            workflowVersion: $workflowVersion,
            isV2: $isV2,
            v1EligibleManagers: $v1EligibleManagers,
        );

        $invoice = self::createDraftRenewalInvoice(
            companyId: $companyId,
            branchId: $branchId,
            freshSource: $freshSource,
            task: $task,
            documentType: $documentType,
            typeLabel: $typeLabel,
            sourceLabel: $sourceLabel,
            normalizedExpiry: $normalizedExpiry,
            workflowVersion: $workflowVersion,
        );

        $meta = $task->metadata ?? [];
        $meta['invoice_id'] = $invoice->id;
        $task->update(['metadata' => $meta]);

        if ($isV2) {
            $evaluated = DocumentRenewalClaimService::evaluateLockedV2Request($task);

            return [
                'request' => $evaluated['request'],
                'created' => true,
                'eligible_count' => $evaluated['eligible_count'],
            ];
        }

        DB::afterCommit(function () use ($task, $v1EligibleManagers): void {
            DocumentRenewalNotificationService::notifyAvailable($task, $v1EligibleManagers);
        });

        return [
            'request' => $task,
            'created' => true,
            'eligible_count' => $v1EligibleManagers->count(),
        ];
    }

    private static function assertFreshSourceValid(
        Model $source,
        string $documentType,
        int $companyId,
        string $normalizedExpiry,
    ): Model {
        $freshSource = $source->fresh();
        if (! $freshSource) {
            throw new \RuntimeException('Source record no longer exists.');
        }

        if (! RenewalDocumentRegistry::isSourceActiveForCompany($documentType, $freshSource, $companyId)) {
            throw new \RuntimeException('Source record is inactive or moved to another company during scan.');
        }

        $currentExpiry = RenewalDocumentRegistry::extractExpiryDate($documentType, $freshSource);
        if ($currentExpiry !== $normalizedExpiry) {
            throw new \RuntimeException('Source expiry date changed during scan.');
        }

        return $freshSource;
    }

    /**
     * @param  Collection<int, Employee>|null  $v1EligibleManagers
     */
    private static function createRenewalTaskRecord(
        int $companyId,
        string $sourceClass,
        int $sourceId,
        string $taskKey,
        string $documentType,
        string $typeLabel,
        string $sourceLabel,
        string $normalizedExpiry,
        ?int $branchId,
        Model $freshSource,
        int $workflowVersion,
        bool $isV2,
        ?Collection $v1EligibleManagers,
    ): UnifiedDeficiencyTask {
        $docNumber = RenewalDocumentRegistry::extractDocumentNumber($documentType, $freshSource);
        $snapshot = RenewalDocumentRegistry::settingsSnapshot();

        return UnifiedDeficiencyTask::query()->create([
            'company_id' => $companyId,
            'taskable_type' => $sourceClass,
            'taskable_id' => $sourceId,
            'service_transaction_id' => null,
            'task_key' => $taskKey,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => __('document_renewals.request.title_format', [
                'type' => $typeLabel,
                'target' => $sourceLabel,
            ]),
            'description' => __('document_renewals.request.description_format', [
                'type' => $typeLabel,
                'target' => $sourceLabel,
                'expiry' => $normalizedExpiry,
            ]),
            'responsible_employee_id' => null,
            'assigned_by_user_id' => null,
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            'due_date' => null,
            'metadata' => [
                'workflow_version' => $workflowVersion,
                'document_type' => $documentType,
                'cycle_expiry_date' => $normalizedExpiry,
                'document_number' => $docNumber,
                'source_label' => $sourceLabel,
                'branch_id' => $branchId,
                'settings_snapshot' => $snapshot,
                'unassignable' => $isV2 ? false : $v1EligibleManagers->isEmpty(),
                'eligible_claimants_count' => $isV2 ? -1 : $v1EligibleManagers->count(),
                'submission_version' => 0,
                'submission_history' => [],
            ],
        ]);
    }

    private static function createDraftRenewalInvoice(
        int $companyId,
        ?int $branchId,
        Model $freshSource,
        UnifiedDeficiencyTask $task,
        string $documentType,
        string $typeLabel,
        string $sourceLabel,
        string $normalizedExpiry,
        int $workflowVersion,
    ): Invoice {
        return Invoice::query()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'invoice_type_id' => null,
            'customer_id' => null,
            'employee_id' => $freshSource instanceof Employee
                ? $freshSource->id
                : ($freshSource instanceof EmployeeDetail ? $freshSource->employee_id : null),
            'issue_date' => Carbon::now(config('app.timezone'))->toDateString(),
            'total_amount' => 0.00,
            'paid_amount' => 0.00,
            'remaining_amount' => 0.00,
            'is_paid_by_applicant' => false,
            'created_by' => null,
            'notes' => __('document_renewals.invoice.draft_notes', [
                'type' => $typeLabel,
                'target' => $sourceLabel,
            ]),
            'metadata' => [
                'document_purpose' => Invoice::PURPOSE_RENEWAL_EXPENSE,
                'workflow_version' => $workflowVersion,
                'renewal_request_id' => $task->id,
                'document_type' => $documentType,
                'cycle_expiry_date' => $normalizedExpiry,
                'renewal_workflow_status' => 'draft',
                'renewal_fee_mode' => null,
            ],
        ]);
    }
}
