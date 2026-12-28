<?php

namespace App\Filament\Resources\FinancialApprovalRequests\Pages;

use App\Enums\FinancialReceiptStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Resources\FinancialApprovalRequests\FinancialApprovalRequestResource;
use App\Filament\Resources\FinancialApprovalRequests\Tables\FinancialApprovalRequestsTable;
use App\Models\FinancialReceipt;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Services\Financial\Approvals\ApprovalWorkflowService;
use App\Services\Installments\InstallmentApprovalData;
use App\Services\Installments\InstallmentApprovalReservationService;
use App\Services\Installments\InstallmentApprovalScopeService;
use App\Services\Installments\InstallmentApprovalService;
use App\Services\Installments\InstallmentDirectCashService;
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
use Livewire\WithPagination;

class ViewFinancialApprovalRequest extends ViewRecord
{
    use WithPagination;

    protected static string $resource = FinancialApprovalRequestResource::class;

    protected string $view = 'filament.financial-approvals.view-request';

    public string $search = '';

    public string $companyFilter = '';

    public int $perPage = 25;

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
     * @return array{count: int, net: float, prev_paid: float, requested: float}
     */
    #[Computed]
    public function filteredTotals(): array
    {
        if (! $this->getApprovalRecord()->isPayroll()) {
            return ['count' => 0, 'net' => 0.0, 'prev_paid' => 0.0, 'requested' => 0.0];
        }

        $row = $this->filteredItemsQuery()
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(net_amount), 0) as net_sum, COALESCE(SUM(previously_paid_amount), 0) as prev_sum, COALESCE(SUM(requested_amount), 0) as req_sum')
            ->first();

        return [
            'count' => (int) ($row?->cnt ?? 0),
            'net' => (float) ($row?->net_sum ?? 0),
            'prev_paid' => (float) ($row?->prev_sum ?? 0),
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
