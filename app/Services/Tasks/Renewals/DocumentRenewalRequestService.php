<?php

namespace App\Services\Tasks\Renewals;

use App\Models\Employee;
use App\Models\UnifiedDeficiencyTask;
use App\Services\Tasks\Renewals\Requests\RenewalReevaluationScheduler;
use App\Services\Tasks\Renewals\Requests\RenewalReevaluationService;
use App\Services\Tasks\Renewals\Requests\RenewalRequestFactory;
use App\Services\Tasks\Renewals\Requests\RenewalScanner;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class DocumentRenewalRequestService
{
    /**
     * Test-only hook to observe scheduled re-evaluation invocations and company scopes.
     *
     * @param  (\Closure(?array): array)|null  $runner
     */
    public static function setReevaluationRunnerForTesting(?\Closure $runner): void
    {
        RenewalReevaluationScheduler::setReevaluationRunnerForTesting($runner);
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
        return RenewalScanner::scan($types, $dryRun, $asOfDate, $sinceDate);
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
        RenewalReevaluationScheduler::scheduleReevaluationAfterCommit($companyIds);
    }

    /**
     * Re-evaluate open available v2 renewal requests in bounded chunks.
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
        return RenewalReevaluationService::reevaluateAvailableRequests(
            $companyIds,
            $excludeRequestIds,
            $claimantsResolver,
        );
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
        return RenewalRequestFactory::ensureRequest(
            documentType: $documentType,
            source: $source,
            companyId: $companyId,
            branchId: $branchId,
            expiryDate: $expiryDate,
            sourceLabel: $sourceLabel,
            precomputedEligibleManagers: $precomputedEligibleManagers,
        );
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
}
