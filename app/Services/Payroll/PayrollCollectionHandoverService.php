<?php

namespace App\Services\Payroll;

use App\Enums\GeneralStatus;
use App\Models\Branch;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\PayrollCollectionReceiptConnector;
use App\Services\ServiceTransactions\ServiceFinancialWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Isolated payroll-collection handover guard, deliverer eligibility, branch
 * validation, idempotent replay verification, historical collector naming,
 * and UI query helpers. Keeps CashHandoverService focused on shared logic.
 */
class PayrollCollectionHandoverService
{
    public static function isPayrollCollectionHandover(CashHandover $handover): bool
    {
        $metaSource = is_array($handover->metadata) ? ($handover->metadata['source_type'] ?? null) : null;
        if ($metaSource !== null && $metaSource !== '' && $metaSource !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION) {
            return false;
        }

        if ($handover->exists) {
            $sourceTypes = CashHandoverItem::query()
                ->join('financial_receipts', 'financial_receipts.id', '=', 'cash_handover_items.financial_receipt_id')
                ->where('cash_handover_items.cash_handover_id', $handover->getKey())
                ->distinct()
                ->pluck('financial_receipts.source_type')
                ->all();

            if ($sourceTypes !== []) {
                return count($sourceTypes) === 1
                    && (string) $sourceTypes[0] === FinancialReceipt::SOURCE_PAYROLL_COLLECTION;
            }
        }

        return $metaSource === FinancialReceipt::SOURCE_PAYROLL_COLLECTION;
    }

    /** Detect payroll content even in a historical voucher with inconsistent metadata or mixed sources. */
    public static function containsPayrollCollection(CashHandover $handover): bool
    {
        return ($handover->metadata['source_type'] ?? null) === FinancialReceipt::SOURCE_PAYROLL_COLLECTION
            || $handover->items()->whereHas('receipt', fn ($query) => $query->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION))->exists();
    }

    /**
     * Validate every payroll receipt's branch integrity and forbid mixing different
     * branches or branched + branchless receipts in one handover voucher.
     *
     * @param  Collection<int, FinancialReceipt>  $receipts
     */
    public static function validateBranches(Collection $receipts, int $companyId): ?int
    {
        $normalizedBranch = null;
        $hasFirst = false;

        foreach ($receipts as $receipt) {
            $rawBranch = $receipt->getAttribute('branch_id');
            if ($rawBranch !== null) {
                if (! is_numeric($rawBranch) || (int) $rawBranch <= 0) {
                    throw ValidationException::withMessages([
                        'items' => __('financial.errors.payroll_handover_invalid_branch'),
                    ]);
                }

                $branchId = (int) $rawBranch;
            } else {
                $branchId = null;
            }

            if (! $hasFirst) {
                $normalizedBranch = $branchId;
                $hasFirst = true;
            } elseif ($normalizedBranch !== $branchId) {
                throw ValidationException::withMessages([
                    'items' => __('financial.errors.payroll_handover_mixed_branches'),
                ]);
            }
        }

        if ($normalizedBranch !== null
            && ! Branch::query()->whereKey($normalizedBranch)->where('company_id', $companyId)->exists()) {
            throw ValidationException::withMessages([
                'items' => __('financial.errors.payroll_handover_invalid_branch'),
            ]);
        }

        return $normalizedBranch;
    }

    /** Validate a stored payroll voucher against all its locked receipts, even for super admins. */
    public static function validateStoredContext(CashHandover $handover, Collection $receipts, int $itemCount): bool
    {
        $source = $handover->metadata['source_type'] ?? null;
        $hasPayroll = $source === FinancialReceipt::SOURCE_PAYROLL_COLLECTION
            || $receipts->contains(fn (FinancialReceipt $receipt): bool => $receipt->source_type === FinancialReceipt::SOURCE_PAYROLL_COLLECTION);

        if (! $hasPayroll) {
            return false;
        }

        if (($source !== null && $source !== '' && $source !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
            || $receipts->isEmpty() || $receipts->count() !== $itemCount
            || $receipts->contains(fn (FinancialReceipt $receipt): bool => $receipt->source_type !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION
                || (int) $receipt->company_id !== (int) $handover->company_id
                || (int) $receipt->collector_employee_id !== (int) $handover->collector_employee_id)) {
            throw ValidationException::withMessages(['items' => __('financial.errors.handover_receipt_mismatch')]);
        }

        $branch = static::validateBranches($receipts, (int) $handover->company_id);
        $storedBranch = $handover->getAttribute('branch_id');

        if (($storedBranch !== null && (! is_numeric($storedBranch) || (int) $storedBranch <= 0))
            || ($storedBranch === null ? null : (int) $storedBranch) !== $branch) {
            throw ValidationException::withMessages(['items' => __('financial.errors.payroll_handover_invalid_branch')]);
        }

        return true;
    }

    /**
     * Enforce ownership/management rules and explicit deliverer eligibility for
     * payroll collection handovers.
     *
     * @param  array<string, mixed>  $options
     */
    public static function validateActorAndDeliverer(
        ?User $user,
        int $companyId,
        int $collectorId,
        array $options,
    ): int {
        if (! $user) {
            throw new AuthorizationException(__('financial.errors.unauthenticated'));
        }

        $auth = app(CompanyAuthorizationService::class);
        $isManager = $user->isSuperAdmin() || $auth->managesCompany($user, $companyId, fresh: true);
        $actorEmployee = PayrollCollectionReceiptConnector::resolveActiveCollectorEmployee($user);
        $isOwnCustody = $actorEmployee !== null && (int) $actorEmployee->id === $collectorId;

        if (! $isOwnCustody && ! $isManager) {
            throw new AuthorizationException(__('financial.errors.payroll_handover_collector_mismatch'));
        }

        $hasExplicitDeliverer = array_key_exists('delivered_by_employee_id', $options)
            && $options['delivered_by_employee_id'] !== null
            && $options['delivered_by_employee_id'] !== '';

        if (! $isManager) {
            if ($hasExplicitDeliverer
                && (! is_numeric($options['delivered_by_employee_id'])
                    || (int) $options['delivered_by_employee_id'] !== (int) $actorEmployee->id)) {
                throw ValidationException::withMessages([
                    'delivered_by_employee_id' => __('financial.errors.payroll_handover_deliverer_must_match_actor'),
                ]);
            }

            return (int) $actorEmployee->id;
        }

        if (! $isOwnCustody) {
            if (! $hasExplicitDeliverer) {
                throw ValidationException::withMessages([
                    'delivered_by_employee_id' => __('financial.errors.payroll_handover_deliverer_required'),
                ]);
            }

            return static::assertEligibleDeliverer($user, $options['delivered_by_employee_id']);
        }

        if (! $hasExplicitDeliverer) {
            return (int) $actorEmployee->id;
        }

        return static::assertEligibleDeliverer($user, $options['delivered_by_employee_id']);
    }

    /**
     * Re-authorize and verify a payroll handover idempotent replay without
     * re-checking already reserved custody or rewriting historical fingerprints.
     *
     * @param  list<int>  $receiptIds
     * @param  array<int|string, float>  $receiptAmounts
     * @param  array<string, mixed>  $options
     */
    public static function verifyReplay(
        CashHandover $existing,
        array $receiptIds,
        array $receiptAmounts,
        array $options,
        string $legacyFingerprint,
        ?User $user,
    ): CashHandover {
        if (! $user) {
            throw new AuthorizationException(__('financial.errors.unauthenticated'));
        }

        $storedItems = $existing->items()->orderBy('financial_receipt_id')->lockForUpdate()->get();
        $receipts = FinancialReceipt::whereIn('id', $receiptIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($receipts->count() !== count($receiptIds)) {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.request_key_reused'),
            ]);
        }

        $companyId = (int) $receipts->first()->company_id;
        $collectorId = (int) $receipts->first()->collector_employee_id;

        foreach ($receipts as $receipt) {
            if ((string) $receipt->source_type !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION) {
                throw ValidationException::withMessages([
                    'items' => __('financial.errors.handover_mixed_sources'),
                ]);
            }

            if ((int) $receipt->company_id !== $companyId
                || (int) $receipt->collector_employee_id !== $collectorId) {
                throw ValidationException::withMessages([
                    'items' => __('financial.errors.handover_receipt_mismatch'),
                ]);
            }
        }

        $sortedReceiptIds = $receiptIds;
        sort($sortedReceiptIds);
        if ($storedItems->pluck('financial_receipt_id')->map(fn ($id): int => (int) $id)->all() !== $sortedReceiptIds) {
            throw ValidationException::withMessages(['request_key' => __('financial.errors.request_key_reused')]);
        }

        static::validateStoredContext($existing, $receipts, $storedItems->count());

        foreach ($receipts as $receipt) {
            ServiceFinancialWorkflowService::authorizeRecord($receipt, 'request_cash_handover', $user);
        }

        $deliveredByEmployeeId = static::validateActorAndDeliverer(
            user: $user,
            companyId: $companyId,
            collectorId: $collectorId,
            options: $options,
        );

        $existingRequesterId = (int) ($existing->requested_by ?? ($existing->metadata['submitted_by'] ?? 0));
        $existingItems = $storedItems->map(fn (CashHandoverItem $item): array => [
            (int) $item->financial_receipt_id,
            round((float) $item->requested_amount, 2),
        ])->values()->all();
        $incomingItems = array_map(
            fn (int $id): array => [$id, round((float) ($receiptAmounts[$id] ?? 0), 2)],
            $sortedReceiptIds,
        );

        if ($existingRequesterId !== (int) $user->id
            || (int) ($existing->delivered_by_employee_id ?? 0) !== $deliveredByEmployeeId
            || $existingItems !== $incomingItems) {
            throw ValidationException::withMessages(['request_key' => __('financial.errors.request_key_reused')]);
        }

        $payrollFingerprint = static::requestFingerprint(
            actorUserId: (int) $user->id,
            collectorId: $collectorId,
            deliveredByEmployeeId: $deliveredByEmployeeId,
            receiptIds: $receiptIds,
            receiptAmounts: $receiptAmounts,
        );

        $storedPayrollFingerprint = is_array($existing->metadata)
            ? ($existing->metadata['payroll_request_fingerprint'] ?? null)
            : null;

        if (is_string($storedPayrollFingerprint) && $storedPayrollFingerprint !== '') {
            if (! hash_equals($storedPayrollFingerprint, $payrollFingerprint)) {
                throw ValidationException::withMessages([
                    'request_key' => __('financial.errors.request_key_reused'),
                ]);
            }

            return $existing->load('items');
        }

        // Legacy payroll handover: retain the original fingerprint without rewriting metadata.
        if (($existing->metadata['request_fingerprint'] ?? null) !== $legacyFingerprint) {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.request_key_reused'),
            ]);
        }

        return $existing->load('items');
    }

    /**
     * @param  list<int>  $receiptIds
     * @param  array<int|string, float>  $receiptAmounts
     */
    public static function requestFingerprint(
        int $actorUserId,
        int $collectorId,
        int $deliveredByEmployeeId,
        array $receiptIds,
        array $receiptAmounts,
    ): string {
        $sortedIds = $receiptIds;
        sort($sortedIds);

        return hash('sha256', json_encode([
            'actor_user_id' => $actorUserId,
            'collector_employee_id' => $collectorId,
            'delivered_by_employee_id' => $deliveredByEmployeeId,
            'receipts' => array_map(
                fn (int $id): array => [$id, round((float) ($receiptAmounts[$id] ?? 0), 2)],
                $sortedIds,
            ),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Query active, non-deleted employees eligible to physically deliver cash
     * for a payroll handover initiated by the given requester.
     */
    public static function eligibleDelivererQuery(User $requester): Builder
    {
        $auth = app(CompanyAuthorizationService::class);
        $allowedCompanyIds = static::eligibleDelivererCompanyIds($requester);

        $query = Employee::query()
            ->where('status', GeneralStatus::ACTIVE->value);

        if ($allowedCompanyIds === []) {
            return $query->whereRaw('1 = 0');
        }

        $query->whereIn('company_id', $allowedCompanyIds);

        if (! $requester->isSuperAdmin()) {
            $restrictedBranchId = $auth->restrictedBranchId($requester, fresh: true);
            if ($restrictedBranchId !== null) {
                $managedIds = $auth->managedCompanyIds($requester, fresh: true);
                $query->where(function (Builder $sub) use ($managedIds, $restrictedBranchId): void {
                    if ($managedIds !== []) {
                        $sub->whereIn('company_id', $managedIds)
                            ->orWhere('branch_id', $restrictedBranchId);
                    } else {
                        $sub->where('branch_id', $restrictedBranchId);
                    }
                });
            }
        }

        return $query;
    }

    /**
     * @return array<int, string>
     */
    public static function eligibleDelivererOptions(User $requester): array
    {
        return static::eligibleDelivererQuery($requester)
            ->with('user:id,name')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Employee $emp): array => [
                (int) $emp->id => $emp->user?->name
                    ?? __('finance.payroll_records.sheet.fallback_employee_name', ['id' => $emp->id]),
            ])
            ->all();
    }

    public static function resolveHistoricalCollectorName(int $collectorEmployeeId, ?Employee $loaded = null): string
    {
        if ($loaded && (int) $loaded->id === $collectorEmployeeId && filled($loaded->user?->name)) {
            return (string) $loaded->user->name;
        }

        if ($collectorEmployeeId > 0) {
            $employee = Employee::withTrashed()
                ->with('user:id,name')
                ->find($collectorEmployeeId);

            if ($employee && filled($employee->user?->name)) {
                return (string) $employee->user->name;
            }

            return __('finance.payroll_records.sheet.fallback_employee_name', ['id' => $collectorEmployeeId]);
        }

        return '—';
    }

    public static function managesRecordCompany(?PayrollRecord $record, ?User $user = null, bool $fresh = false): bool
    {
        $user = $user ?? auth()->user();

        return $record !== null
            && $user !== null
            && ($user->isSuperAdmin()
                || app(CompanyAuthorizationService::class)->managesCompany(
                    $user,
                    $record->company_id ? (int) $record->company_id : null,
                    fresh: $fresh,
                ));
    }

    /**
     * @return Collection<int, FinancialReceipt>
     */
    public static function availableReceipts(
        ?PayrollRecord $record,
        ?int $collectorEmployeeId = null,
        ?User $user = null,
    ): Collection {
        if (! $record) {
            return collect();
        }

        $user = $user ?? auth()->user();
        if (! $user) {
            return collect();
        }

        $isManager = static::managesRecordCompany($record, $user, fresh: true);
        $effectiveCollectorId = $collectorEmployeeId;

        if (! $isManager) {
            $actorEmployee = PayrollCollectionReceiptConnector::resolveActiveCollectorEmployee($user);
            if (! $actorEmployee) {
                return collect();
            }

            if ($collectorEmployeeId !== null && $collectorEmployeeId !== (int) $actorEmployee->id) {
                return collect();
            }

            $effectiveCollectorId = (int) $actorEmployee->id;
        }

        $auth = app(CompanyAuthorizationService::class);

        return FinancialReceiptService::availableForSource(
            FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
            (int) $record->id,
            $effectiveCollectorId,
        )
            ->filter(fn (FinancialReceipt $receipt): bool => (int) $receipt->company_id === (int) $record->company_id
                && (int) ($receipt->collector_employee_id ?? 0) > 0
                && $auth->can($user, 'request_cash_handover', $receipt, fresh: true))
            ->values();
    }

    /**
     * Group by historical collector and branch, including branchless custody.
     *
     * @return array<string, array{name: string, total: float, label: string, receipts: Collection<int, FinancialReceipt>}>
     */
    public static function availableCollectorGroups(PayrollRecord $record, ?User $user = null): array
    {
        $receipts = static::availableReceipts($record, null, $user);
        if ($receipts->isEmpty()) {
            return [];
        }

        return static::groupReceipts($receipts);
    }

    public static function groupKey(FinancialReceipt $receipt, bool $byCompany = false): string
    {
        $key = (int) $receipt->collector_employee_id.':'.($receipt->branch_id ?? 'none');

        return $byCompany ? $receipt->company_id.':'.$key : $key;
    }

    public static function groupReceipts(Collection $receipts, ?array $requestedAmounts = null, bool $byCompany = false): array
    {
        $grouped = $receipts->groupBy(fn (FinancialReceipt $r): string => static::groupKey($r, $byCompany));
        $collectorIds = $receipts->pluck('collector_employee_id')->unique()->filter()->values()->all();

        $employees = Employee::withTrashed()
            ->with('user:id,name')
            ->whereIn('id', $collectorIds)
            ->get()
            ->keyBy('id');

        $currency = __('services_tracking.currency_sar');
        $branches = Branch::query()->whereIn('id', $receipts->pluck('branch_id')->filter()->unique()->values())->pluck('name', 'id');
        $result = [];

        foreach ($grouped as $key => $collectorReceipts) {
            $first = $collectorReceipts->first();
            $collectorId = (int) $first->collector_employee_id;
            /** @var ?Employee $employee */
            $employee = $employees->get($collectorId);
            $name = filled($employee?->user?->name)
                ? (string) $employee->user->name
                : __('finance.payroll_records.sheet.fallback_employee_name', ['id' => $collectorId]);
            $branch = $first->branch_id === null
                ? __('financial.fields.handover_branchless')
                : ($branches[$first->branch_id] ?? '#'.$first->branch_id);
            $total = round((float) $collectorReceipts->sum(fn (FinancialReceipt $r): float => $requestedAmounts === null
                ? $r->availableForHandover()
                : (float) ($requestedAmounts[$r->id] ?? 0)), 2);

            $result[$key] = [
                'name' => $name,
                'total' => $total,
                'label' => $name.' — '.$branch.' — '.number_format($total, 2).' '.$currency,
                'receipts' => $collectorReceipts->values(),
            ];
        }

        return $result;
    }

    /** Retrieve a prior request only if it belongs to this requester and this exact record. */
    private static function existingForRecord(PayrollRecord $record, string $key, User $user): ?CashHandover
    {
        if ($key === '') {
            return null;
        }

        $existing = CashHandover::where('request_key', $key)->with('items.receipt')->first();
        if (! $existing) {
            return null;
        }

        $requester = (int) ($existing->requested_by ?? $existing->metadata['submitted_by'] ?? 0);
        if ($requester !== (int) $user->id || (int) $existing->company_id !== (int) $record->company_id
            || $existing->items->isEmpty()
            || $existing->items->contains(fn (CashHandoverItem $item): bool => ! $item->receipt
                || $item->receipt->source_type !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION
                || (int) $item->receipt->source_id !== (int) $record->id)) {
            throw ValidationException::withMessages(['request_key' => __('financial.errors.request_key_reused')]);
        }

        foreach ($existing->items as $item) {
            ServiceFinancialWorkflowService::authorizeRecord($item->receipt, 'request_cash_handover', $user);
        }

        static::validateStoredContext($existing, $existing->items->pluck('receipt'), $existing->items->count());
        static::validateActorAndDeliverer($user, (int) $existing->company_id, (int) $existing->collector_employee_id, [
            'delivered_by_employee_id' => $existing->delivered_by_employee_id,
        ]);

        return $existing;
    }

    public static function formGroups(PayrollRecord $record, string $key, User $user): array
    {
        try {
            $existing = static::existingForRecord($record, $key, $user);
        } catch (AuthorizationException|ValidationException) {
            return [];
        }

        if (! $existing) {
            return static::availableCollectorGroups($record, $user);
        }

        return static::groupReceipts($existing->items->pluck('receipt'), $existing->items->mapWithKeys(
            fn (CashHandoverItem $item): array => [(int) $item->financial_receipt_id => (float) $item->requested_amount],
        )->all());
    }

    /**
     * @return Collection<int, CashHandover>
     */
    public static function submittedHandovers(PayrollRecord $record, ?User $user = null): Collection
    {
        $user = $user ?? auth()->user();
        if (! $user) {
            return collect();
        }

        $auth = app(CompanyAuthorizationService::class);
        $query = CashHandover::query()
            ->submitted()
            ->where('company_id', (int) $record->company_id)
            ->whereHas('items', fn ($q) => $q->whereHas('receipt', fn ($receiptQuery) => $receiptQuery
                ->forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $record->id)));

        $auth->scopeForAbility($query, $user, 'view_any_payroll_record');

        return $query
            ->orderBy('id')
            ->get()
            ->filter(fn (CashHandover $handover): bool => $auth->can($user, 'view_any_payroll_record', $handover, fresh: true))
            ->values();
    }

    /**
     * Server-side authoritative entry point for requesting a payroll collection
     * cash handover from a PayrollRecord.
     *
     * @param  array<string, mixed>  $data
     */
    public static function submitForRecord(PayrollRecord $record, array $data, ?User $user = null): CashHandover
    {
        $user = $user ?? auth()->user();
        if (! $user) {
            throw new AuthorizationException(__('financial.errors.unauthenticated'));
        }

        ServiceFinancialWorkflowService::authorizeRecord($record, 'request_cash_handover', $user);

        $isManager = static::managesRecordCompany($record, $user, fresh: true);
        $key = trim((string) ($data['request_key'] ?? ''));
        $existing = static::existingForRecord($record, $key, $user);
        $group = $data['custody_group'] ?? null;

        if ($group !== null) {
            if (! is_string($group) || ! preg_match('/^[1-9][0-9]*:(none|[1-9][0-9]*)$/D', $group)) {
                throw ValidationException::withMessages(['custody_group' => __('financial.errors.payroll_handover_invalid_group')]);
            }

            [$groupCollector] = explode(':', $group, 2);
            if (isset($data['collector_employee_id']) && (int) $data['collector_employee_id'] !== (int) $groupCollector) {
                throw ValidationException::withMessages(['custody_group' => __('financial.errors.payroll_handover_invalid_group')]);
            }
            $data['collector_employee_id'] = (int) $groupCollector;
        }

        if ($isManager) {
            $rawCollector = $data['collector_employee_id'] ?? null;
            if (! is_numeric($rawCollector) || (int) $rawCollector <= 0) {
                throw ValidationException::withMessages([
                    'collector_employee_id' => __('financial.errors.collector_required'),
                ]);
            }

            $targetCollectorId = (int) $rawCollector;
        } else {
            $actorEmployee = PayrollCollectionReceiptConnector::resolveActiveCollectorEmployee($user);
            if (! $actorEmployee) {
                throw new AuthorizationException(__('financial.errors.payroll_handover_collector_mismatch'));
            }

            if (array_key_exists('collector_employee_id', $data)
                && $data['collector_employee_id'] !== null
                && $data['collector_employee_id'] !== ''
                && (! is_numeric($data['collector_employee_id']) || (int) $data['collector_employee_id'] !== (int) $actorEmployee->id)) {
                throw new AuthorizationException(__('financial.errors.payroll_handover_collector_mismatch'));
            }

            $targetCollectorId = (int) $actorEmployee->id;
        }

        $options = [
            'request_key' => $key !== '' ? $key : CashHandoverService::newRequestKey(),
            'notes' => $data['notes'] ?? null,
        ];
        if ($isManager || array_key_exists('delivered_by_employee_id', $data)) {
            $options['delivered_by_employee_id'] = $data['delivered_by_employee_id'] ?? null;
        }

        if ($existing) {
            if ((int) $existing->collector_employee_id !== $targetCollectorId
                || ($group !== null && $existing->items->contains(fn (CashHandoverItem $item): bool => static::groupKey($item->receipt) !== $group))) {
                throw ValidationException::withMessages(['request_key' => __('financial.errors.request_key_reused')]);
            }

            $items = $existing->items->sortBy('id')->mapWithKeys(fn (CashHandoverItem $item): array => [
                (int) $item->financial_receipt_id => (float) $item->requested_amount,
            ])->all();

            return CashHandoverService::request($items, $options, $user);
        }

        $receipts = static::availableReceipts($record, $targetCollectorId, $user);
        if ($group !== null) {
            $receipts = $receipts->filter(fn (FinancialReceipt $receipt): bool => static::groupKey($receipt) === $group)->values();
        } elseif ($receipts->groupBy(fn (FinancialReceipt $receipt): string => static::groupKey($receipt))->count() > 1) {
            throw ValidationException::withMessages(['custody_group' => __('financial.errors.payroll_handover_invalid_group')]);
        }
        if ($receipts->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => __('financial.errors.handover_items_required'),
            ]);
        }

        $items = $receipts
            ->mapWithKeys(fn (FinancialReceipt $r): array => [(int) $r->id => $r->availableForHandover()])
            ->all();

        return CashHandoverService::request($items, $options, $user);
    }

    /**
     * @return list<int>
     */
    private static function eligibleDelivererCompanyIds(User $requester): array
    {
        $auth = app(CompanyAuthorizationService::class);
        $accessible = $auth->accessibleCompanyIds($requester, fresh: true);
        if ($requester->isSuperAdmin()) {
            return $accessible;
        }

        $managed = $auth->managedCompanyIds($requester, fresh: true);

        return array_values(array_unique(array_merge($accessible, $managed)));
    }

    private static function assertEligibleDeliverer(User $requester, mixed $rawDelivererId): int
    {
        if (! is_numeric($rawDelivererId) || (int) $rawDelivererId <= 0) {
            throw ValidationException::withMessages([
                'delivered_by_employee_id' => __('financial.errors.payroll_handover_deliverer_invalid'),
            ]);
        }

        $delivererId = (int) $rawDelivererId;
        $eligible = static::eligibleDelivererQuery($requester)
            ->whereKey($delivererId)
            ->exists();

        if (! $eligible) {
            throw ValidationException::withMessages([
                'delivered_by_employee_id' => __('financial.errors.payroll_handover_deliverer_invalid'),
            ]);
        }

        return $delivererId;
    }
}
