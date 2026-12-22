<?php

namespace App\Services\Tasks\Renewals;

use App\Enums\GeneralStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\UnifiedDeficiencyTask;
use Carbon\Carbon;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DocumentRenewalRequestService
{
    /** @var \WeakMap<DatabaseTransactionRecord, object>|null */
    private static ?\WeakMap $transactionBuckets = null;

    /** @var (\Closure(?array): array)|null */
    private static ?\Closure $reevaluationRunnerForTesting = null;

    /**
     * Test-only hook to observe scheduled re-evaluation invocations and company scopes.
     *
     * @param  (\Closure(?array): array)|null  $runner
     */
    public static function setReevaluationRunnerForTesting(?\Closure $runner): void
    {
        self::$reevaluationRunnerForTesting = $runner;
    }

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
            $reusableResolver = ($summary['created_count'] === 0 && $workflowVersion >= UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2)
                ? $eligibleResolver
                : null;
            $summary['reevaluation'] = self::reevaluateAvailableRequests(
                excludeRequestIds: $createdRequestIds,
                claimantsResolver: $reusableResolver,
            );
        }

        return $summary;
    }

    /**
     * Schedule bounded re-evaluation of open available v2 requests AFTER the active
     * outer database transaction commits. Coalesces only contributions from transaction
     * levels that actually commit, and cleans up safely on full or nested rollback.
     *
     * @param  array<int, int>|null  $companyIds  Null means all companies with open available v2 requests
     */
    public static function scheduleReevaluationAfterCommit(?array $companyIds = null): void
    {
        if (! Schema::hasTable('unified_deficiency_tasks')) {
            return;
        }

        $isAll = $companyIds === null;
        $normalizedIds = $isAll
            ? []
            : array_values(array_unique(array_filter(array_map('intval', $companyIds), static fn (int $cid): bool => $cid > 0)));

        if (! $isAll && $normalizedIds === []) {
            return;
        }

        $manager = app()->bound('db.transactions') ? app('db.transactions') : null;
        if (! $manager instanceof DatabaseTransactionsManager) {
            DB::afterCommit(static function () use ($isAll, $normalizedIds): void {
                self::executeScheduledReevaluation($isAll ? null : $normalizedIds);
            });

            return;
        }

        $connectionName = DB::connection()->getName();
        $pending = $manager->callbackApplicableTransactions()
            ->filter(static fn (DatabaseTransactionRecord $t): bool => $t->connection === $connectionName)
            ->values();

        if ($pending->isEmpty()) {
            self::executeScheduledReevaluation($isAll ? null : $normalizedIds);

            return;
        }

        $applicableIds = [];
        foreach ($pending as $record) {
            $applicableIds[spl_object_id($record)] = true;
        }

        /** @var DatabaseTransactionRecord $current */
        $current = $pending->last();
        $root = $current;
        while ($root->parent instanceof DatabaseTransactionRecord && isset($applicableIds[spl_object_id($root->parent)])) {
            $root = $root->parent;
        }

        self::$transactionBuckets ??= new \WeakMap;

        if (! isset(self::$transactionBuckets[$root])) {
            self::$transactionBuckets[$root] = (object) [
                'all' => false,
                'companyIds' => [],
            ];

            $root->addCallback(static function () use ($root): void {
                if (self::$transactionBuckets === null || ! isset(self::$transactionBuckets[$root])) {
                    return;
                }

                $state = self::$transactionBuckets[$root];
                unset(self::$transactionBuckets[$root]);

                $targetIds = $state->all ? null : array_keys($state->companyIds);
                if (! $state->all && $targetIds === []) {
                    return;
                }

                self::executeScheduledReevaluation($targetIds);
            });

            $root->addCallbackForRollback(static function () use ($root): void {
                if (self::$transactionBuckets !== null) {
                    unset(self::$transactionBuckets[$root]);
                }
            });
        }

        if ($current === $root) {
            $state = self::$transactionBuckets[$root];
            if ($isAll) {
                $state->all = true;
            } else {
                foreach ($normalizedIds as $cid) {
                    $state->companyIds[$cid] = true;
                }
            }

            return;
        }

        // Nested transaction: only merge into the root bucket if this nested level commits
        // AND is not later discarded by an ancestor rollback.
        $current->addCallback(static function () use ($root, $isAll, $normalizedIds): void {
            if (self::$transactionBuckets === null || ! isset(self::$transactionBuckets[$root])) {
                return;
            }

            $state = self::$transactionBuckets[$root];
            if ($isAll) {
                $state->all = true;
            } else {
                foreach ($normalizedIds as $cid) {
                    $state->companyIds[$cid] = true;
                }
            }
        });
    }

    /**
     * @param  array<int, int>|null  $companyIds
     */
    private static function executeScheduledReevaluation(?array $companyIds): void
    {
        if (self::$reevaluationRunnerForTesting !== null) {
            (self::$reevaluationRunnerForTesting)($companyIds);

            return;
        }

        if (! self::hasOpenAvailableV2Requests($companyIds)) {
            return;
        }

        self::reevaluateAvailableRequests($companyIds);
    }

    /**
     * Re-evaluate open available v2 renewal requests in bounded chunks.
     * Pre-classifies requests per company using a single batch resolver and batch
     * notification deduplication check, entering locked transactions only when
     * auto-assignment (sole candidate), metadata changes, source conflicts, or
     * newly eligible notification recipients require action.
     *
     * @param  array<int, int>|null  $companyIds
     * @param  array<int, int>  $excludeRequestIds
     * @param  (\Closure(int, string=): Collection<int, Employee>)|null  $claimantsResolver
     * @return array{checked: int, auto_assigned: int, unassignable: int, available_multiple: int, source_conflicts: int}
     */
    public static function reevaluateAvailableRequests(
        ?array $companyIds = null,
        array $excludeRequestIds = [],
        ?\Closure $claimantsResolver = null,
    ): array {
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

        $resolver = $claimantsResolver ?? DocumentRenewalAccessService::buildEligibleClaimantsResolver();
        $cachedSuperAdmins = null;

        $query->chunkById(100, function (Collection $requests) use (&$stats, $resolver, &$cachedSuperAdmins): void {
            if ($requests->isEmpty()) {
                return;
            }

            /** @var array<int, Collection<int, Employee>> $claimantsByCompany */
            $claimantsByCompany = [];
            $needsSuperAdmins = false;

            foreach ($requests as $request) {
                $cid = (int) $request->company_id;
                if (! isset($claimantsByCompany[$cid])) {
                    $claimantsByCompany[$cid] = $resolver($cid, '');
                }
                if ($claimantsByCompany[$cid]->isEmpty()) {
                    $needsSuperAdmins = true;
                }
            }

            if ($needsSuperAdmins && $cachedSuperAdmins === null) {
                $cachedSuperAdmins = DocumentRenewalNotificationService::activeSuperAdmins();
            }

            // Collect all (recipient_user_id, dedup_key) pairs for batch delivery check
            $dedupPairs = [];
            $requestExpectedRecipients = [];

            foreach ($requests as $request) {
                $reqId = (int) $request->getKey();
                $cid = (int) $request->company_id;
                $claimants = $claimantsByCompany[$cid];
                $count = $claimants->count();
                $version = (int) ($request->metadata['submission_version'] ?? 0);

                if ($count === 0) {
                    $expectedKeys = [];
                    foreach ($cachedSuperAdmins ?? collect() as $admin) {
                        $uid = (int) $admin->getKey();
                        $key = DocumentRenewalNotificationService::requestDedupKey($request, 'unassignable', $version, $uid);
                        $dedupPairs[] = ['user_id' => $uid, 'dedup_key' => $key];
                        $expectedKeys[] = $uid.'|'.$key;
                    }
                    $requestExpectedRecipients[$reqId] = $expectedKeys;
                } elseif ($count > 1) {
                    $expectedKeys = [];
                    $seenUserIds = [];
                    foreach ($claimants as $emp) {
                        $u = $emp->user;
                        if (! $u || ! DocumentRenewalAccessService::isUserActive($u)) {
                            continue;
                        }
                        $uid = (int) $u->getKey();
                        if (isset($seenUserIds[$uid])) {
                            continue;
                        }
                        $seenUserIds[$uid] = true;
                        $key = DocumentRenewalNotificationService::requestDedupKey($request, 'available', $version, $uid);
                        $dedupPairs[] = ['user_id' => $uid, 'dedup_key' => $key];
                        $expectedKeys[] = $uid.'|'.$key;
                    }
                    $requestExpectedRecipients[$reqId] = $expectedKeys;
                }
            }

            $deliveredMap = DocumentRenewalNotificationService::alreadyDeliveredMany($dedupPairs);

            foreach ($requests as $request) {
                $stats['checked']++;
                $reqId = (int) $request->getKey();
                $cid = (int) $request->company_id;
                $claimants = $claimantsByCompany[$cid];
                $count = $claimants->count();
                $meta = is_array($request->metadata) ? $request->metadata : [];

                if ($count === 0) {
                    $metaMatches = ! empty($meta['unassignable'])
                        && (int) ($meta['eligible_claimants_count'] ?? -1) === 0
                        && empty($meta['source_conflict']);
                    $allDelivered = true;
                    foreach ($requestExpectedRecipients[$reqId] ?? [] as $lookup) {
                        if (! isset($deliveredMap[$lookup])) {
                            $allDelivered = false;
                            break;
                        }
                    }

                    if ($metaMatches && $allDelivered) {
                        $stats['unassignable']++;

                        continue;
                    }

                    $result = DocumentRenewalClaimService::autoAssignSoleCandidate($request, $cachedSuperAdmins, $deliveredMap);
                } elseif ($count > 1) {
                    $metaMatches = empty($meta['unassignable'])
                        && (int) ($meta['eligible_claimants_count'] ?? -1) === $count
                        && empty($meta['source_conflict']);
                    $allDelivered = true;
                    foreach ($requestExpectedRecipients[$reqId] ?? [] as $lookup) {
                        if (! isset($deliveredMap[$lookup])) {
                            $allDelivered = false;
                            break;
                        }
                    }

                    if ($metaMatches && $allDelivered) {
                        $stats['available_multiple']++;

                        continue;
                    }

                    $result = DocumentRenewalClaimService::autoAssignSoleCandidate($request, null, $deliveredMap);
                } else {
                    // Sole candidate (count === 1): ALWAYS verify live under lock before auto-assigning
                    $result = DocumentRenewalClaimService::autoAssignSoleCandidate($request, $cachedSuperAdmins, $deliveredMap);
                }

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

        $v1EligibleManagers = ! $isV2
            ? ($precomputedEligibleManagers ?? DocumentRenewalAccessService::eligibleManagersFor($companyId, $documentType))
            : null;

        $existing = UnifiedDeficiencyTask::query()->where('task_key', $taskKey)->first();
        if ($existing) {
            $existingCount = $isV2
                ? ($precomputedEligibleManagers !== null
                    ? $precomputedEligibleManagers->count()
                    : DocumentRenewalAccessService::eligibleClaimantsForCompany($companyId)->count())
                : $v1EligibleManagers->count();

            return ['request' => $existing, 'created' => false, 'eligible_count' => $existingCount];
        }

        try {
            $txResult = DB::transaction(function () use (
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
                $v1EligibleManagers
            ): array {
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
                    return [
                        'request' => $already,
                        'created' => false,
                        'eligible_count' => (int) ($already->metadata['eligible_claimants_count'] ?? 0),
                    ];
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
                        'unassignable' => $isV2 ? false : $v1EligibleManagers->isEmpty(),
                        'eligible_claimants_count' => $isV2 ? -1 : $v1EligibleManagers->count(),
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
            });

            return $txResult;
        } catch (QueryException $e) {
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
