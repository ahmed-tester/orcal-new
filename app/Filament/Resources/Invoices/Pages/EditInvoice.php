<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Filament\Components\InvoiceFinancialActions;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Models\Invoice;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\InvoiceFinancialService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\Access\AuthorizationException;

class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->authorizeSavePayload($data);

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->authorizeSavePayload($this->data ?? []);
        InvoiceFinancialService::assertEditable($this->record, $this->data ?? []);
    }

    /**
     * Authorize the current record update, any destination company/branch change,
     * and the selected employee scope BEFORE relationships (items) are saved.
     *
     * @param  array<string, mixed>  $data
     */
    protected function authorizeSavePayload(array $data): void
    {
        $user = auth()->user() ?? throw new AuthorizationException;
        $auth = app(CompanyAuthorizationService::class);
        $auth->authorize($user, 'update_invoice', $this->record, delegatedByPolicy: true);

        $freshRecord = $this->record->fresh() ?? $this->record;
        $currentCompanyId = is_numeric($freshRecord->company_id) ? (int) $freshRecord->company_id : null;
        $currentBranchId = is_numeric($freshRecord->branch_id) ? (int) $freshRecord->branch_id : null;

        $targetCompanyId = is_numeric($data['company_id'] ?? null) ? (int) $data['company_id'] : $currentCompanyId;
        $targetBranchId = array_key_exists('branch_id', $data)
            ? (is_numeric($data['branch_id']) ? (int) $data['branch_id'] : null)
            : $currentBranchId;

        if ($targetCompanyId !== $currentCompanyId || $targetBranchId !== $currentBranchId) {
            $targetProbe = new Invoice;
            $targetProbe->company_id = $targetCompanyId;
            $targetProbe->branch_id = $targetBranchId;

            $auth->authorize($user, 'update_invoice', $targetProbe, delegatedByPolicy: true);
        }

        $targetEmployeeId = array_key_exists('employee_id', $data)
            ? (is_numeric($data['employee_id']) ? (int) $data['employee_id'] : null)
            : (is_numeric($freshRecord->employee_id) ? (int) $freshRecord->employee_id : null);

        InvoiceForm::assertEmployeeBelongsToScope($targetEmployeeId, $targetCompanyId, $targetBranchId, $user);
    }

    protected function afterSave(): void
    {
        InvoiceFinancialService::recalculateTotals($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            InvoiceFinancialActions::recordReceipt(),
            InvoiceFinancialActions::confirmReceipt(),
            InvoiceFinancialActions::requestHandover(),
            InvoiceFinancialActions::handoverQr(),
            InvoiceFinancialActions::reverseReceipt(),
            InvoiceFinancialActions::financialSummary(),
            Action::make('print')
                ->label(__('invoices.actions.print'))
                ->icon('heroicon-o-printer')
                ->color('info')
                ->url(fn () => route('invoices.print', $this->record))
                ->openUrlInNewTab(),
            DeleteAction::make()
                ->before(fn () => InvoiceFinancialService::assertDeletable($this->record)),
        ];
    }
}
