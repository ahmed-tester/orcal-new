<?php

namespace App\Filament\Resources\ViolationTransactions\Pages;

use App\Enums\ViolationTransactionType;
use App\Filament\Resources\FinancialApprovalRequests\FinancialApprovalRequestResource;
use App\Filament\Resources\ViolationTransactions\ViolationTransactionResource;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Services\Violations\ViolationApprovalData;
use App\Services\Violations\ViolationApprovalScopeService;
use App\Services\Violations\ViolationApprovalService;
use App\Services\Violations\ViolationSummaryService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateViolationTransaction extends CreateRecord
{
    protected static string $resource = ViolationTransactionResource::class;

    public ?int $resubmitFromRequestId = null;

    public string $submissionAttemptKey = '';

    public function mount(): void
    {
        parent::mount();

        $this->submissionAttemptKey = (string) Str::uuid();

        if (request()->has('resubmit_request_id')) {
            $this->prefillFromReturnedRequest(request()->query('resubmit_request_id'));
        } elseif (request()->has('violation_id')) {
            $this->prefillFromViolation(request()->query('violation_id'));
        }
    }

    protected function prefillFromReturnedRequest(mixed $rawRequestId): void
    {
        $reqId = filter_var($rawRequestId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($reqId === false || ! auth()->user()) {
            return;
        }

        $parent = FinancialApprovalRequest::query()->find($reqId);
        if (! $parent || ! $parent->isViolationTransaction() || ! ViolationApprovalScopeService::canViewRequest(auth()->user(), $parent)) {
            return;
        }

        try {
            $payload = ViolationApprovalData::fromRequest($parent);
            $this->resubmitFromRequestId = (int) $parent->id;
            $this->form->fill(array_merge($this->data ?? [], [
                'company_id' => $payload->companyId,
                'transaction_date' => $payload->transactionDate,
                'transaction_type' => $payload->transactionType->value,
                'link_type' => $payload->linkType,
                'violation_id' => $payload->violationId,
                'metadata' => [
                    'selected_violation_ids' => $payload->linkType === 'multiple' ? $payload->violationIds() : [],
                ],
                'amount' => $payload->amountDecimal(),
                'description' => $payload->description,
                'receipt_evidence' => $payload->receiptEvidence ?? [],
            ]));
        } catch (\Throwable) {
            $this->resubmitFromRequestId = null;
        }
    }

    protected function prefillFromViolation(mixed $rawViolationId): void
    {
        $id = filter_var($rawViolationId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return;
        }

        $violation = ViolationSummaryService::violations()->where('remaining_amount', '>', 0)->find($id);
        if (! $violation) {
            return;
        }

        $this->form->fill(array_merge($this->data ?? [], [
            'violation_id' => $violation->id,
            'company_id' => $violation->company_id,
            'transaction_type' => ViolationTransactionType::OUTGOING->value,
            'amount' => $violation->remaining_amount,
        ]));
    }

    public function getTitle(): string
    {
        return __('violations.transactions.approval.submit_page_title');
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->label(__('violations.transactions.approval.submit_button'));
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
            $request = ViolationApprovalService::submit(
                input: $data,
                submitter: $user,
                notes: $data['description'] ?? null,
                attemptKey: $this->submissionAttemptKey ?: null,
                parentRequestId: $this->resubmitFromRequestId,
            );

            Notification::make()
                ->title(__('violations.transactions.approval.submitted_notification', [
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
