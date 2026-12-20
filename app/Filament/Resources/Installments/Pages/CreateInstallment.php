<?php

namespace App\Filament\Resources\Installments\Pages;

use App\Filament\Resources\FinancialApprovalRequests\FinancialApprovalRequestResource;
use App\Filament\Resources\Installments\InstallmentResource;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Services\Installments\InstallmentApprovalData;
use App\Services\Installments\InstallmentApprovalScopeService;
use App\Services\Installments\InstallmentApprovalService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateInstallment extends CreateRecord
{
    protected static string $resource = InstallmentResource::class;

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
            if (! $payload->isAdvanceDisbursement()) {
                return;
            }

            $external = is_array($payload->details['external'] ?? null) ? $payload->details['external'] : [];
            $this->resubmitFromRequestId = (int) $parent->id;
            $this->form->fill(array_merge($this->data ?? [], [
                'entry_mode' => 'new_advance_disbursement',
                'transaction_type' => 'advance',
                'beneficiary_type' => $payload->beneficiaryType,
                'company_id' => $payload->companyId,
                'employee_id' => $payload->employeeId,
                'external_name' => $external['external_name'] ?? null,
                'external_national_id' => $external['external_national_id'] ?? null,
                'external_phone' => $external['external_phone'] ?? null,
                'external_email' => $external['external_email'] ?? null,
                'external_address' => $external['external_address'] ?? null,
                'installment_type_id' => $payload->details['installment_type_id'] ?? null,
                'guarantor_id' => $payload->details['guarantor_id'] ?? null,
                'total_amount' => $payload->amountDecimal(),
                'down_payment' => 0,
                'months_count' => $payload->details['months_count'] ?? 1,
                'installment_date' => $payload->transactionDate,
                'start_due_date' => $payload->details['start_due_date'] ?? $payload->transactionDate,
                'final_due_date' => $payload->details['final_due_date'] ?? null,
                'notify_employee_id' => $payload->details['notify_employee_id'] ?? null,
                'notification_notes' => $payload->details['notification_notes'] ?? null,
                'payment_method' => $payload->paymentMethod,
                'reference_number' => $payload->details['reference_number'] ?? null,
                'destination_reference' => $payload->details['destination_reference'] ?? null,
                'proof_path' => $payload->details['proof_path'] ?? null,
                'description' => $payload->description,
            ]));
        } catch (\Throwable) {
            $this->resubmitFromRequestId = null;
        }
    }

    public function create(bool $another = false): void
    {
        $this->authorizeAccess();

        $data = $this->form->getState();
        $entryMode = (string) ($data['entry_mode'] ?? 'prior_obligation');

        if ($this->resubmitFromRequestId !== null || $entryMode === 'new_advance_disbursement') {
            $user = auth()->user();
            if (! $user) {
                abort(403);
            }

            try {
                $request = InstallmentApprovalService::submitAdvanceDisbursement(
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

            return;
        }

        parent::create($another);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $priorReason = trim((string) ($data['prior_reason'] ?? ''));
        $priorReference = trim((string) ($data['prior_reference'] ?? ''));

        unset($data['entry_mode'], $data['payment_method'], $data['reference_number'], $data['destination_reference'], $data['proof_path'], $data['prior_reason'], $data['prior_reference']);

        $data['paid_amount'] = 0;
        $meta = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $meta['origin'] = 'prior_obligation';
        $meta['prior_registration'] = [
            'reason' => $priorReason !== '' ? $priorReason : null,
            'reference' => $priorReference !== '' ? $priorReference : null,
            'recorded_by_user_id' => auth()->id(),
            'recorded_at' => now()->toDateTimeString(),
        ];
        $data['metadata'] = $meta;

        return $data;
    }
}
