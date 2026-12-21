<?php

namespace App\Filament\Concerns;

use App\Enums\TaskStatus;
use App\Filament\Resources\TaskAssignments\TaskAssignmentResource;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\TaskAssignmentItemReview;
use App\Models\UnifiedDeficiencyTask;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use App\Services\Performance\ServicePerformanceSummaryService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalApprovalService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use App\Services\Tasks\TaskAssignmentItemReviewService;
use App\Services\Tasks\TaskAssignmentSummaryService;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared "employee performance" dashboard used by "My Tasks" and by the
 * employee performance page opened from the employee file.
 *
 * Task and service cards have separate eligibility rules. All task numbers
 * come from TaskAssignmentSummaryService and all service numbers come from
 * ServicePerformanceSummaryService, so every entry point matches. Every
 * computed property and export re-authorizes the employee on the server.
 */
trait HasTaskPerformanceDashboard
{
    public ?string $month = null;

    public ?string $cardFilter = null;

    public ?string $serviceCardFilter = null;

    public string $search = '';

    public string $statusQuickFilter = 'all';

    #[Locked]
    public ?int $activeReviewItemId = null;

    #[Locked]
    public ?int $expectedReviewId = null;

    public ?string $submissionNote = null;

    public ?string $approvalScore = null;

    public ?string $approvalNote = null;

    public string $returnCategory = TaskAssignmentItemReview::RETURN_EXECUTION_DEFECT;

    public ?string $returnReason = null;

    public ?string $extensionNewDueDate = null;

    public ?string $extensionReason = null;

    public ?string $escalationReason = null;

    #[Locked]
    public ?int $activeRenewalRequestId = null;

    public string $renewalFeeMode = Invoice::RENEWAL_FEE_WITH_FEE;

    public ?string $renewalNewExpiryDate = null;

    public ?string $renewalAmount = null;

    public string $renewalPaymentMethod = 'cash';

    public ?string $renewalReferenceNumber = null;

    public ?int $renewalAlreadyPaidTxId = null;

    public ?string $renewalNotes = null;

    abstract protected function performanceEmployee(): ?Employee;

    /**
     * Overridden by MyTasks only so HR employee performance profiles never
     * expose personal renewal claiming or submission controls.
     */
    public function supportsRenewalSelfService(): bool
    {
        return false;
    }

    /**
     * Entry-point specific authorization checks.
     */
    protected function authorizePerformance(Employee $employee): void {}

    public function mountHasTaskPerformanceDashboard(): void
    {
        $this->month = TaskAssignmentSummaryService::monthStart($this->month)->format('Y-m');
    }

    public function getView(): string
    {
        return 'filament.tasks.performance';
    }

    public function getTitle(): string|Htmlable
    {
        return __('tasks.performance.title');
    }

    public function updatedMonth(): void
    {
        $this->cardFilter = null;
        $this->serviceCardFilter = null;
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function monthOptions(): array
    {
        return TaskAssignmentSummaryService::monthOptions();
    }

    #[Computed]
    public function performance(): ?array
    {
        $employee = $this->performanceEmployee();

        if (! $employee) {
            return null;
        }

        $this->authorizePerformance($employee);

        $user = auth()->user();
        $periodStart = TaskAssignmentSummaryService::monthStart($this->month);
        $periodEnd = $periodStart->copy()->endOfMonth();

        $taskVisible = $user !== null
            && EmployeePerformanceAccessService::canViewTaskData($user, $employee, $periodStart, $periodEnd);
        $serviceVisible = $user !== null
            && EmployeePerformanceAccessService::canViewServiceData($user, $employee, $periodStart, $periodEnd);

        abort_unless($taskVisible || $serviceVisible, 403);

        $filters = ['month' => $this->month];
        if ($user !== null && EmployeePerformanceAccessService::isSelf($user, $employee)) {
            $filters['self_employee_id'] = (int) $employee->id;
        }
        $row = $taskVisible
            ? TaskAssignmentSummaryService::employeeRow($employee->id, $filters)
            : null;

        if ($taskVisible) {
            abort_if($row === null, 404);
        }

        return [
            'employee' => $row ?? $employee,
            'items' => $taskVisible
                ? TaskAssignmentSummaryService::employeeItems($employee->id, $filters)
                : collect(),
            'filters' => $filters,
            'task_visible' => $taskVisible,
            'service_visible' => $serviceVisible,
            'weighted_percentage' => ($row && (float) ($row->weight_sum ?? 0) > 0)
                ? TaskAssignmentSummaryService::weightedPercentage($row)
                : null,
            'completion_rate' => $row ? TaskAssignmentSummaryService::completionRate($row) : null,
            'on_time_rate' => $row ? TaskAssignmentSummaryService::onTimeRate($row) : null,
            'is_closed_month' => $periodEnd->isBefore(today()),
        ];
    }

    /**
     * Operational services, deficiencies and their statement for the current
     * employee and month. The card filter selects the same query behind the
     * number that was clicked.
     */
    #[Computed]
    public function servicePerformance(): ?array
    {
        $data = $this->performance;

        if (! $data || ! $data['service_visible']) {
            return null;
        }

        $employee = $data['employee'];
        $target = $this->performanceEmployee();
        $filters = $data['filters'];

        $category = match ($this->serviceCardFilter) {
            'active' => ServicePerformanceSummaryService::CATEGORY_ACTIVE,
            'completed' => ServicePerformanceSummaryService::CATEGORY_COMPLETED,
            'overdue' => ServicePerformanceSummaryService::CATEGORY_OVERDUE,
            default => null,
        };

        $showDeficienciesOnly = $this->serviceCardFilter === 'assigned_deficiencies';
        $deficiencyFilters = $filters;

        return [
            'stats' => ServicePerformanceSummaryService::stats($employee->id, $filters, $target),
            'transactions' => $showDeficienciesOnly
                ? collect()
                : ServicePerformanceSummaryService::transactions($employee->id, $filters, $category, $target),
            'deficiencies' => ServicePerformanceSummaryService::assignedDeficiencies(
                $employee->id,
                $deficiencyFilters,
                $target
            ),
            'deficiencies_only' => $showDeficienciesOnly,
        ];
    }

    /**
     * Items filtered by the clicked task KPI card.
     *
     * @return Collection<int, TaskAssignmentItem>
     */
    #[Computed]
    public function performanceItems(): Collection
    {
        $items = collect($this->performance['items'] ?? []);
        $monthStart = TaskAssignmentSummaryService::monthStart($this->month);
        $monthEnd = $monthStart->copy()->endOfMonth();

        $filtered = match ($this->cardFilter) {
            'completed' => $items->filter(fn (TaskAssignmentItem $item) => $item->status === TaskStatus::COMPLETED
                && $item->completed_at !== null
                && $item->completed_at->betweenIncluded($monthStart, $monthEnd)),
            'due' => $items->filter(fn (TaskAssignmentItem $item) => $item->due_date !== null
                && $item->due_date->betweenIncluded($monthStart, $monthEnd)),
            'overdue' => $items->filter(fn (TaskAssignmentItem $item) => ($item->status?->isEmployeeOpen() ?? false)
                && $item->due_date !== null
                && $item->due_date->lt(today())),
            'pending_review' => $items->filter(fn (TaskAssignmentItem $item) => $item->status === TaskStatus::PENDING_REVIEW),
            'postponed' => $items->filter(fn (TaskAssignmentItem $item) => $item->status === TaskStatus::POSTPONED),
            default => $items,
        };

        if ($this->statusQuickFilter === 'action_needed') {
            $filtered = $filtered->filter(fn (TaskAssignmentItem $item) => ($item->status?->isEmployeeOpen() ?? false)
                || $item->status === TaskStatus::RETURNED_FOR_REVISION);
        }

        $needle = mb_strtolower(trim($this->search));
        if ($needle !== '') {
            $filtered = $filtered->filter(function (TaskAssignmentItem $item) use ($needle): bool {
                $taskName = mb_strtolower((string) ($item->task?->name ?? ''));
                $assignmentNo = mb_strtolower((string) ($item->taskAssignment?->transaction_number ?? ''));

                return str_contains($taskName, $needle) || str_contains($assignmentNo, $needle);
            });
        }

        return $filtered->values();
    }

    public function clearTaskFilters(): void
    {
        $this->cardFilter = null;
        $this->statusQuickFilter = 'all';
        $this->search = '';
    }

    public function filterCard(?string $filter): void
    {
        $this->cardFilter = $filter === $this->cardFilter ? null : $filter;
    }

    public function filterServiceCard(?string $filter): void
    {
        $this->serviceCardFilter = $filter === $this->serviceCardFilter ? null : $filter;
    }

    public function clearServiceCardFilter(): void
    {
        $this->serviceCardFilter = null;
    }

    public function setMonth(string $month): void
    {
        $this->month = TaskAssignmentSummaryService::monthStart($month)->format('Y-m');
        $this->cardFilter = null;
        $this->serviceCardFilter = null;
    }

    public function previousMonth(): void
    {
        $this->setMonth(TaskAssignmentSummaryService::monthStart($this->month)->subMonth()->format('Y-m'));
    }

    public function nextMonth(): void
    {
        $this->setMonth(TaskAssignmentSummaryService::monthStart($this->month)->addMonth()->format('Y-m'));
    }

    public function currentMonth(): void
    {
        $this->setMonth(now()->format('Y-m'));
    }

    /**
     * Link to the assignment edit page only when the user may update it.
     */
    public function assignmentUrl(TaskAssignmentItem $item): ?string
    {
        $assignment = $item->taskAssignment;

        if (! $assignment || ! TaskAssignmentResource::canEdit($assignment)) {
            return null;
        }

        return TaskAssignmentResource::getUrl('edit', ['record' => $assignment]);
    }

    public function exportCsv(): StreamedResponse
    {
        $employee = $this->performanceEmployee();
        abort_if($employee === null, 403);
        $this->authorizePerformance($employee);

        $data = $this->performance;
        abort_unless($data['task_visible'] ?? false, 403);

        $items = $this->performanceItems;

        return response()->streamDownload(function () use ($items) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                __('tasks.summary.columns.task'),
                __('tasks.fields.transaction_number'),
                __('tasks.fields.item_status'),
                __('tasks.fields.assignment_date'),
                __('tasks.fields.due_date'),
                __('tasks.fields.completed_at'),
                __('tasks.fields.weight'),
                __('tasks.fields.score'),
                __('tasks.fields.score_percentage'),
            ]);

            foreach ($items as $item) {
                fputcsv($handle, [
                    $item->task?->name ?? '',
                    $item->taskAssignment?->transaction_number ?? '',
                    $item->status?->getLabel() ?? '',
                    $item->taskAssignment?->assignment_date?->format('Y-m-d') ?? '',
                    $item->due_date?->format('Y-m-d') ?? '',
                    $item->completed_at?->format('Y-m-d') ?? '',
                    number_format((float) $item->weight, 2, '.', ''),
                    number_format((float) $item->score, 2, '.', ''),
                    number_format((float) $item->score_percentage, 2, '.', ''),
                ]);
            }

            fclose($handle);
        }, 'my-tasks-'.($this->month ?? now()->format('Y-m')).'.csv');
    }

    public function canViewAssignments(): bool
    {
        return Gate::allows('viewAny', TaskAssignment::class);
    }

    public function canSubmitItem(TaskAssignmentItem $item): bool
    {
        $user = auth()->user();

        return $user !== null && TaskAssignmentItemReviewService::canSubmit($user, $item);
    }

    public function canEscalateItem(TaskAssignmentItem $item): bool
    {
        $user = auth()->user();

        return $user !== null && TaskAssignmentItemReviewService::canEscalate($user, $item);
    }

    public function canReviewItem(TaskAssignmentItem $item): bool
    {
        $user = auth()->user();

        return $user !== null && TaskAssignmentItemReviewService::canReview($user, $item);
    }

    public function canExtendItemDueDate(TaskAssignmentItem $item): bool
    {
        $user = auth()->user();

        return $user !== null && TaskAssignmentItemReviewService::canExtendDueDate($user, $item);
    }

    /**
     * Available shared document renewal requests claimable by the logged-in user in MyTasks.
     * Kept independent of the month filter so available claims are never hidden.
     *
     * @return Collection<int, UnifiedDeficiencyTask>
     */
    #[Computed]
    public function availableRenewalRequests(): Collection
    {
        if (! $this->supportsRenewalSelfService()) {
            return collect();
        }

        $user = auth()->user();
        if (! $user) {
            return collect();
        }

        return DocumentRenewalAccessService::scopeAvailableForClaimQuery(
            UnifiedDeficiencyTask::query()->documentRenewals()->with(['company']),
            $user,
        )->orderByDesc('id')->get();
    }

    /** @var array<string, mixed>|null */
    private ?array $renewalAccessContextCache = null;

    #[Computed]
    public function activeRenewalRequest(): ?UnifiedDeficiencyTask
    {
        if (! $this->activeRenewalRequestId) {
            return null;
        }

        $user = auth()->user();
        if (! $user) {
            $this->resetRenewalModalState();

            return null;
        }

        $request = UnifiedDeficiencyTask::query()
            ->documentRenewals()
            ->with(['company', 'responsibleEmployee.user'])
            ->find($this->activeRenewalRequestId);

        if (! $request instanceof UnifiedDeficiencyTask || ! DocumentRenewalAccessService::canViewRequest($user, $request)) {
            $this->resetRenewalModalState();

            return null;
        }

        return $request;
    }

    /**
     * Request-scoped user renewal visibility context so per-item checks in Blade
     * (details button and submit button) incur zero extra queries per row.
     *
     * @return array{
     *     user_id: int,
     *     employee_id: ?int,
     *     is_active: bool,
     *     is_saudi_eligible: bool,
     *     is_super_admin: bool,
     *     is_owner: bool,
     *     has_treasury: bool,
     *     branch_id: ?int,
     *     managed_companies: array<int, int>,
     *     authorized_companies: array<int, int>,
     *     covered_companies: array<int, int>,
     *     allowed_doc_types: array<string, bool>
     * }
     */
    private function renewalAccessContext(): array
    {
        $user = auth()->user();
        if (! $user) {
            return [
                'user_id' => 0,
                'employee_id' => null,
                'is_active' => false,
                'is_saudi_eligible' => false,
                'is_super_admin' => false,
                'is_owner' => false,
                'has_treasury' => false,
                'branch_id' => null,
                'managed_companies' => [],
                'authorized_companies' => [],
                'covered_companies' => [],
                'allowed_doc_types' => [],
            ];
        }

        if ($this->renewalAccessContextCache !== null && $this->renewalAccessContextCache['user_id'] === (int) $user->id) {
            return $this->renewalAccessContextCache;
        }

        $isActive = DocumentRenewalAccessService::isUserActive($user);
        $employee = $user->employee;
        $isSaudiEligible = $isActive
            && $employee instanceof Employee
            && EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee);

        $isSuperAdmin = $isActive && $user->isSuperAdmin();
        $isOwner = $isActive && $user->isOwner();
        $managedCompanies = $isActive ? DocumentRenewalAccessService::v2ResponsibleCompanyIdsForUser($user, fresh: true) : [];
        $hasTreasury = $isActive && ($isSuperAdmin
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction'));
        $authorizedCompanies = ($isOwner || $hasTreasury)
            ? CompanyFormService::getAuthorizedCompanyIds($user)
            : [];

        $coveredCompanies = ($isSaudiEligible && $employee)
            ? DocumentRenewalAccessService::coveredCompanyIdsForManager($employee)
            : [];

        $allowedDocTypes = [];
        if ($coveredCompanies !== []) {
            foreach (RenewalDocumentRegistry::allTypes() as $type) {
                if (DocumentRenewalAccessService::userHasExplicitRenewalPermission($user, RenewalDocumentRegistry::permissionFor($type))) {
                    $allowedDocTypes[$type] = true;
                }
            }
        }

        return $this->renewalAccessContextCache = [
            'user_id' => (int) $user->id,
            'employee_id' => $employee?->id ? (int) $employee->id : null,
            'is_active' => $isActive,
            'is_saudi_eligible' => $isSaudiEligible,
            'is_super_admin' => $isSuperAdmin,
            'is_owner' => $isOwner,
            'has_treasury' => $hasTreasury,
            'branch_id' => DocumentRenewalAccessService::userRestrictedBranchId($user),
            'managed_companies' => $managedCompanies,
            'authorized_companies' => $authorizedCompanies,
            'covered_companies' => $coveredCompanies,
            'allowed_doc_types' => $allowedDocTypes,
        ];
    }

    public function canViewRenewalItem(TaskAssignmentItem $item): bool
    {
        if (! $item->isDocumentRenewal()) {
            return false;
        }

        $request = $item->renewalRequest;
        if (! $request instanceof UnifiedDeficiencyTask) {
            return false;
        }

        $ctx = $this->renewalAccessContext();
        if (! $ctx['is_active']) {
            return false;
        }

        if ($ctx['is_super_admin']) {
            return true;
        }

        $companyId = (int) $request->company_id;
        $reqBranch = filled($request->metadata['branch_id'] ?? null)
            ? (int) $request->metadata['branch_id']
            : null;

        if ($request->isRenewalV2()) {
            if (in_array($companyId, $ctx['managed_companies'], true)) {
                return true;
            }

            if ($ctx['has_treasury'] && in_array($companyId, $ctx['authorized_companies'], true)) {
                return ! ($reqBranch !== null && $ctx['branch_id'] !== null && $ctx['branch_id'] !== $reqBranch);
            }

            return false;
        }

        if ($ctx['employee_id'] !== null && $ctx['employee_id'] === (int) $request->responsible_employee_id) {
            return true;
        }

        if (($ctx['is_owner'] || $ctx['has_treasury']) && in_array($companyId, $ctx['authorized_companies'], true)) {
            return ! ($reqBranch !== null && $ctx['branch_id'] !== null && $ctx['branch_id'] !== $reqBranch);
        }

        return false;
    }

    public function canSubmitRenewalItem(TaskAssignmentItem $item): bool
    {
        if (! $this->supportsRenewalSelfService() || ! $item->isDocumentRenewal()) {
            return false;
        }

        $request = $item->renewalRequest;
        if (! $request instanceof UnifiedDeficiencyTask) {
            return false;
        }

        if (! in_array($request->status, [
            UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
        ], true)) {
            return false;
        }

        $ctx = $this->renewalAccessContext();
        if (! $ctx['is_active'] || ! $ctx['is_saudi_eligible'] || $ctx['employee_id'] !== (int) $request->responsible_employee_id) {
            return false;
        }

        $type = (string) ($request->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($type)) {
            return false;
        }

        if ($request->isRenewalV2()) {
            return in_array((int) $request->company_id, $ctx['managed_companies'], true);
        }

        return isset($ctx['allowed_doc_types'][$type])
            && in_array((int) $request->company_id, $ctx['covered_companies'], true);
    }

    public function claimRenewalRequest(int $requestId): void
    {
        abort_unless($this->supportsRenewalSelfService(), 403);
        $user = auth()->user();
        abort_if($user === null, 403);

        $request = UnifiedDeficiencyTask::query()->documentRenewals()->findOrFail($requestId);

        try {
            $result = DocumentRenewalClaimService::claim($user, $request);
        } catch (AuthorizationException|ValidationException $e) {
            $message = $e instanceof ValidationException
                ? ($e->validator->errors()->first() ?: __('document_renewals.errors.already_claimed_or_closed'))
                : ($e->getMessage() ?: __('document_renewals.errors.not_eligible_to_claim'));

            Notification::make()->title($message)->danger()->send();
            unset($this->availableRenewalRequests, $this->performance, $this->performanceItems);

            return;
        }

        unset($this->availableRenewalRequests, $this->performance, $this->performanceItems);

        Notification::make()
            ->title($result['already_claimed_by_user']
                ? __('document_renewals.actions.claim_already_yours')
                : __('document_renewals.actions.claim_success'))
            ->success()
            ->send();
    }

    public function openRenewalSubmitModal(int $itemId): void
    {
        abort_unless($this->supportsRenewalSelfService(), 403);
        $user = auth()->user();
        abort_if($user === null, 403);

        $item = $this->resolveAuthorizedPerformanceItem($itemId);
        $request = $item->renewalRequest;
        abort_unless($request instanceof UnifiedDeficiencyTask && DocumentRenewalAccessService::canEditRenewalWork($user, $request), 403);

        $meta = is_array($request->metadata) ? $request->metadata : [];
        $latest = is_array($meta['latest_submission'] ?? null) ? $meta['latest_submission'] : [];

        $this->activeRenewalRequestId = $request->getKey();
        $this->renewalFeeMode = (string) ($meta['renewal_fee_mode'] ?? Invoice::RENEWAL_FEE_WITH_FEE);
        $this->renewalNewExpiryDate = $meta['proposed_new_expiry_date'] ?? null;
        $this->renewalAmount = isset($latest['amount']) && (float) $latest['amount'] > 0
            ? number_format((float) $latest['amount'], 2, '.', '')
            : null;
        $this->renewalPaymentMethod = (string) ($latest['payment_method'] ?? 'cash');
        $this->renewalReferenceNumber = $latest['reference_number'] ?? null;
        $this->renewalAlreadyPaidTxId = filled($latest['already_paid_treasury_transaction_id'] ?? null)
            ? (int) $latest['already_paid_treasury_transaction_id']
            : null;
        $this->renewalNotes = $latest['notes'] ?? null;

        $this->resetValidation();
        $this->dispatch('open-modal', id: 'renewal-submit-modal');
    }

    public function submitRenewalForTreasury(): void
    {
        abort_unless($this->supportsRenewalSelfService(), 403);
        $user = auth()->user();
        abort_if($user === null, 403);

        $request = $this->activeRenewalRequestId
            ? UnifiedDeficiencyTask::query()->documentRenewals()->find((int) $this->activeRenewalRequestId)
            : null;

        if (! $request instanceof UnifiedDeficiencyTask || ! DocumentRenewalAccessService::canEditRenewalWork($user, $request)) {
            $this->resetRenewalModalState();
            $this->dispatch('close-modal', id: 'renewal-submit-modal');
            Notification::make()
                ->title(__('document_renewals.errors.cannot_submit'))
                ->danger()
                ->send();

            return;
        }

        try {
            DocumentRenewalApprovalService::submitForTreasury(
                user: $user,
                request: $request,
                payload: [
                    'fee_mode' => $this->renewalFeeMode,
                    'amount' => $this->renewalFeeMode === Invoice::RENEWAL_FEE_NO_FEE ? 0 : ($this->renewalAmount ?? 0),
                    'new_expiry_date' => (string) ($this->renewalNewExpiryDate ?? ''),
                    'payment_method' => $this->renewalFeeMode === Invoice::RENEWAL_FEE_WITH_FEE ? $this->renewalPaymentMethod : null,
                    'reference_number' => $this->renewalFeeMode === Invoice::RENEWAL_FEE_WITH_FEE ? $this->renewalReferenceNumber : null,
                    'already_paid_treasury_transaction_id' => $request->isRenewalV2() && $this->renewalFeeMode === Invoice::RENEWAL_FEE_WITH_FEE ? $this->renewalAlreadyPaidTxId : null,
                    'notes' => $this->renewalNotes,
                ],
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetRenewalModalState();
        $this->dispatch('close-modal', id: 'renewal-submit-modal');
        Notification::make()->title(__('document_renewals.actions.submit_success'))->success()->send();
    }

    public function openRenewalDetailsModal(int $itemId): void
    {
        $user = auth()->user();
        abort_if($user === null, 403);

        $item = $this->resolveAuthorizedPerformanceItem($itemId);
        $request = $item->renewalRequest;
        if (! $request instanceof UnifiedDeficiencyTask || ! DocumentRenewalAccessService::canViewRequest($user, $request)) {
            $this->resetRenewalModalState();
            $this->dispatch('close-modal', id: 'renewal-details-modal');
            abort(403);
        }

        $this->activeRenewalRequestId = $request->getKey();
        $this->dispatch('open-modal', id: 'renewal-details-modal');
    }

    private function resetRenewalModalState(): void
    {
        $this->activeRenewalRequestId = null;
        $this->renewalFeeMode = Invoice::RENEWAL_FEE_WITH_FEE;
        $this->renewalNewExpiryDate = null;
        $this->renewalAmount = null;
        $this->renewalPaymentMethod = 'cash';
        $this->renewalReferenceNumber = null;
        $this->renewalAlreadyPaidTxId = null;
        $this->renewalNotes = null;
        unset($this->activeRenewalRequest, $this->availableRenewalRequests, $this->renewalLinkableTransactions, $this->performance, $this->performanceItems);
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function renewalLinkableTransactions(): array
    {
        $user = auth()->user();
        $request = $this->activeRenewalRequest;
        if (! $user || ! $request instanceof UnifiedDeficiencyTask || ! $request->isRenewalV2()) {
            return [];
        }

        $amount = is_numeric($this->renewalAmount) && (float) $this->renewalAmount > 0
            ? (float) $this->renewalAmount
            : null;

        return DocumentRenewalAccessService::linkableTreasuryTransactionOptions($user, $request, $amount);
    }

    #[Computed]
    public function activeReviewItem(): ?TaskAssignmentItem
    {
        if (! $this->activeReviewItemId) {
            return null;
        }

        return TaskAssignmentItem::query()
            ->with(['task', 'taskAssignment.employee', 'reviews.submitter', 'reviews.decider'])
            ->find($this->activeReviewItemId);
    }

    public function openSubmitModal(int $itemId): void
    {
        $item = $this->resolveAuthorizedPerformanceItem($itemId);
        $this->activeReviewItemId = $item->getKey();
        $this->submissionNote = null;
        $this->resetValidation();
        $this->dispatch('open-modal', id: 'task-item-submit-modal');
    }

    public function submitItemForReview(): void
    {
        $user = auth()->user();
        abort_if($user === null, 403);
        $item = $this->resolveAuthorizedPerformanceItem((int) $this->activeReviewItemId);

        try {
            TaskAssignmentItemReviewService::submitForReview($user, $item, $this->submissionNote);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetReviewModalState();
        $this->dispatch('close-modal', id: 'task-item-submit-modal');
        Notification::make()->title(__('tasks.review.notifications.saved_submitted'))->success()->send();
    }

    public function openApproveModal(int $itemId): void
    {
        $item = $this->resolveAuthorizedPerformanceItem($itemId);
        $this->activeReviewItemId = $item->getKey();
        $this->expectedReviewId = TaskAssignmentItemReviewService::latestPendingReviewId($item);
        $this->approvalScore = number_format((float) $item->weight, 2, '.', '');
        $this->approvalNote = null;
        $this->resetValidation();
        $this->dispatch('open-modal', id: 'task-item-approve-modal');
    }

    public function approveItemReview(): void
    {
        $user = auth()->user();
        abort_if($user === null, 403);
        $item = $this->resolveAuthorizedPerformanceItem((int) $this->activeReviewItemId);

        if (! is_numeric($this->approvalScore)) {
            $this->addError('approvalScore', __('tasks.review.errors.invalid_score'));

            return;
        }

        if ($this->expectedReviewId === null) {
            $this->addError('score', __('tasks.review.errors.no_pending_submission'));

            return;
        }

        try {
            TaskAssignmentItemReviewService::approve($user, $item, (float) $this->approvalScore, $this->approvalNote, $this->expectedReviewId);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetReviewModalState();
        $this->dispatch('close-modal', id: 'task-item-approve-modal');
        Notification::make()->title(__('tasks.review.notifications.saved_approved'))->success()->send();
    }

    public function openReturnModal(int $itemId): void
    {
        $item = $this->resolveAuthorizedPerformanceItem($itemId);
        $this->activeReviewItemId = $item->getKey();
        $this->expectedReviewId = TaskAssignmentItemReviewService::latestPendingReviewId($item);
        $this->returnCategory = TaskAssignmentItemReview::RETURN_EXECUTION_DEFECT;
        $this->returnReason = null;
        $this->resetValidation();
        $this->dispatch('open-modal', id: 'task-item-return-modal');
    }

    public function returnItemForRevision(): void
    {
        $user = auth()->user();
        abort_if($user === null, 403);
        $item = $this->resolveAuthorizedPerformanceItem((int) $this->activeReviewItemId);

        if ($this->expectedReviewId === null) {
            $this->addError('reason', __('tasks.review.errors.no_pending_submission'));

            return;
        }

        try {
            TaskAssignmentItemReviewService::returnForRevision(
                $user,
                $item,
                (string) ($this->returnReason ?? ''),
                $this->returnCategory,
                $this->expectedReviewId,
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetReviewModalState();
        $this->dispatch('close-modal', id: 'task-item-return-modal');
        Notification::make()->title(__('tasks.review.notifications.saved_returned'))->warning()->send();
    }

    public function openExtendModal(int $itemId): void
    {
        $item = $this->resolveAuthorizedPerformanceItem($itemId);
        $this->activeReviewItemId = $item->getKey();
        $this->extensionNewDueDate = $item->due_date?->toDateString() ?? now()->toDateString();
        $this->extensionReason = null;
        $this->resetValidation();
        $this->dispatch('open-modal', id: 'task-item-extend-modal');
    }

    public function extendItemDueDate(): void
    {
        $user = auth()->user();
        abort_if($user === null, 403);
        $item = $this->resolveAuthorizedPerformanceItem((int) $this->activeReviewItemId);

        try {
            TaskAssignmentItemReviewService::extendDueDate(
                $user,
                $item,
                (string) ($this->extensionNewDueDate ?? ''),
                (string) ($this->extensionReason ?? ''),
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetReviewModalState();
        $this->dispatch('close-modal', id: 'task-item-extend-modal');
        Notification::make()->title(__('tasks.review.notifications.saved_extended'))->info()->send();
    }

    public function openHistoryModal(int $itemId): void
    {
        $item = $this->resolveAuthorizedPerformanceItem($itemId);
        $this->activeReviewItemId = $item->getKey();
        $this->dispatch('open-modal', id: 'task-item-history-modal');
    }

    public function openEscalateModal(int $itemId): void
    {
        $item = $this->resolveAuthorizedPerformanceItem($itemId);
        $this->activeReviewItemId = $item->getKey();
        $this->escalationReason = null;
        $this->resetValidation();
        $this->dispatch('open-modal', id: 'task-item-escalate-modal');
    }

    public function escalateItem(): void
    {
        $user = auth()->user();
        abort_if($user === null, 403);
        $item = $this->resolveAuthorizedPerformanceItem((int) $this->activeReviewItemId);

        try {
            TaskAssignmentItemReviewService::escalate($user, $item, (string) ($this->escalationReason ?? ''));
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetReviewModalState();
        $this->dispatch('close-modal', id: 'task-item-escalate-modal');
        Notification::make()->title(__('tasks.review.notifications.saved_escalated'))->warning()->send();
    }

    private function resolveAuthorizedPerformanceItem(int $itemId): TaskAssignmentItem
    {
        $employee = $this->performanceEmployee();
        abort_if($employee === null, 403);
        $this->authorizePerformance($employee);

        $item = TaskAssignmentItem::query()
            ->with(['task', 'taskAssignment.employee'])
            ->findOrFail($itemId);

        abort_unless((int) ($item->taskAssignment?->employee_id ?? 0) === (int) $employee->getKey(), 403);

        return $item;
    }

    private function resetReviewModalState(): void
    {
        $this->activeReviewItemId = null;
        $this->expectedReviewId = null;
        $this->submissionNote = null;
        $this->approvalScore = null;
        $this->approvalNote = null;
        $this->returnCategory = TaskAssignmentItemReview::RETURN_EXECUTION_DEFECT;
        $this->returnReason = null;
        $this->extensionNewDueDate = null;
        $this->extensionReason = null;
        $this->escalationReason = null;
        unset($this->performance, $this->performanceItems, $this->activeReviewItem);
    }
}
