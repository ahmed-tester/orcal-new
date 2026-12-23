<?php

namespace App\Services\Tasks\Renewals\Requests;

use App\Enums\GeneralStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\UnifiedDeficiencyTask;
use App\Services\Tasks\Renewals\Access\RenewalClaimantResolver;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class RenewalScanner
{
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
            ? RenewalClaimantResolver::buildEligibleClaimantsResolver()
            : RenewalClaimantResolver::buildEligibleManagersResolver();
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

        // Preserve V1/V2 coexistence: existing open available V2 requests are still re-evaluated
        // even when global config is V1, excluding requests created in this scan and never reusing
        // cached recipient maps when new requests were created or when config is V1.
        if (! $dryRun && RenewalReevaluationService::hasOpenAvailableV2Requests(excludeRequestIds: $createdRequestIds)) {
            $reusableResolver = ($summary['created_count'] === 0 && $workflowVersion >= UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2)
                ? $eligibleResolver
                : null;
            $summary['reevaluation'] = RenewalReevaluationService::reevaluateAvailableRequests(
                excludeRequestIds: $createdRequestIds,
                claimantsResolver: $reusableResolver,
            );
        }

        return $summary;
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

        [$dueCandidates, $chunkKeys] = self::filterDueCandidates($type, $candidates, $effectiveSince, $summary);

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

            self::handleMissingCandidate($type, $candidate, $dryRun, $eligibleResolver, $summary, $createdRequestIds);
        }
    }

    /**
     * @param  array<int, array{source: Model, companyId: int, branchId: ?int, expiryDate: string, sourceLabel: string}>  $candidates
     * @return array{0: array<int, array{source: Model, companyId: int, branchId: ?int, expiryDate: string, sourceLabel: string, taskKey: string}>, 1: array<int, string>}
     */
    private static function filterDueCandidates(
        string $type,
        array $candidates,
        ?string $effectiveSince,
        array &$summary,
    ): array {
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

        return [$dueCandidates, $chunkKeys];
    }

    /**
     * @param  array{source: Model, companyId: int, branchId: ?int, expiryDate: string, sourceLabel: string, taskKey: string}  $candidate
     * @param  array<int, int>  $createdRequestIds
     */
    private static function handleMissingCandidate(
        string $type,
        array $candidate,
        bool $dryRun,
        \Closure $eligibleResolver,
        array &$summary,
        array &$createdRequestIds,
    ): void {
        /** @var Collection<int, Employee> $eligibleManagers */
        $eligibleManagers = $eligibleResolver($candidate['companyId'], $type);

        if ($dryRun) {
            $summary['created_count']++;
            $summary['by_type'][$type]['created']++;

            if ($eligibleManagers->isEmpty()) {
                $summary['unassignable_count']++;
                $summary['by_type'][$type]['unassignable']++;
            }

            return;
        }

        $result = RenewalRequestFactory::ensureRequest(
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
