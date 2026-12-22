<?php

namespace App\Services\Tasks\Renewals;

use App\Enums\PaymentStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\FinancialDisbursement;
use App\Models\FinancialReceipt;
use App\Models\Invoice;
use App\Models\ServiceTransaction;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedDeficiencyTask;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class DocumentRenewalPristineGuard
{
    public const REQUEST_DRAFT_KEYS = [
        'workflow_version', 'document_type', 'cycle_expiry_date', 'document_number', 'source_label',
        'branch_id', 'settings_snapshot', 'unassignable', 'eligible_claimants_count', 'submission_version',
        'submission_history', 'invoice_id', 'hijri_dates',
    ];

    public const INVOICE_DRAFT_KEYS = [
        'document_purpose', 'workflow_version', 'renewal_request_id', 'document_type', 'cycle_expiry_date',
        'renewal_workflow_status', 'renewal_fee_mode', 'hijri_dates',
    ];

    public static function legacyVersion(array $meta): bool
    {
        return in_array($meta['workflow_version'] ?? null, [null, 1, '1'], true);
    }

    /** Unknown nonempty metadata is conservatively deferred for manual review. */
    public static function hasUnknownEvidence(array $meta, array $allowed): bool
    {
        foreach (array_diff_key($meta, array_flip($allowed)) as $value) {
            if ($value !== null && $value !== '' && $value !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate V1 renewal identity, registered document type, and valid source class/id binding.
     */
    public static function requestSourceBindingBlocker(UnifiedDeficiencyTask $request): ?string
    {
        $meta = $request->metadata ?? [];
        if (! $request->isDocumentRenewal() || ! self::legacyVersion($meta)) {
            return 'not_v1';
        }

        $type = (string) ($meta['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($type)) {
            return 'invalid_document_type';
        }

        if ($request->taskable_type !== RenewalDocumentRegistry::definition($type)['source_class']
            || (int) $request->taskable_id <= 0) {
            return 'source_binding_invalid';
        }

        return null;
    }

    /**
     * Validate that the renewal request is pristine and unclaimed with no execution or resolution state.
     */
    public static function requestPristineStateBlocker(UnifiedDeficiencyTask $request): ?string
    {
        $meta = $request->metadata ?? [];

        if ($request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE
            || $request->responsible_employee_id !== null
            || $request->assigned_by_user_id !== null
            || $request->due_date !== null
            || $request->resolved_at !== null
            || $request->resolved_by_user_id !== null
            || filled($request->resolution_notes)
            || $request->service_transaction_id !== null
            || ! in_array($meta['submission_version'] ?? 0, [0, '0'], true)
            || ! empty($meta['submission_history'])
            || self::hasUnknownEvidence($meta, self::REQUEST_DRAFT_KEYS)) {
            return 'request_not_pristine';
        }

        return null;
    }

    /**
     * Validate that no task assignment or prior audit log exists for the request.
     */
    public static function requestHistoryBlocker(UnifiedDeficiencyTask $request, bool $anyAuditAction = false): ?string
    {
        if (TaskAssignmentItem::query()->where('renewal_request_id', $request->id)->exists()
            || TaskAssignment::query()->whereIn('metadata->renewal_request_id', [$request->id, (string) $request->id])->exists()) {
            return 'existing_assignment';
        }

        $auditQuery = UnifiedAuditLog::query();
        if (! $anyAuditAction) {
            $auditQuery->where('action_type', 'like', 'document_renewal_%');
        }

        if ($auditQuery->where(function ($query) use ($request): void {
            $query->whereIn('payload->renewal_request_id', [$request->id, (string) $request->id])
                ->orWhere(fn ($audit) => $audit->where('auditable_type', $request->getMorphClass())->where('auditable_id', $request->id));
        })->exists()) {
            return 'previous_renewal_audit';
        }

        return null;
    }

    /**
     * Validate that the linked invoice is a pristine zero-amount V1 renewal draft with no financial impact.
     */
    public static function invoiceBlocker(
        UnifiedDeficiencyTask $request,
        ?Invoice $invoice,
        bool $checkInvoiceAudit = false,
    ): ?string {
        if (! $invoice || ! $invoice->isRenewalExpense()) {
            return 'missing_or_invalid_invoice';
        }

        $meta = $invoice->metadata ?? [];
        if (! self::legacyVersion($meta)
            || (int) ($meta['renewal_request_id'] ?? 0) !== (int) $request->id
            || (int) $invoice->company_id !== (int) $request->company_id
            || ($meta['document_type'] ?? null) !== ($request->metadata['document_type'] ?? null)
            || ($meta['cycle_expiry_date'] ?? null) !== ($request->metadata['cycle_expiry_date'] ?? null)
            || Invoice::query()->whereIn('metadata->renewal_request_id', [$request->id, (string) $request->id])->whereKeyNot($invoice->id)->exists()
            || UnifiedDeficiencyTask::query()->whereIn('metadata->invoice_id', [$invoice->id, (string) $invoice->id])->whereKeyNot($request->id)->exists()) {
            return 'invoice_link_conflict';
        }

        if (($meta['renewal_workflow_status'] ?? 'draft') !== 'draft'
            || filled($meta['renewal_fee_mode'] ?? null)
            || $invoice->payment_status !== PaymentStatus::UNPAID
            || $invoice->is_paid_by_applicant
            || $invoice->total_amount !== '0.00'
            || $invoice->paid_amount !== '0.00'
            || $invoice->remaining_amount !== '0.00'
            || self::hasUnknownEvidence($meta, self::INVOICE_DRAFT_KEYS)
            || $invoice->items()->exists()
            || $invoice->hasFinancialImpact()
            || self::hasTreasuryEvidence($request, $invoice)) {
            return 'invoice_not_pristine';
        }

        if ($checkInvoiceAudit && self::hasInvoiceAuditHistory($invoice)) {
            return 'previous_invoice_audit';
        }

        return null;
    }

    public static function hasTreasuryEvidence(UnifiedDeficiencyTask $request, Invoice $invoice): bool
    {
        $requestIds = [$request->id, (string) $request->id];
        $invoiceIds = [$invoice->id, (string) $invoice->id];

        return TreasuryTransaction::query()->where(function ($query) use ($requestIds, $invoiceIds): void {
            $query->whereIn('metadata->renewal_request_id', $requestIds)
                ->orWhereIn('metadata->reserved_by_renewal_request_id', $requestIds)
                ->orWhereIn('metadata->linked_renewal_request_id', $requestIds)
                ->orWhereIn('metadata->invoice_id', $invoiceIds);
        })->exists()
            || FinancialDisbursement::query()->where(function ($query) use ($invoice, $invoiceIds): void {
                $query->where(fn ($q) => $q->where('source_type', 'invoice')->where('source_id', $invoice->id))
                    ->orWhereIn('metadata->invoice_id', $invoiceIds);
            })->exists()
            || FinancialReceipt::query()->whereIn('metadata->invoice_id', $invoiceIds)->exists()
            || ServiceTransaction::query()->whereIn('metadata->auto_invoice_id', $invoiceIds)->exists();
    }

    public static function hasInvoiceAuditHistory(Invoice $invoice): bool
    {
        $invoiceIds = [$invoice->id, (string) $invoice->id];

        return UnifiedAuditLog::query()->where(function ($query) use ($invoice, $invoiceIds): void {
            $query->where(fn ($audit) => $audit->where('auditable_type', $invoice->getMorphClass())->where('auditable_id', $invoice->id))
                ->orWhereIn('payload->invoice_id', $invoiceIds);
        })->exists();
    }

    /**
     * Lock the underlying source record (including soft-deleted Employees) using the
     * standard renewal lock order: Request -> Source -> Employee -> Invoice.
     */
    public static function lockSourceForUpdate(UnifiedDeficiencyTask $request): ?Model
    {
        $type = (string) ($request->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($type)) {
            return null;
        }

        $sourceClass = RenewalDocumentRegistry::definition($type)['source_class'];
        $sourceId = (int) $request->taskable_id;
        if ($request->taskable_type !== $sourceClass || $sourceId <= 0) {
            return null;
        }

        if ($sourceClass === Employee::class) {
            $source = Employee::withTrashed()->lockForUpdate()->find($sourceId);
            $request->setRelation('taskable', ($source instanceof Employee && ! $source->trashed()) ? $source : null);

            return $source;
        }

        if ($sourceClass === EmployeeDetail::class) {
            $source = EmployeeDetail::query()->lockForUpdate()->find($sourceId);
            if ($source instanceof EmployeeDetail) {
                $source->employee()->withTrashed()->lockForUpdate()->first();
            }
            $request->setRelation('taskable', $source);

            return $source;
        }

        if ($sourceClass === Company::class) {
            $source = Company::query()->lockForUpdate()->find($sourceId);
            $request->setRelation('taskable', $source);

            return $source;
        }

        return null;
    }

    /**
     * Inspect source consistency and distinguish soft-deleted Employees from truly missing records.
     *
     * @return array{
     *     cause: string,
     *     document_type: string,
     *     source_id: ?int,
     *     request_company_id: ?int,
     *     source_company_id: ?int,
     *     request_expiry: ?string,
     *     current_expiry: ?string,
     *     source_soft_deleted: bool,
     *     employee_soft_deleted: bool
     * }
     */
    public static function inspectSourceState(UnifiedDeficiencyTask $request, ?Model $preloadedSource = null): array
    {
        $type = (string) ($request->metadata['document_type'] ?? '');
        $details = [
            'cause' => 'source_binding_invalid',
            'document_type' => $type,
            'source_id' => $request->taskable_id !== null ? (int) $request->taskable_id : null,
            'request_company_id' => $request->company_id !== null ? (int) $request->company_id : null,
            'source_company_id' => null,
            'request_expiry' => isset($request->metadata['cycle_expiry_date']) ? (string) $request->metadata['cycle_expiry_date'] : null,
            'current_expiry' => null,
            'source_soft_deleted' => false,
            'employee_soft_deleted' => false,
        ];

        if (! RenewalDocumentRegistry::isValidType($type)) {
            return $details;
        }

        $sourceClass = RenewalDocumentRegistry::definition($type)['source_class'];
        $sourceId = (int) $request->taskable_id;
        if ($request->taskable_type !== $sourceClass || $sourceId <= 0) {
            return $details;
        }

        if (! self::isStrictIsoDate($details['request_expiry'])) {
            $details['cause'] = 'request_expiry_missing_or_invalid';

            return $details;
        }

        $source = $preloadedSource;
        if ($source === null) {
            $source = match ($sourceClass) {
                Employee::class => Employee::withTrashed()->find($sourceId),
                EmployeeDetail::class => EmployeeDetail::query()->find($sourceId),
                Company::class => Company::query()->find($sourceId),
                default => $request->taskable,
            };
        }

        if (! $source instanceof $sourceClass) {
            $details['cause'] = 'source_missing';

            return $details;
        }

        if ($source instanceof Employee && $source->trashed()) {
            $details['cause'] = 'source_soft_deleted';
            $details['source_soft_deleted'] = true;
            $details['source_company_id'] = is_numeric($source->company_id) ? (int) $source->company_id : null;
            $details['current_expiry'] = RenewalDocumentRegistry::extractExpiryDate($type, $source);

            return $details;
        }

        if ($source instanceof EmployeeDetail) {
            $employee = $source->employee()->withTrashed()->first(['id', 'company_id', 'status', 'deleted_at']);
            if (! $employee instanceof Employee) {
                $details['cause'] = 'source_company_or_employee_unavailable';
                $details['current_expiry'] = RenewalDocumentRegistry::extractExpiryDate($type, $source);

                return $details;
            }

            if ($employee->trashed()) {
                $details['cause'] = 'employee_soft_deleted';
                $details['employee_soft_deleted'] = true;
                $details['source_company_id'] = is_numeric($employee->company_id) ? (int) $employee->company_id : null;
                $details['current_expiry'] = RenewalDocumentRegistry::extractExpiryDate($type, $source);

                return $details;
            }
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
        } elseif ($details['current_expiry'] !== trim((string) $details['request_expiry'])) {
            $details['cause'] = 'source_expiry_changed';
        } else {
            $details['cause'] = 'source_consistent';
        }

        return $details;
    }

    private static function isStrictIsoDate(?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return false;
        }

        $trimmed = trim($value);

        try {
            return Carbon::canBeCreatedFromFormat($trimmed, 'Y-m-d')
                && Carbon::createFromFormat('Y-m-d', $trimmed)->toDateString() === $trimmed;
        } catch (\Throwable) {
            return false;
        }
    }
}
