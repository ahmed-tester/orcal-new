<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

use App\Models\CashHandover;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\CashHandoverService;
use App\Services\Payroll\PayrollCollectionHandoverService;
use App\Services\Payroll\Sheet\PayrollSheetHandoverService;
use App\Services\Printing\BarcodeService;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait HasSheetHandover
{
    #[Locked]
    public array $sheetHandover = [];

    #[Locked]
    public bool $hasSheetCustody = false;

    private function refreshSheetCustodyAvailability(): void
    {
        $user = auth()->user();
        $this->hasSheetCustody = $user !== null
            && $this->canRequestSheetHandover
            && PayrollSheetHandoverService::hasCustody($this->employeeRows, $this->payrollMonth, $user);
    }

    public function getCanRequestSheetHandoverProperty(): bool
    {
        $user = auth()->user();

        return $this->operationType === 'collection' && $this->pageViewTab === 'sheet' && $user
            && app(CompanyAuthorizationService::class)->canAccessAnyCompanyFor($user, 'request_cash_handover', fresh: true);
    }

    public function openSheetHandover(): void
    {
        if (! $this->canRequestSheetHandover || $this->sheetView() !== $this->loadedSheetView) {
            $this->dismissSheetHandover();
            Notification::make()->title(__('finance.payroll_records.sheet.custody_changed'))->warning()->send();

            return;
        }

        $user = auth()->user();
        $groups = PayrollSheetHandoverService::preview($this->employeeRows, $this->payrollMonth, $user);
        $this->hasSheetCustody = $groups !== [];
        $this->sheetHandover = [
            'key' => CashHandoverService::newRequestKey(),
            'view' => $this->sheetView(),
            'user' => (int) $user->id,
            'groups' => $groups,
            'deliverers' => collect($groups)->contains(fn ($group) => $group['manager'] && $group['available'] > 0)
                ? PayrollCollectionHandoverService::eligibleDelivererOptions($user) : [],
        ];
        $this->dispatch('open-modal', id: 'sheet-handover');
    }

    public function submitSheetHandover(string $key, string $group, array $amounts, ?int $deliverer = null): void
    {
        $preview = $this->sheetHandover;
        if (! $this->canRequestSheetHandover || ($preview['key'] ?? null) !== $key
            || $preview['view'] !== $this->sheetView() || ! isset($preview['groups'][$group])) {
            $this->dismissSheetHandover();
            Notification::make()->title(__('finance.payroll_records.sheet.custody_changed'))->warning()->send();

            return;
        }

        try {
            $handover = PayrollSheetHandoverService::submit($preview, $group, $amounts, $deliverer, auth()->user());
        } catch (AuthorizationException|ValidationException $error) {
            $message = $error instanceof ValidationException
                ? $error->validator->errors()->first() : __('financial.errors.unauthorized_action');
            Notification::make()->title($message)->danger()->send();
            $this->openSheetHandover();

            return;
        }

        $this->sheetHandover = ['handover_id' => (int) $handover->id];
        $this->refreshSheetCustodyAvailability();
        if ($handover->isSubmitted()) {
            Notification::make()->title(__('financial.notifications.handover_requested', ['number' => $handover->handover_number]))
                ->success()->send();
        } else {
            Notification::make()->title(__('finance.payroll_records.sheet.custody_status_'.$handover->status->value, [
                'number' => $handover->handover_number,
            ]))->info()->send();
        }
    }

    public function showSheetHandoverQr(int $handoverId): void
    {
        if (! $this->canRequestSheetHandover || ! isset($this->sheetHandover['groups'])) {
            return;
        }

        $allowed = collect($this->sheetHandover['groups'])
            ->flatMap(fn (array $group): array => $group['pending_handovers'] ?? [])
            ->contains(fn (array $item): bool => (int) $item['id'] === $handoverId);

        if (! $allowed) {
            return;
        }

        $this->sheetHandover['handover_id'] = $handoverId;
    }

    public function backToSheetHandoverList(): void
    {
        unset($this->sheetHandover['handover_id']);
    }

    public function getSheetHandoverCardProperty(): ?array
    {
        $id = $this->sheetHandover['handover_id'] ?? null;
        if (! $id || ! $this->canRequestSheetHandover) {
            return null;
        }

        $user = auth()->user();
        $handover = CashHandover::find($id);
        if (! $handover || ! $user || ! app(CompanyAuthorizationService::class)->can($user, 'view_any_payroll_record', $handover, fresh: true)) {
            return null;
        }

        if (! $handover->isSubmitted()) {
            return [
                'status' => $handover->status->value,
                'handover' => $handover,
                'qrSvg' => null,
                'signatureCode' => null,
            ];
        }

        return [
            'status' => 'submitted',
            'handover' => $handover,
            'qrSvg' => BarcodeService::generateQrSvg('HANDOVER:'.$handover->handover_number),
            'signatureCode' => CashHandoverService::signatureCodeForDelivery($handover),
        ];
    }

    public function dismissSheetHandover(): void
    {
        $this->sheetHandover = [];
        $this->dispatch('close-modal', id: 'sheet-handover');
    }
}
