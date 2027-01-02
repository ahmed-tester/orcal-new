<?php

namespace App\Filament\Resources\FinancialApprovalRequests\Pages;

use App\Enums\FinancialReceiptStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Resources\FinancialApprovalRequests\FinancialApprovalRequestResource;
use App\Filament\Resources\FinancialApprovalRequests\Tables\FinancialApprovalRequestsTable;
use App\Models\FinancialReceipt;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Services\Financial\Approvals\ApprovalWorkflowService;
use App\Services\Installments\InstallmentApprovalData;
use App\Services\Installments\InstallmentApprovalReservationService;
use App\Services\Installments\InstallmentApprovalScopeService;
use App\Services\Installments\InstallmentApprovalService;
use App\Services\Installments\InstallmentDirectCashService;
use App\Services\Payroll\PayrollApprovalDeductionDetailsService;
use App\Services\Payroll\PayrollTreasuryPreviewService;
use App\Services\Violations\ViolationApprovalData;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;

class ViewFinancialApprovalRequest extends ViewRecord
{
    use WithPagination;

    protected static string $resource = FinancialApprovalRequestResource::class;

    protected string $view = 'filament.financial-approvals.view-request';

    public string $search = '';

    public string $companyFilter = '';

    public int $perPage = 25;

    #[Locked]
    public ?int $selectedDeductionItemId = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless(
            auth()->user() !== null && ApprovalWorkflowService::canViewRequest(auth()->user(), $this->getApprovalRecord()),
            403
        );

        $this->getApprovalRecord()->load([
            'companies',
            'submitter',
            'treasuryReviewer',
            'treasuryReviewerDepartment',
            'managerDepartment',
            'managerUser',
            'violationTransaction',
            'installment',
            'installmentSchedule',
            'disbursedInstallment',
            'installmentPayment',
            'parentRequest:id,request_number',
            'logs.actor',
        ]);
    }

    public function getTitle(): string
    {
        return ApprovalWorkflowService::detailsHeading($this->getApprovalRecord());
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedCompanyFilter(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->perPage = in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 25;
        $this->resetPage();
    }

    public function filterByCompany(?int $companyId): void
    {
        $value = $companyId ? (string) $companyId : '';
        $this->companyFilter = $this->companyFilter === $value ? '' : $value;
        $this->resetPage();
    }

    public function openDeductionDetails(int $itemId): void
    {
        $request = $this->getApprovalRecord();
        if (! $request->isPayroll()) {
            return;
        }

        $exists = $request->items()
            ->where('version', $request->version)
            ->whereKey($itemId)
            ->exists();

        if (! $exists) {
            return;
        }

        $this->selectedDeductionItemId = $itemId;
        $this->dispatch('open-modal', id: 'approval-deduction-details');
    }

    public function closeDeductionDetails(): void
    {
        $this->selectedDeductionItemId = null;
        $this->dispatch('close-modal', id: 'approval-deduction-details');
    }

    protected function getHeaderActions(): array
    {
        $request = $this->getApprovalRecord();

        $resubmitUrl = ApprovalWorkflowService::resubmitUrl($request);

        $resubmitAction = Action::make('resubmit_request')
            ->label(__('violations.transactions.approval.actions.resubmit'))
            ->icon('heroicon-o-arrow-path')
            ->color('primary')
            ->visible(fn (): bool => $resubmitUrl !== null
                && $request->status === FinancialApprovalStatus::RETURNED
                && auth()->id() === $request->submitted_by
                && ($request->metadata['direct_cash']['state'] ?? null) !== 'refunded'
                && ! $request->childRequests()->where('status', '!=', FinancialApprovalStatus::CANCELLED->value)->exists())
            ->url(fn (): string => (string) $resubmitUrl);

        $settleCashAction = Action::make('settle_rejected_cash_custody')
            ->label(InstallmentApprovalData::isDirectRequest($request) ? __('direct_cash.refund') : __('finance.installments.approval.actions.settle_rejected_cash'))
            ->icon('heroicon-o-banknotes')
            ->color('warning')
            ->visible(function () use ($request): bool {
                $user = auth()->user();
                if ($user && InstallmentApprovalData::isDirectRequest($request)) {
                    return InstallmentDirectCashService::canRefund($user, $request);
                }
                $receipt = $this->installmentReceipt;

                return $user !== null
                    && $request->isInstallment()
                    && $receipt !== null
                    && $receipt->isCash()
                    && $receipt->status === FinancialReceiptStatus::CONFIRMED
                    && InstallmentApprovalScopeService::canSettleRejectedReceipt($user, $request);
            })
            ->form([
                TextInput::make('recipient_name')
                    ->label(__('finance.installments.approval.fields.refund_recipient'))
                    ->required()
                    ->maxLength(255),
                FileUpload::make('proof_path')
                    ->label(__('finance.installments.approval.fields.refund_proof'))
                    ->disk('local')
                    ->directory('private/installment-refund-proofs')
                    ->visibility('private')
                    ->required(),
                Textarea::make('reason')
                    ->label(__('financial.approval.fields.reason'))
                    ->required()
                    ->rows(3),
            ])
            ->action(function (array $data) use ($request): void {
                try {
                    if (InstallmentApprovalData::isDirectRequest($request)) {
                        InstallmentDirectCashService::refund($request, auth()->user(), $data['reason'], $data['recipient_name'], $data['proof_path']);
                    } else {
                        InstallmentApprovalService::settleRejectedCashReceipt(
                            request: $request,
                            actor: auth()->user(),
                            reason: (string) $data['reason'],
                            recipientName: (string) $data['recipient_name'],
                            proofPath: (string) $data['proof_path'],
                        );
                    }

                    Notification::make()
                        ->title(InstallmentApprovalData::isDirectRequest($request) ? __('direct_cash.refunded') : __('finance.installments.approval.notifications.cash_custody_settled'))
                        ->success()
                        ->send();

                    $this->redirect(FinancialApprovalRequestResource::getUrl('view', ['record' => $request]));
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title(__('financial.approval.notifications.action_failed'))
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });

        $cancelBankAction = Action::make('cancel_rejected_bank_receipt')
            ->label(__('finance.installments.approval.actions.cancel_rejected_bank'))
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(function () use ($request): bool {
                $user = auth()->user();
                $receipt = $this->installmentReceipt;

                return $user !== null
                    && $request->isInstallment()
                    && $receipt !== null
                    && ! $receipt->isCash()
                    && $receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION
                    && InstallmentApprovalScopeService::canSettleRejectedReceipt($user, $request);
            })
            ->form([
                Textarea::make('reason')
                    ->label(__('financial.approval.fields.reason'))
                    ->required()
                    ->rows(3),
            ])
            ->action(function (array $data) use ($request): void {
                try {
                    InstallmentApprovalService::cancelRejectedPendingBankReceipt(
                        request: $request,
                        actor: auth()->user(),
                        reason: (string) $data['reason'],
                    );

                    Notification::make()
                        ->title(__('finance.installments.approval.notifications.bank_receipt_cancelled'))
                        ->success()
                        ->send();

                    $this->redirect(FinancialApprovalRequestResource::getUrl('view', ['record' => $request]));
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title(__('financial.approval.notifications.action_failed'))
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });

        return [
            ...FinancialApprovalRequestsTable::workflowActions(),
            $resubmitAction,
            $settleCashAction,
            $cancelBankAction,
            Action::make('back_to_list')
                ->label(__('financial.approval.actions.back_to_list'))
                ->icon('heroicon-o-arrow-right')
                ->color('gray')
                ->url(FinancialApprovalRequestResource::getUrl('index')),
        ];
    }

    #[Computed]
    public function installmentPayload(): ?InstallmentApprovalData
    {
        $request = $this->getApprovalRecord();
        if (! $request->isInstallment()) {
            return null;
        }

        try {
            return InstallmentApprovalData::fromRequest($request);
        } catch (\Throwable) {
            return null;
        }
    }

    #[Computed]
    public function installmentReceipt(): ?FinancialReceipt
    {
        $request = $this->getApprovalRecord();
        if (! $request->isInstallment()) {
            return null;
        }

        return FinancialReceipt::query()
            ->with(['collector.user', 'handoverItems.handover'])
            ->forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, (int) $request->id)
            ->first();
    }

    /**
     * @return array{remaining: float, reserved: float}|null
     */
    #[Computed]
    public function installmentBalanceSummary(): ?array
    {
        $request = $this->getApprovalRecord();
        if (! $request->isInstallment() || ! $request->installment) {
            return null;
        }

        $reservedHalalas = InstallmentApprovalReservationService::reservedForInstallmentHalalas((int) $request->installment->id);

        return [
            'remaining' => (float) $request->installment->remaining_amount,
            'reserved' => InstallmentApprovalData::fromHalalas($reservedHalalas),
        ];
    }

    #[Computed]
    public function violationPayload(): ?ViolationApprovalData
    {
        $request = $this->getApprovalRecord();
        if (! $request->isViolationTransaction()) {
            return null;
        }

        try {
            return ViolationApprovalData::fromRequest($request);
        } catch (\Throwable) {
            return null;
        }
    }

    #[Computed]
    public function payrollTreasuryPreview(): array
    {
        $user = auth()->user();
        $request = $this->getApprovalRecord()->fresh(['companies']);

        return $user && $request ? PayrollTreasuryPreviewService::forRequest($request, $user) : [];
    }

    #[Computed]
    public function companySummaries(): Collection
    {
        $request = $this->getApprovalRecord();
        if (! $request->isPayroll()) {
            return collect();
        }

        return $request->items()
            ->selectRaw('company_id, COUNT(*) as employees_count, COALESCE(SUM(requested_amount), 0) as total_requested')
            ->with('company:id,trade_name')
            ->where('version', $request->version)
            ->groupBy('company_id')
            ->orderByDesc('total_requested')
            ->get();
    }

    #[Computed]
    public function paginatedItems(): LengthAwarePaginator
    {
        return $this->filteredItemsQuery()
            ->with('company:id,trade_name')
            ->orderBy('id')
            ->paginate($this->perPage);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function payrollDeductionSummaries(): array
    {
        $request = $this->getApprovalRecord();
        if (! $request->isPayroll()) {
            return [];
        }

        return PayrollApprovalDeductionDetailsService::forItems(
            $this->paginatedItems->getCollection(),
            $request,
        );
    }

    /**
     * @return array{entitlements: float, deductions: float, requested: float}
     */
    #[Computed]
    public function payrollOverallBreakdown(): array
    {
        return PayrollApprovalDeductionDetailsService::summarizeTotals($this->getApprovalRecord());
    }

    /**
     * @return array{
     *     employee_name: string,
     *     net_amount: float,
     *     previously_paid: float,
     *     requested_amount: float,
     *     total_deduction: float,
     *     entries: list<array<string, mixed>>,
     * }|null
     */
    #[Computed]
    public function selectedDeductionItemDetails(): ?array
    {
        if (! $this->selectedDeductionItemId) {
            return null;
        }

        $request = $this->getApprovalRecord();
        if (! $request->isPayroll()) {
            return null;
        }

        /** @var FinancialApprovalRequestItem|null $item */
        $item = $request->items()
            ->where('version', $request->version)
            ->whereKey($this->selectedDeductionItemId)
            ->first();

        if (! $item) {
            return null;
        }

        $resolved = PayrollApprovalDeductionDetailsService::forItems(collect([$item]), $request)[(int) $item->id] ?? [
            'total_deduction' => 0.0,
            'count' => 0,
            'entries' => [],
        ];

        return [
            'employee_name' => (string) $item->employee_name_snapshot,
            'net_amount' => round((float) $item->net_amount, 2),
            'previously_paid' => round((float) $item->previously_paid_amount, 2),
            'requested_amount' => round((float) $item->requested_amount, 2),
            'total_deduction' => (float) $resolved['total_deduction'],
            'entries' => $resolved['entries'],
        ];
    }

    /**
     * @return array{count: int, net: float, prev_paid: float, deductions: float, requested: float}
     */
    #[Computed]
    public function filteredTotals(): array
    {
        if (! $this->getApprovalRecord()->isPayroll()) {
            return ['count' => 0, 'net' => 0.0, 'prev_paid' => 0.0, 'deductions' => 0.0, 'requested' => 0.0];
        }

        $row = $this->filteredItemsQuery()
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(net_amount), 0) as net_sum, COALESCE(SUM(previously_paid_amount), 0) as prev_sum, COALESCE(SUM(requested_amount), 0) as req_sum')
            ->first();

        $deductionTotals = PayrollApprovalDeductionDetailsService::summarizeTotals(
            $this->getApprovalRecord(),
            $this->filteredItemsQuery(),
        );

        return [
            'count' => (int) ($row?->cnt ?? 0),
            'net' => (float) ($row?->net_sum ?? 0),
            'prev_paid' => (float) ($row?->prev_sum ?? 0),
            'deductions' => (float) $deductionTotals['deductions'],
            'requested' => (float) ($row?->req_sum ?? 0),
        ];
    }

    /**
     * @return array{count: int, requested: float}
     */
    #[Computed]
    public function overallTotals(): array
    {
        $request = $this->getApprovalRecord();
        if (! $request->isPayroll()) {
            return [
                'count' => 0,
                'requested' => (float) $request->total_amount,
            ];
        }

        $row = $request->items()
            ->where('version', $request->version)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(requested_amount), 0) as req_sum')
            ->first();

        return [
            'count' => (int) ($row?->cnt ?? 0),
            'requested' => (float) ($row?->req_sum ?? 0),
        ];
    }

    protected function filteredItemsQuery(): Builder
    {
        $request = $this->getApprovalRecord();
        $query = $request->items()->getQuery()->where('version', $request->version);

        $term = trim($this->search);
        if ($term !== '') {
            $query->where('employee_name_snapshot', 'like', '%'.$term.'%');
        }

        if ($this->companyFilter !== '') {
            $query->where('company_id', (int) $this->companyFilter);
        }

        return $query;
    }

    public function getApprovalRecord(): FinancialApprovalRequest
    {
        /** @var FinancialApprovalRequest $record */
        $record = $this->record;

        return $record;
    }
}
