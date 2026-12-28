<?php

namespace App\Services\Authorization;

use App\Contracts\HasAuthorizationCompany;
use App\Models\Branch;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\Company;
use App\Models\DebtCollection;
use App\Models\FinancialReceipt;
use App\Models\InstallmentPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Models\TaskAssignmentItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Isolates company/branch context extraction, indirect model contracts,
 * and branch-to-company integrity checks from authorization decision logic.
 */
class AuthorizationContextResolver
{
    public function __construct(
        protected AuthorizationRequestCache $cache,
    ) {}

    public function resolveCompanyId(Model $record, bool $fresh = false): ?int
    {
        if ($record instanceof Company) {
            $id = $record->getKey();
            if (! is_numeric($id) || (int) $id <= 0) {
                return null;
            }

            if ($fresh && ! Company::query()->whereKey($id)->exists()) {
                return null;
            }

            return (int) $id;
        }

        if ($record instanceof HasAuthorizationCompany) {
            return $record->authorizationCompanyId($fresh);
        }

        $needsReload = $record->exists && (
            $fresh
            || ($this->cache->hasColumn($record->getTable(), 'company_id') && ! array_key_exists('company_id', $record->getAttributes()))
        );

        $source = $needsReload
            ? $record::query()->find($record->getKey())
            : $record;

        if (! $source) {
            return null;
        }

        return $this->extractCompanyIdFromSource($source, $fresh);
    }

    public function resolveBranchId(Model $record, bool $fresh = false): ?int
    {
        if ($record instanceof Branch) {
            if (! $record->exists) {
                return null;
            }

            $id = $record->getKey();
            if (! is_numeric($id) || (int) $id <= 0) {
                return null;
            }

            if ($fresh && ! Branch::query()->whereKey($id)->exists()) {
                return null;
            }

            return (int) $id;
        }

        $needsReload = $record->exists && (
            $fresh
            || ($record instanceof DebtCollection && (! array_key_exists('employee_id', $record->getAttributes()) || ! array_key_exists('debt_id', $record->getAttributes())))
            || ($record instanceof InstallmentPayment && (! array_key_exists('employee_id', $record->getAttributes()) || ! array_key_exists('installment_id', $record->getAttributes())))
            || ($record instanceof TaskAssignmentItem && ! array_key_exists('task_assignment_id', $record->getAttributes()))
            || ($this->cache->hasColumn($record->getTable(), 'branch_id') && ! array_key_exists('branch_id', $record->getAttributes()))
        );

        $source = $needsReload
            ? $record::query()->find($record->getKey())
            : $record;

        if (! $source) {
            return null;
        }

        return $this->extractBranchIdFromSource($source, $fresh);
    }

    /**
     * Resolve the target company, effective branch (including conflict/integrity validation),
     * and loaded source record in a single pass for CompanyAuthorizationService::can().
     *
     * @return array{ok: bool, company_id: ?int, effective_branch_id: ?int, source_record: ?Model}
     */
    public function resolveForDecision(Model|int $context, bool $fresh = false, ?int $explicitBranchId = null): array
    {
        $sourceRecord = null;
        $companyId = null;

        if ($context instanceof Model) {
            if ($context instanceof Company) {
                $companyId = $this->resolveCompanyId($context, $fresh);
                $sourceRecord = $companyId !== null ? $context : null;
            } elseif ($context instanceof HasAuthorizationCompany) {
                $companyId = $context->authorizationCompanyId($fresh);
                if ($companyId === null) {
                    return ['ok' => false, 'company_id' => null, 'effective_branch_id' => null, 'source_record' => null];
                }
                if ($fresh && $context->exists && ($context instanceof DebtCollection || $context instanceof InstallmentPayment || $context instanceof TaskAssignmentItem)) {
                    $sourceRecord = $context::query()->find($context->getKey());
                    if (! $sourceRecord) {
                        return ['ok' => false, 'company_id' => null, 'effective_branch_id' => null, 'source_record' => null];
                    }
                } else {
                    $sourceRecord = $context;
                }
            } else {
                $needsReload = $context->exists && (
                    $fresh
                    || ($this->cache->hasColumn($context->getTable(), 'company_id') && ! array_key_exists('company_id', $context->getAttributes()))
                    || ($this->cache->hasColumn($context->getTable(), 'branch_id') && ! array_key_exists('branch_id', $context->getAttributes()))
                );
                $sourceRecord = $needsReload ? $context::query()->find($context->getKey()) : $context;
                if (! $sourceRecord) {
                    return ['ok' => false, 'company_id' => null, 'effective_branch_id' => null, 'source_record' => null];
                }
                $companyId = $this->extractCompanyIdFromSource($sourceRecord, $fresh);
            }
        } else {
            $companyId = $context > 0 ? $context : null;
        }

        if ($companyId === null || $companyId <= 0) {
            return ['ok' => false, 'company_id' => null, 'effective_branch_id' => null, 'source_record' => $sourceRecord];
        }

        if ($sourceRecord !== null && $this->hasCorruptPayrollBranchContext($sourceRecord, $companyId, $fresh)) {
            return ['ok' => false, 'company_id' => $companyId, 'effective_branch_id' => null, 'source_record' => $sourceRecord];
        }

        if ($explicitBranchId !== null) {
            if ($explicitBranchId <= 0 || ! $this->isBranchInCompany($explicitBranchId, $companyId, $fresh)) {
                return ['ok' => false, 'company_id' => $companyId, 'effective_branch_id' => null, 'source_record' => $sourceRecord];
            }
            $recordBranchId = $sourceRecord !== null ? $this->extractBranchIdFromSource($sourceRecord, $fresh) : null;
            if ($recordBranchId !== null && $recordBranchId !== $explicitBranchId) {
                return ['ok' => false, 'company_id' => $companyId, 'effective_branch_id' => null, 'source_record' => $sourceRecord];
            }
            $effectiveBranchId = $explicitBranchId;
        } else {
            $effectiveBranchId = null;
            if ($sourceRecord !== null) {
                $directBranchId = null;
                if ($sourceRecord instanceof Branch) {
                    $branchKey = $sourceRecord->exists ? $sourceRecord->getKey() : null;
                    $directBranchId = is_numeric($branchKey) && (int) $branchKey > 0 ? (int) $branchKey : null;
                } else {
                    $branchAttr = $sourceRecord->getAttribute('branch_id');
                    $directBranchId = is_numeric($branchAttr) && (int) $branchAttr > 0 ? (int) $branchAttr : null;
                }

                if ($directBranchId !== null) {
                    if (! $this->isBranchInCompany($directBranchId, $companyId, $fresh)) {
                        return ['ok' => false, 'company_id' => $companyId, 'effective_branch_id' => null, 'source_record' => $sourceRecord];
                    }
                    $effectiveBranchId = $directBranchId;
                }
            }
        }

        return [
            'ok' => true,
            'company_id' => $companyId,
            'effective_branch_id' => $effectiveBranchId,
            'source_record' => $sourceRecord,
        ];
    }

    public function extractCompanyIdFromSource(Model $source, bool $fresh): ?int
    {
        $companyId = $source->getAttribute('company_id');
        if (is_numeric($companyId) && (int) $companyId > 0) {
            return (int) $companyId;
        }

        if (method_exists($source, 'employee')) {
            $employee = (! $fresh && $source->relationLoaded('employee'))
                ? $source->getRelation('employee')
                : $source->employee()->select(['id', 'company_id'])->first();

            if ($employee && is_numeric($employee->company_id) && (int) $employee->company_id > 0) {
                return (int) $employee->company_id;
            }
        }

        return null;
    }

    public function extractBranchIdFromSource(Model $source, bool $fresh): ?int
    {
        if ($source instanceof Branch) {
            if (! $source->exists) {
                return null;
            }

            $id = $source->getKey();

            return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
        }

        $branchId = $source->getAttribute('branch_id');
        if (is_numeric($branchId) && (int) $branchId > 0) {
            return (int) $branchId;
        }

        if ($source instanceof PayrollRecord) {
            return $this->extractPayrollRecordBranchId($source, $fresh);
        }

        if ($source instanceof ServiceTransaction) {
            return $this->extractRelatedEmployeeBranchId($source, 'employee', $fresh)
                ?? $this->extractRelatedEmployeeBranchId($source, 'executor', $fresh);
        }

        if ($source instanceof FinancialReceipt) {
            if ((string) $source->source_type === FinancialReceipt::SOURCE_PAYROLL_COLLECTION) {
                return null;
            }

            return $this->extractRelatedEmployeeBranchId($source, 'collector', $fresh);
        }

        if ($source instanceof CashHandover) {
            if ($this->isPayrollCollectionHandover($source)) {
                return null;
            }

            return $this->extractRelatedEmployeeBranchId($source, 'collector', $fresh);
        }

        if ($source instanceof DebtCollection) {
            if ($source->employee_id) {
                $employee = (! $fresh && $source->relationLoaded('employee'))
                    ? $source->getRelation('employee')
                    : $source->employee()->select(['id', 'branch_id'])->first();

                return ($employee && is_numeric($employee->branch_id) && (int) $employee->branch_id > 0)
                    ? (int) $employee->branch_id
                    : null;
            }

            $debt = (! $fresh && $source->relationLoaded('debt'))
                ? $source->getRelation('debt')
                : ($source->debt_id ? $source->debt()->with('employee:id,branch_id')->first() : null);

            $empBranch = $debt?->employee?->branch_id;

            return is_numeric($empBranch) && (int) $empBranch > 0 ? (int) $empBranch : null;
        }

        if ($source instanceof InstallmentPayment) {
            if ($source->employee_id) {
                $employee = (! $fresh && $source->relationLoaded('employee'))
                    ? $source->getRelation('employee')
                    : $source->employee()->select(['id', 'branch_id'])->first();

                return ($employee && is_numeric($employee->branch_id) && (int) $employee->branch_id > 0)
                    ? (int) $employee->branch_id
                    : null;
            }

            $installment = (! $fresh && $source->relationLoaded('installment'))
                ? $source->getRelation('installment')
                : ($source->installment_id ? $source->installment()->with('employee:id,branch_id')->first() : null);

            $empBranch = $installment?->employee?->branch_id;

            return is_numeric($empBranch) && (int) $empBranch > 0 ? (int) $empBranch : null;
        }

        if ($source instanceof TaskAssignmentItem) {
            $assignment = (! $fresh && $source->relationLoaded('taskAssignment'))
                ? $source->getRelation('taskAssignment')
                : ($source->task_assignment_id ? $source->taskAssignment()->with('employee:id,branch_id')->first() : null);

            $empBranch = $assignment?->employee?->branch_id;

            return is_numeric($empBranch) && (int) $empBranch > 0 ? (int) $empBranch : null;
        }

        return $this->extractRelatedEmployeeBranchId($source, 'employee', $fresh);
    }

    public function isBranchInCompany(int $branchId, int $companyId, bool $fresh = false): bool
    {
        if ($branchId <= 0 || $companyId <= 0) {
            return false;
        }

        $key = "{$branchId}:{$companyId}";
        if (! $fresh && array_key_exists($key, $this->cache->branchCompany)) {
            return $this->cache->branchCompany[$key];
        }

        $valid = Branch::query()
            ->whereKey($branchId)
            ->where('company_id', $companyId)
            ->exists();

        $this->cache->branchCompany[$key] = $valid;

        return $valid;
    }

    protected function extractPayrollRecordBranchId(PayrollRecord $record, bool $fresh): ?int
    {
        $meta = is_array($record->metadata) ? $record->metadata : [];
        if (array_key_exists('branch_id_snapshot', $meta) && $meta['branch_id_snapshot'] !== null) {
            $snapshot = $meta['branch_id_snapshot'];
            if (is_numeric($snapshot) && (int) $snapshot > 0) {
                return (int) $snapshot;
            }

            if ($record->isCollection()) {
                return null;
            }
        }

        return $this->extractRelatedEmployeeBranchId($record, 'employee', $fresh);
    }

    protected function hasCorruptPayrollBranchContext(Model $source, int $companyId, bool $fresh): bool
    {
        if ($source instanceof PayrollRecord && $source->isCollection()) {
            $meta = is_array($source->metadata) ? $source->metadata : [];
            if (array_key_exists('branch_id_snapshot', $meta) && $meta['branch_id_snapshot'] !== null) {
                $snapshot = $meta['branch_id_snapshot'];
                if (! is_numeric($snapshot) || (int) $snapshot <= 0) {
                    return true;
                }

                return ! $this->isBranchInCompany((int) $snapshot, $companyId, $fresh);
            }

            return false;
        }

        if (($source instanceof FinancialReceipt && (string) $source->source_type === FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
            || ($source instanceof CashHandover && $this->isPayrollCollectionHandover($source))) {
            $rawBranch = $source->getAttribute('branch_id');
            if ($rawBranch !== null) {
                if (! is_numeric($rawBranch) || (int) $rawBranch <= 0) {
                    return true;
                }

                return ! $this->isBranchInCompany((int) $rawBranch, $companyId, $fresh);
            }
        }

        return false;
    }

    protected function isPayrollCollectionHandover(CashHandover $handover): bool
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

    protected function extractRelatedEmployeeBranchId(Model $source, string $relation, bool $fresh): ?int
    {
        if (! method_exists($source, $relation)) {
            return null;
        }

        if (! $fresh && $source->relationLoaded($relation)) {
            $loaded = $source->getRelation($relation);

            return is_numeric($loaded?->branch_id) && (int) $loaded->branch_id > 0
                ? (int) $loaded->branch_id
                : null;
        }

        $rel = $source->{$relation}();
        if ($rel instanceof BelongsTo && empty($source->getAttribute($rel->getForeignKeyName()))) {
            return null;
        }

        $employee = $rel->select(['id', 'branch_id'])->first();

        return is_numeric($employee?->branch_id) && (int) $employee->branch_id > 0
            ? (int) $employee->branch_id
            : null;
    }
}
