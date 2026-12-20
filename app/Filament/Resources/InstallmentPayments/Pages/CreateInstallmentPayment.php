<?php

namespace App\Filament\Resources\InstallmentPayments\Pages;

use App\Filament\Resources\FinancialApprovalRequests\FinancialApprovalRequestResource;
use App\Filament\Resources\InstallmentPayments\InstallmentPaymentResource;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Services\Installments\InstallmentApprovalData;
use App\Services\Installments\InstallmentApprovalScopeService;
use App\Services\Installments\InstallmentApprovalService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

class CreateInstallmentPayment extends CreateRecord
{
    protected static string $resource = InstallmentPaymentResource::class;

    #[Locked]
    public bool $legacyCash = false;

    #[Locked]
    public ?int $resubmitFromRequestId = null;

    public string $submissionAttemptKey = '';

    public function mount(): void
    {
        parent::mount();

        $this->submissionAttemptKey = (string) Str::uuid();

        if (request()->has('resubmit_request_id')) {
            $this->prefillFromReturnedRequest(request()->query('resubmit_request_id'));
        }
    }

    protected function prefillFromReturnedRequest(mixed $rawRequestId): void
    {
        $reqId = filter_var($rawRequestId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($reqId === false || ! auth()->user()) {
            return;
        }

        $parent = FinancialApprovalRequest::query()->find($reqId);
        if (! $parent || ! $parent->isInstallment() || ! InstallmentApprovalScopeService::canViewRequest(auth()->user(), $parent)) {
            return;
        }

        try {
            $payload = InstallmentApprovalData::fromRequest($parent);
            if (! $payload->isRepayment()) {
                return;
            }

            $this->resubmitFromRequestId = (int) $parent->id;
            $this->legacyCash = $payload->isCash() && ! $payload->isDirectCash();
            $this->form->fill(array_merge($this->data ?? [], [
                'payment_type' => $payload->details['payment_type'] ?? 'installment',
                'beneficiary_type' => $payload->beneficiaryType,
                'company_id' => $payload->companyId,
                'employee_id' => $payload->employeeId,
                'installment_id' => $payload->installmentId,
                'installment_schedule_id' => $payload->installmentScheduleId,
                'payment_date' => $payload->transactionDate,
                'amount' => $payload->amountDecimal(),
                'payment_source' => $payload->paymentMethod,
                'payer_name' => $payload->details['payer_name'] ?? null,
                'destination_type' => $payload->details['destination_type'] ?? null,
                'destination_reference' => $payload->details['destination_reference'] ?? null,
                'reference_number' => $payload->details['reference_number'] ?? null,
                'proof_path' => $payload->details['proof_path'] ?? null,
                'description' => $payload->description,
            ]));
        } catch (\Throwable) {
            $this->resubmitFromRequestId = null;
        }
    }

    protected function getFormActions(): array
    {
        return [
            $this->getCreateFormAction()
                ->label(__('finance.installments.approval.actions.submit_repayment')),
            $this->getCancelFormAction(),
        ];
    }

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->hidden();
    }

    public function create(bool $another = false): void
    {
        $this->authorizeAccess();

        $data = $this->form->getState();
        $user = auth()->user();

        if (! $user) {
            abort(403);
        }

        try {
            $request = InstallmentApprovalService::submitRepayment(
                input: $data,
                submitter: $user,
                notes: $data['description'] ?? null,
                attemptKey: $this->submissionAttemptKey ?: null,
                parentRequestId: $this->resubmitFromRequestId,
            );

            Notification::make()
                ->title(__('finance.installments.approval.notifications.submitted_toast', [
                    'number' => $request->request_number,
                ]))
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
    }
}
