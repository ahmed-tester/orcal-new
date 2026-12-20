<?php

namespace App\Services\Tasks\Renewals;

use App\Enums\GeneralStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\UnifiedDeficiencyTask;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DocumentRenewalRequestService
{
    private static bool $reevaluationScheduled = false;

    private static bool $reevaluateAllPending = false;

    /** @var array<int, true> */
    private static array $pendingReevaluationCompanyIds = [];

    /**
     * Scan whitelisted document types for due/expiring cycles.
     * When $dryRun is true, performs zero writes (no tasks, requests, invoices, or notifications).
     *
     * @param  array<int, string>|null  $types
     * @return array{
     *     dry_run: bool,
     *     as_of: string,
     *     lead_days: int,
     *     since_date: ?string,
     *     due_count: int,
     *     existing_count: int,
     *     created_count: int,
     *     unassignable_count: int,
     *     excluded_historical_count: int,
     *     missing_or_invalid_date_count: int,
     *     by_type: array<string, array{due: int, existing: int, created: int, unassignable: int, excluded_historical: int, invalid_date: int}>
     * }
     */
    public static function scan(
        ?array $types = null,
        bool $dryRun = false,
        ?Carbon $asOfDate = null,
        ?string $sinceDate = null,
    ): array {
        $today = ($asOfDate ? $asOfDate->copy() : Carbon::now(config('app.timezone')))->startOfDay();
        $leadDays = RenewalDocumentRegistry::leadDays();
        $cutoffDate = $today->copy()->addDays($leadDays)->toDateString();
        $effectiveSince = filled($sinceDate)
            ? Carbon::parse($sinceDate)->toDateString()
            : RenewalDocumentRegistry::trackingStartDate();

        $selectedTypes = $types !== null && $types !== []
            ? array_values(array_filter($types, fn (string $t) => RenewalDocumentRegistry::isValidType($t)))
            : RenewalDocumentRegistry::allTypes();

        $summary = [
            'dry_run' => $dryRun,
            'as_of' => $today->toDateString(),
            'lead_days' => $leadDays,
            'since_date' => $effectiveSince,
            'due_count' => 0,
            'existing_count' => 0,
            'created_count' => 0,
            'unassignable_count' => 0,
            'excluded_historical_count' => 0,
            'missing_or_invalid_date_count' => 0,
            'by_type' => [],
        ];

        $workflowVersion = RenewalDocumentRegistry::configuredWorkflowVersion();
        $eligibleResolver = $workflowVersion >= UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2
            ? DocumentRenewalAccessService::buildEligibleClaimantsResolver()
            : DocumentRenewalAccessService::buildEligibleManagersResolver();
        $createdRequestIds = [];

        foreach ($selectedTypes as $type) {
            $summary['by_type'][$type] = [
                'due' => 0,
                'existing' => 0,
                'created' => 0,
                'unassignable' => 0,
                'excluded_historical' => 0,
                'invalid_date' => 0,
            ];

            $def = RenewalDocumentRegistry::definition($type);

            match ($def['source_class']) {
                EmployeeDetail::class => self::scanEmployeeDetailType($type, $cutoffDate, $effectiveSince, $dryRun, $summary, $eligibleResolver, $createdRequestIds),
                Employee::class => self::scanEmployeeType($type, $cutoffDate, $effectiveSince, $dryRun, $summary, $eligibleResolver, $createdRequestIds),
                Company::class => self::scanCompanyType($type, $cutoffDate, $effectiveSince, $dryRun, $summary, $eligibleResolver, $createdRequestIds),
                default => null,
            };
        }

        if (! $dryRun && self::hasOpenAvailableV2Requests(excludeRequestIds: $createdRequestIds)) {
            $summary['reevaluation'] = self::reevaluateAvailableRequests(excludeRequestIds: $createdRequestIds);
        }

        return $summary;
    }

    /**
     * Schedule bounded re-evaluation of open available v2 requests AFTER the active
     * database transaction commits. Coalesces multiple mutations in the same request.
     *
     * @param  array<int, int>|null  $companyIds  Null means all companies with open available v2 requests
     */
    public static function scheduleReevaluationAfterCommit(?array $companyIds = null): void
    {
        if (! Schema::hasTable('unified_deficiency_tasks')) {
            return;
        }

        if ($companyIds === null) {
            self::$reevaluateAllPending = true;
        } else {
            foreach ($companyIds as $cid) {
                if ((int) $cid > 0) {
                    self::$pendingReevaluationCompanyIds[(int) $cid] = true;
                }
            }
        }

        if (self::$reevaluationScheduled) {
            return;
        }

        self::$reevaluationScheduled = true;

        DB::afterCommit(static function (): void {
            $all = self::$reevaluateAllPending;
            $ids = array_keys(self::$pendingReevaluationCompanyIds);
            self::$reevaluationScheduled = false;
            self::$reevaluateAllPending = false;
            self::$pendingReevaluationCompanyIds = [];

            if (! $all && $ids === []) {
                return;
            }

            if (! self::hasOpenAvailableV2Requests($all ? null : $ids)) {
                return;
            }

            self::reevaluateAvailableRequests($all ? null : $ids);
        });
    }

    /**
     * Re-evaluate open available v2 renewal requests in bounded chunks under row locks.
     *
     * @param  array<int, int>|null  $companyIds
     * @param  array<int, int>  $excludeRequestIds
     * @return array{checked: int, auto_assigned: int, unassignable: int, available_multiple: int, source_conflicts: int}
     */
    public static function reevaluateAvailableRequests(?array $companyIds = null, array $excludeRequestIds = []): array
    {
        $stats = [
            'checked' => 0,
            'auto_assigned' => 0,
            'unassignable' => 0,
            'available_multiple' => 0,
            'source_conflicts' => 0,
        ];

        $query = UnifiedDeficiencyTask::query()
            ->documentRenewals()
            ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE)
            ->whereNull('responsible_employee_id')
            ->where('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2);

        if ($companyIds !== null && $companyIds !== []) {
            $query->whereIn('company_id', array_values(array_unique(array_map('intval', $companyIds))));
        }

        if ($excludeRequestIds !== []) {
            $query->whereNotIn('id', array_values(array_unique(array_map('intval', $excludeRequestIds))));
        }

        $query->chunkById(100, function (Collection $requests) use (&$stats): void {
            foreach ($requests as $request) {
                $stats['checked']++;
                $result = DocumentRenewalClaimService::autoAssignSoleCandidate($request);

                match ($result['outcome']) {
                    'auto_assigned' => $stats['auto_assigned']++,
                    'unassignable' => $stats['unassignable']++,
                    'available_multiple' => $stats['available_multiple']++,
                    'source_conflict' => $stats['source_conflicts']++,
                    default => null,
                };
            }
        });

        return $stats;
    }

    /**
     * @param  array<int, int>|null  $companyIds
     * @param  array<int, int>  $excludeRequestIds
     */
    private static function hasOpenAvailableV2Requests(?array $companyIds = null, array $excludeRequestIds = []): bool
    {
        $query = UnifiedDeficiencyTask::query()
            ->documentRenewals()
            ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE)
            ->whereNull('responsible_employee_id')
            ->where('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2);

        if ($companyIds !== null && $companyIds !== []) {
            $query->whereIn('company_id', $companyIds);
        }

        if ($excludeRequestIds !== []) {
            $query->whereNotIn('id', $excludeRequestIds);
        }

        return $query->exists();
    }

    /**
     * Create or retrieve the single shared renewal request and its draft expense invoice
     * for a specific source document and expiry cycle.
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
        $sourceClass = $source::class;
        $sourceId = (int) $source->getKey();
        $taskKey = RenewalDocumentRegistry::buildTaskKey(
            companyId: $companyId,
            sourceClass: $sourceClass,
            sourceId: $sourceId,
            documentType: $documentType,
            expiryDate: $normalizedExpiry,
        );

        $workflowVersion = RenewalDocumentRegistry::configuredWorkflowVersion();
        $isV2 = $workflowVersion >= UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2;

        $eligibleCandidates = $precomputedEligibleManagers
            ?? ($isV2
                ? DocumentRenewalAccessService::eligibleClaimantsForCompany($companyId)
                : DocumentRenewalAccessService::eligibleManagersFor($companyId, $documentType));

        $existing = UnifiedDeficiencyTask::query()->where('task_key', $taskKey)->first();
        if ($existing) {
            return ['request' => $existing, 'created' => false, 'eligible_count' => $eligibleCandidates->count()];
        }

        try {
            $request = DB::transaction(function () use (
                $documentType,
                $source,
                $sourceClass,
                $sourceId,
                $companyId,
                $branchId,
                $normalizedExpiry,
                $sourceLabel,
                $taskKey,
                $workflowVersion,
                $isV2,
                $eligibleCandidates
            ): UnifiedDeficiencyTask {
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

                $already = UnifiedDeficiencyTask::query()->where('task_key', $taskKey)->lockForUpdate()->first();
                if ($already) {
                    return $already;
                }

                $typeLabel = RenewalDocumentRegistry::label($documentType);
                $docNumber = RenewalDocumentRegistry::extractDocumentNumber($documentType, $freshSource);
                $snapshot = RenewalDocumentRegistry::settingsSnapshot();

                $task = UnifiedDeficiencyTask::query()->create([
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
                        'unassignable' => $eligibleCandidates->isEmpty(),
                        'eligible_claimants_count' => $eligibleCandidates->count(),
                        'submission_version' => 0,
                        'submission_history' => [],
                    ],
                ]);

                $invoice = Invoice::query()->create([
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

                $meta = $task->metadata ?? [];
                $meta['invoice_id'] = $invoice->id;
                $task->update(['metadata' => $meta]);

                if ($isV2) {
                    if ($eligibleCandidates->count() === 1) {
                        /** @var Employee $soleEmployee */
                        $soleEmployee = $eligibleCandidates->first();
                        $assigned = DocumentRenewalClaimService::assignCreatedRequestToSoleCandidate($task, $soleEmployee);

                        return $assigned['request'];
                    }

                    if ($eligibleCandidates->isEmpty()) {
                        DB::afterCommit(function () use ($task): void {
                            DocumentRenewalNotificationService::notifyUnassignable($task);
                        });
                    } else {
                        DB::afterCommit(function () use ($task, $eligibleCandidates): void {
                            DocumentRenewalNotificationService::notifyAvailable($task, $eligibleCandidates);
                        });
                    }

                    return $task;
                }

                DB::afterCommit(function () use ($task, $eligibleCandidates): void {
                    DocumentRenewalNotificationService::notifyAvailable($task, $eligibleCandidates);
                });

                return $task;
            });

            return [
                'request' => $request,
                'created' => true,
                'eligible_count' => $eligibleCandidates->count(),
            ];
        } catch (QueryException $e) {
            $duplicate = UnifiedDeficiencyTask::query()->where('task_key', $taskKey)->first();
            if ($duplicate) {
                return [
                    'request' => $duplicate,
                    'created' => false,
                    'eligible_count' => $eligibleCandidates->count(),
                ];
            }

            throw $e;
        }
    }

    /**
     * Backward-compatible wrapper delegating to DocumentRenewalNotificationService.
     *
     * @param  Collection<int, Employee>|null  $precomputedEligibleManagers
     */
    public static function notifyEligibleManagers(
        UnifiedDeficiencyTask $request,
        string $documentType,
        ?Collection $precomputedEligibleManagers = null,
    ): void {
        DocumentRenewalNotificationService::notifyAvailable($request, $precomputedEligibleManagers);
    }

    private static function scanEmployeeDetailType(
        string $type,
        string $cutoffDate,
        ?string $effectiveSince,
        bool $dryRun,
        array &$summary,
        \Closure $eligibleResolver,
        array &$createdRequestIds,
    ): void {
        $def = RenewalDocumentRegistry::definition($type);
        $field = $def['expiry_field'];

        EmployeeDetail::query()
            ->whereNotNull($field)
            ->where($field, '<=', $cutoffDate)
            ->whereHas('employee', fn ($q) => $q->where('status', GeneralStatus::ACTIVE->value)->whereNotNull('company_id'))
            ->with(['employee.user', 'employee.company'])
            ->chunkById(200, function ($details) use ($type, $effectiveSince, $dryRun, &$summary, $eligibleResolver, &$createdRequestIds): void {
                $candidates = [];
                foreach ($details as $detail) {
                    $employee = $detail->employee;
                    if (! $employee || ! $employee->company_id) {
                        continue;
                    }

                    $expiry = RenewalDocumentRegistry::extractExpiryDate($type, $detail);
                    if ($expiry === null) {
                        $summary['missing_or_invalid_date_count']++;
                        $summary['by_type'][$type]['invalid_date']++;

                        continue;
                    }

                    $candidates[] = [
                        'source' => $detail,
                        'companyId' => (int) $employee->company_id,
                        'branchId' => $employee->branch_id ? (int) $employee->branch_id : null,
                        'expiryDate' => $expiry,
                        'sourceLabel' => $employee->user?->name ?? ('#'.$employee->id),
                    ];
                }

                self::processChunkCandidates($type, $candidates, $effectiveSince, $dryRun, $summary, $eligibleResolver, $createdRequestIds);
            });
    }

    private static function scanEmployeeType(
        string $type,
        string $cutoffDate,
        ?string $effectiveSince,
        bool $dryRun,
        array &$summary,
        \Closure $eligibleResolver,
        array &$createdRequestIds,
    ): void {
        $def = RenewalDocumentRegistry::definition($type);
        $field = $def['expiry_field'];

        Employee::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->whereNotNull('company_id')
            ->whereNotNull($field)
            ->where($field, '<=', $cutoffDate)
            ->with(['user', 'company'])
            ->chunkById(200, function ($employees) use ($type, $effectiveSince, $dryRun, &$summary, $eligibleResolver, &$createdRequestIds): void {
                $candidates = [];
                foreach ($employees as $employee) {
                    $expiry = RenewalDocumentRegistry::extractExpiryDate($type, $employee);
                    if ($expiry === null) {
                        $summary['missing_or_invalid_date_count']++;
                        $summary['by_type'][$type]['invalid_date']++;

                        continue;
                    }

                    $candidates[] = [
                        'source' => $employee,
                        'companyId' => (int) $employee->company_id,
                        'branchId' => $employee->branch_id ? (int) $employee->branch_id : null,
                        'expiryDate' => $expiry,
                        'sourceLabel' => $employee->user?->name ?? ('#'.$employee->id),
                    ];
                }

                self::processChunkCandidates($type, $candidates, $effectiveSince, $dryRun, $summary, $eligibleResolver, $createdRequestIds);
            });
    }

    private static function scanCompanyType(
        string $type,
        string $cutoffDate,
        ?string $effectiveSince,
        bool $dryRun,
        array &$summary,
        \Closure $eligibleResolver,
        array &$createdRequestIds,
    ): void {
        $def = RenewalDocumentRegistry::definition($type);

        $query = Company::query()->where('status', GeneralStatus::ACTIVE->value);

        if ($def['json_path'] === null) {
            $query->whereNotNull($def['expiry_field'])
                ->where($def['expiry_field'], '<=', $cutoffDate);
        } else {
            $query->whereNotNull('metadata');
        }

        $query->chunkById(200, function ($companies) use ($type, $def, $cutoffDate, $effectiveSince, $dryRun, &$summary, $eligibleResolver, &$createdRequestIds): void {
            $candidates = [];
            foreach ($companies as $company) {
                if ($def['json_path'] !== null) {
                    $raw = data_get($company->metadata, $def['json_path']);
                    if ($raw === null || $raw === '') {
                        continue;
                    }

                    $expiry = RenewalDocumentRegistry::extractExpiryDate($type, $company);
                    if ($expiry === null) {
                        $summary['missing_or_invalid_date_count']++;
                        $summary['by_type'][$type]['invalid_date']++;

                        continue;
                    }

                    if ($expiry > $cutoffDate) {
                        continue;
                    }
                } else {
                    $expiry = RenewalDocumentRegistry::extractExpiryDate($type, $company);
                    if ($expiry === null) {
                        $summary['missing_or_invalid_date_count']++;
                        $summary['by_type'][$type]['invalid_date']++;

                        continue;
                    }
                }

                $candidates[] = [
                    'source' => $company,
                    'companyId' => (int) $company->id,
                    'branchId' => null,
                    'expiryDate' => $expiry,
                    'sourceLabel' => (string) ($company->trade_name ?: ('#'.$company->id)),
                ];
            }

            self::processChunkCandidates($type, $candidates, $effectiveSince, $dryRun, $summary, $eligibleResolver, $createdRequestIds);
        });
    }

    /**
     * @param  array<int, array{source: Model, companyId: int, branchId: ?int, expiryDate: string, sourceLabel: string}>  $candidates
     * @param  array<int, int>  $createdRequestIds
     */
    private static function processChunkCandidates(
        string $type,
        array $candidates,
        ?string $effectiveSince,
        bool $dryRun,
        array &$summary,
        \Closure $eligibleResolver,
        array &$createdRequestIds,
    ): void {
        if ($candidates === []) {
            return;
        }

        $dueCandidates = [];
        $chunkKeys = [];

        foreach ($candidates as $candidate) {
            if ($effectiveSince !== null && $candidate['expiryDate'] < $effectiveSince) {
                $summary['excluded_historical_count']++;
                $summary['by_type'][$type]['excluded_historical']++;

                continue;
            }

            $summary['due_count']++;
            $summary['by_type'][$type]['due']++;

            $taskKey = RenewalDocumentRegistry::buildTaskKey(
                companyId: $candidate['companyId'],
                sourceClass: $candidate['source']::class,
                sourceId: (int) $candidate['source']->getKey(),
                documentType: $type,
                expiryDate: $candidate['expiryDate'],
            );

            $candidate['taskKey'] = $taskKey;
            $chunkKeys[] = $taskKey;
            $dueCandidates[] = $candidate;
        }

        if ($dueCandidates === []) {
            return;
        }

        $existingKeys = UnifiedDeficiencyTask::query()
            ->whereIn('task_key', $chunkKeys)
            ->pluck('task_key')
            ->flip()
            ->all();

        foreach ($dueCandidates as $candidate) {
            if (isset($existingKeys[$candidate['taskKey']])) {
                $summary['existing_count']++;
                $summary['by_type'][$type]['existing']++;

                continue;
            }

            /** @var Collection<int, Employee> $eligibleManagers */
            $eligibleManagers = $eligibleResolver($candidate['companyId'], $type);

            if ($dryRun) {
                $summary['created_count']++;
                $summary['by_type'][$type]['created']++;

                if ($eligibleManagers->isEmpty()) {
                    $summary['unassignable_count']++;
                    $summary['by_type'][$type]['unassignable']++;
                }

                continue;
            }

            $result = self::ensureRequest(
                documentType: $type,
                source: $candidate['source'],
                companyId: $candidate['companyId'],
                branchId: $candidate['branchId'],
                expiryDate: $candidate['expiryDate'],
                sourceLabel: $candidate['sourceLabel'],
                precomputedEligibleManagers: $eligibleManagers,
            );

            if ($result['created']) {
                $summary['created_count']++;
                $summary['by_type'][$type]['created']++;
                $createdRequestIds[] = (int) $result['request']->id;
            } else {
                $summary['existing_count']++;
                $summary['by_type'][$type]['existing']++;
            }

            if ($result['eligible_count'] === 0) {
                $summary['unassignable_count']++;
                $summary['by_type'][$type]['unassignable']++;
            }
        }
    }
}
