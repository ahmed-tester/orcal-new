<?php

namespace App\Services\Financial;

use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\GeneralStatus;
use App\Enums\PaymentItemCategory;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Financial\Contracts\FinancialReceiptSourceConnector;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Operations\OperationsAuditService;
use App\Services\Payroll\PayrollRecordFinancialService;
use App\Services\ServiceTransactions\ServiceFinancialWorkflowService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollCollectionReceiptConnector implements FinancialReceiptSourceConnector
{
    public function sourceType(): string
    {
        return FinancialReceipt::SOURCE_PAYROLL_COLLECTION;
    }

    public function find(int $sourceId): Model
    {
        $source = $sourceId > 0 ? PayrollRecord::find($sourceId) : null;

        if (! $source) {
            throw ValidationException::withMessages([
                'source_id' => __('financial.errors.source_payroll_record_deleted'),
            ]);
        }

        return $source;
    }

    public function findLocked(int $sourceId): Model
    {
        $source = $sourceId > 0 ? PayrollRecord::whereKey($sourceId)->lockForUpdate()->first() : null;

        if (! $source) {
            throw ValidationException::withMessages([
                'source_id' => __('financial.errors.source_payroll_record_deleted'),
            ]);
        }

        return $source;
    }

    public function assertManaged(Model $source): void
    {
        /** @var PayrollRecord $source */
        if (! $source->isCollection()) {
            throw ValidationException::withMessages([
                'operation_type' => __('financial.errors.payroll_not_receipt_source'),
            ]);
        }

        PayrollRecordFinancialService::ensureManaged($source);
    }

    public function authorize(Model $source, string $action, ?User $user = null): User
    {
        $permission = match ($action) {
            'record' => 'record_service_receipt',
            'confirm' => 'confirm_service_receipt',
            'reverse' => 'reverse_financial_transaction',
            'request_handover' => 'request_cash_handover',
            default => $action,
        };

        if ($action === 'record' && $source instanceof PayrollRecord) {
            $branchId = $this->resolveValidatedBranchId($source);

            return ServiceFinancialWorkflowService::authorizeRecord($source, $permission, $user, branchId: $branchId);
        }

        return ServiceFinancialWorkflowService::authorizeRecord($source, $permission, $user);
    }

    public function companyId(Model $source): int
    {
        /** @var PayrollRecord $source */
        return (int) $source->company_id;
    }

    public function branchId(Model $source): ?int
    {
        /** @var PayrollRecord $source */
        return $this->resolveValidatedBranchId($source);
    }

    /**
     * Freshly resolve the authenticated actor's active, non-deleted linked employee.
     */
    public static function resolveActiveCollectorEmployee(User $user): ?Employee
    {
        return Employee::query()
            ->where('user_id', $user->id)
            ->where('status', GeneralStatus::ACTIVE->value)
            ->first();
    }

    public function defaultCollectorEmployeeId(Model $source, User $user, array $data): ?int
    {
        $rawMethod = $data['payment_method'] ?? FinancialPaymentMethod::CASH;
        $method = $rawMethod instanceof FinancialPaymentMethod
            ? $rawMethod
            : FinancialPaymentMethod::tryFrom((string) $rawMethod);
        $isCash = $method instanceof FinancialPaymentMethod ? $method->isCash() : true;

        $actorEmployee = static::resolveActiveCollectorEmployee($user);
        $actorEmployeeId = $actorEmployee ? (int) $actorEmployee->id : null;

        $hasExplicitCollector = array_key_exists('collector_employee_id', $data)
            && $data['collector_employee_id'] !== null
            && $data['collector_employee_id'] !== '';

        if ($hasExplicitCollector) {
            if ($actorEmployeeId === null) {
                throw ValidationException::withMessages([
                    'collector_employee_id' => $isCash
                        ? __('financial.errors.payroll_collector_active_employee_required')
                        : __('financial.errors.payroll_collector_must_match_actor'),
                ]);
            }

            if (! is_numeric($data['collector_employee_id']) || (int) $data['collector_employee_id'] !== $actorEmployeeId) {
                throw ValidationException::withMessages([
                    'collector_employee_id' => __('financial.errors.payroll_collector_must_match_actor'),
                ]);
            }
        }

        if ($actorEmployeeId === null) {
            if ($isCash) {
                throw ValidationException::withMessages([
                    'collector_employee_id' => __('financial.errors.payroll_collector_active_employee_required'),
                ]);
            }

            return null;
        }

        return $actorEmployeeId;
    }

    /**
     * Resolve and validate the record's authoritative branch using a fresh read.
     * Rejects corrupt or cross-company snapshots/branches even for super admins.
     */
    protected function resolveValidatedBranchId(PayrollRecord $source): ?int
    {
        $freshRecord = $source->exists
            ? (PayrollRecord::query()->select(['id', 'company_id', 'employee_id', 'metadata'])->find($source->getKey()) ?? $source)
            : $source;

        $companyId = (int) $freshRecord->company_id;
        $meta = is_array($freshRecord->metadata) ? $freshRecord->metadata : [];

        if (array_key_exists('branch_id_snapshot', $meta) && $meta['branch_id_snapshot'] !== null) {
            $snapshot = $meta['branch_id_snapshot'];
            if (! is_numeric($snapshot) || (int) $snapshot <= 0) {
                throw ValidationException::withMessages([
                    'branch_id' => __('financial.errors.payroll_invalid_branch_snapshot'),
                ]);
            }

            $snapshotBranchId = (int) $snapshot;
            if (! Branch::query()->whereKey($snapshotBranchId)->where('company_id', $companyId)->exists()) {
                throw ValidationException::withMessages([
                    'branch_id' => __('financial.errors.payroll_invalid_branch_snapshot'),
                ]);
            }

            return $snapshotBranchId;
        }

        $employeeBranch = $freshRecord->employee_id
            ? Employee::query()->whereKey((int) $freshRecord->employee_id)->value('branch_id')
            : null;

        if ($employeeBranch === null) {
            return null;
        }

        if (! is_numeric($employeeBranch) || (int) $employeeBranch <= 0) {
            throw ValidationException::withMessages([
                'branch_id' => __('financial.errors.payroll_invalid_branch_snapshot'),
            ]);
        }

        $employeeBranchId = (int) $employeeBranch;
        if (! Branch::query()->whereKey($employeeBranchId)->where('company_id', $companyId)->exists()) {
            throw ValidationException::withMessages([
                'branch_id' => __('financial.errors.payroll_invalid_branch_snapshot'),
            ]);
        }

        return $employeeBranchId;
    }

    protected function safeNotificationBranchId(PayrollRecord $source, FinancialReceipt $receipt): ?int
    {
        if (is_numeric($receipt->branch_id) && (int) $receipt->branch_id > 0) {
            return (int) $receipt->branch_id;
        }

        $snapshot = is_array($source->metadata) ? ($source->metadata['branch_id_snapshot'] ?? null) : null;
        if (is_numeric($snapshot) && (int) $snapshot > 0) {
            return (int) $snapshot;
        }

        $empBranch = $source->employee?->branch_id;

        return is_numeric($empBranch) && (int) $empBranch > 0 ? (int) $empBranch : null;
    }

    public function defaultPayerName(Model $source, array $data): ?string
    {
        /** @var PayrollRecord $source */
        return $data['payer_name']
            ?? $source->employee?->user?->name
            ?? ('#'.$source->employee_id);
    }

    public function handoverCategory(): PaymentItemCategory
    {
        return PaymentItemCategory::SALARY_COLLECTION;
    }

    public function validateRecordAmount(Model $source, float $amount): void
    {
        /** @var PayrollRecord $source */
        $summary = PayrollRecordFinancialService::collectionSummary($source);
        $available = (float) $summary['available_to_settle'];

        if ($amount > $available + 0.009) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.exceeds_available_collection'),
            ]);
        }
    }

    public function validateConfirmAmount(Model $source, FinancialReceipt $receipt): void
    {
        /** @var PayrollRecord $source */
        $summary = PayrollRecordFinancialService::collectionSummary($source);
        $otherPending = round(max(0.0, (float) $summary['pending_receipts'] - (float) $receipt->amount), 2);
        $available = round(max(0.0, (float) $summary['due'] - (float) $summary['total_settled'] - (float) $summary['deduction_reserved'] - $otherPending), 2);

        if ((float) $receipt->amount > $available + 0.009) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.exceeds_available_collection'),
            ]);
        }
    }

    public function onReceiptRecorded(Model $source, FinancialReceipt $receipt, User $user): void
    {
        /** @var PayrollRecord $source */
        OperationsAuditService::recordFor(
            model: $source,
            actionType: 'financial_receipt_recorded',
            oldStatus: $source->payment_status?->value,
            newStatus: $source->payment_status?->value,
            payload: [
                'record_number' => $source->record_number,
                'receipt_number' => $receipt->receipt_number,
                'amount' => (float) $receipt->amount,
                'payment_method' => $receipt->payment_method?->value,
            ],
            userId: $user->id,
            companyId: (int) $source->company_id,
        );

        if (! $receipt->isCash() && $receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION) {
            DB::afterCommit(function () use ($source, $receipt, $user): void {
                NotificationDispatcher::translated(
                    record: $source,
                    eventKey: 'PayrollCollectionReceiptRecorded',
                    titleKey: 'financial.notifications.collection_receipt_recorded_title',
                    bodyKey: 'financial.notifications.collection_receipt_recorded_body',
                    parameters: [
                        'record' => (string) $source->record_number,
                        'receipt' => (string) $receipt->receipt_number,
                        'amount' => number_format((float) $receipt->amount, 2),
                    ],
                    icon: 'heroicon-o-receipt-percent',
                    color: 'info',
                    excludeUserIds: [$user->id],
                    context: [
                        'routing_mode' => 'operations_targeted',
                        'event_key' => 'PayrollCollectionReceiptRecorded',
                        'required_permission' => 'confirm_service_receipt',
                        'subject_type' => FinancialReceipt::class,
                        'subject_id' => $receipt->id,
                        'company_id' => (int) $source->company_id,
                        'branch_id' => $this->safeNotificationBranchId($source, $receipt),
                        'is_action_request' => true,
                    ],
                );
            });
        }
    }

    public function onReceiptConfirmed(Model $source, FinancialReceipt $receipt, User $user): void
    {
        /** @var PayrollRecord $source */
        $oldStatus = $source->payment_status?->value;
        $source = PayrollRecordFinancialService::syncCollection($source);

        OperationsAuditService::recordFor(
            model: $source,
            actionType: 'financial_receipt_confirmed',
            oldStatus: $oldStatus,
            newStatus: $source->payment_status?->value,
            payload: [
                'record_number' => $source->record_number,
                'receipt_number' => $receipt->receipt_number,
                'amount' => (float) $receipt->amount,
                'payment_method' => $receipt->payment_method?->value,
                'cash' => $receipt->isCash(),
            ],
            userId: $user->id,
            companyId: (int) $source->company_id,
        );

        if ($source->created_by && (int) $source->created_by !== (int) $user->id) {
            DB::afterCommit(function () use ($source, $receipt, $user): void {
                NotificationDispatcher::translated(
                    record: $source,
                    eventKey: 'PayrollCollectionReceiptConfirmed',
                    titleKey: 'financial.notifications.collection_receipt_confirmed_title',
                    bodyKey: 'financial.notifications.collection_receipt_confirmed_body',
                    parameters: [
                        'record' => (string) $source->record_number,
                        'receipt' => (string) $receipt->receipt_number,
                        'amount' => number_format((float) $receipt->amount, 2),
                    ],
                    icon: 'heroicon-o-check-circle',
                    color: 'success',
                    excludeUserIds: [$user->id],
                    context: [
                        'routing_mode' => 'operations_targeted',
                        'target_user_ids' => [(int) $source->created_by],
                        'subject_type' => FinancialReceipt::class,
                        'subject_id' => $receipt->id,
                        'company_id' => (int) $source->company_id,
                        'branch_id' => $this->safeNotificationBranchId($source, $receipt),
                    ],
                );
            });
        }
    }

    public function onReceiptReversed(Model $source, FinancialReceipt $receipt, string $reason, ?User $user = null): void
    {
        /** @var PayrollRecord $source */
        $oldStatus = $source->payment_status?->value;
        $source = PayrollRecordFinancialService::syncCollection($source);
        $actorId = $user?->id ?? auth()->id();

        OperationsAuditService::recordFor(
            model: $source,
            actionType: 'financial_receipt_reversed',
            oldStatus: $oldStatus,
            newStatus: $source->payment_status?->value,
            payload: [
                'record_number' => $source->record_number,
                'receipt_number' => $receipt->receipt_number,
                'amount' => (float) $receipt->amount,
                'reason' => $reason,
            ],
            userId: $actorId,
            companyId: (int) $source->company_id,
        );

        $targets = array_values(array_unique(array_filter([
            $receipt->collector?->user_id,
            $source->created_by,
        ])));

        if ($targets !== []) {
            DB::afterCommit(function () use ($source, $receipt, $reason, $actorId, $targets): void {
                NotificationDispatcher::translated(
                    record: $source,
                    eventKey: 'PayrollCollectionReceiptReversed',
                    titleKey: 'financial.notifications.collection_receipt_reversed_title',
                    bodyKey: 'financial.notifications.collection_receipt_reversed_body',
                    parameters: [
                        'record' => (string) $source->record_number,
                        'receipt' => (string) $receipt->receipt_number,
                        'amount' => number_format((float) $receipt->amount, 2),
                        'reason' => $reason,
                    ],
                    icon: 'heroicon-o-arrow-uturn-left',
                    color: 'danger',
                    excludeUserIds: array_filter([$actorId ? (int) $actorId : null]),
                    context: [
                        'routing_mode' => 'operations_targeted',
                        'target_user_ids' => $targets,
                        'subject_type' => FinancialReceipt::class,
                        'subject_id' => $receipt->id,
                        'company_id' => (int) $source->company_id,
                        'branch_id' => $this->safeNotificationBranchId($source, $receipt),
                    ],
                );
            });
        }
    }

    public function onBankTransferRejected(PayrollRecord $source, FinancialReceipt $receipt, string $reason, User $actor): void
    {
        OperationsAuditService::recordFor(
            model: $source,
            actionType: 'payroll_bank_transfer_rejected',
            oldStatus: FinancialReceiptStatus::PENDING_CONFIRMATION->value,
            newStatus: FinancialReceiptStatus::CANCELLED->value,
            payload: [
                'receipt_id' => $receipt->id,
                'receipt_number' => $receipt->receipt_number,
                'amount' => $receipt->amount,
                'reason' => $reason,
            ],
            userId: $actor->id,
        );

        if (! $receipt->created_by) {
            return;
        }

        DB::afterCommit(static function () use ($source, $receipt, $reason, $actor): void {
            NotificationDispatcher::translated(
                record: $source,
                eventKey: 'PayrollCollectionBankTransferRejected',
                titleKey: 'financial.notifications.collection_bank_rejected_title',
                bodyKey: 'financial.notifications.collection_bank_rejected_body',
                parameters: [
                    'record' => (string) $source->record_number,
                    'receipt' => (string) $receipt->receipt_number,
                    'amount' => number_format((float) $receipt->amount, 2),
                    'reason' => $reason,
                ],
                icon: 'heroicon-o-x-circle',
                color: 'danger',
                excludeUserIds: [$actor->id],
                context: [
                    'routing_mode' => 'operations_targeted',
                    'event_key' => 'PayrollCollectionBankTransferRejected',
                    'target_user_ids' => [(int) $receipt->created_by],
                    'subject_type' => FinancialReceipt::class,
                    'subject_id' => $receipt->id,
                    'company_id' => (int) $source->company_id,
                    'branch_id' => $receipt->branch_id,
                ],
            );
        });
    }

    public function onHandoverChanged(Model $source): void
    {
        /** @var PayrollRecord $source */
        PayrollRecordFinancialService::syncCollection($source);
    }
}
