<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Models\Invoice;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\InvoiceFinancialService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class CreateInvoice extends CreateRecord
{
    protected static string $resource = InvoiceResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user() ?? throw new AuthorizationException;

        $companyId = is_numeric($data['company_id'] ?? null) ? (int) $data['company_id'] : null;
        $branchId = is_numeric($data['branch_id'] ?? null) ? (int) $data['branch_id'] : null;
        $employeeId = is_numeric($data['employee_id'] ?? null) ? (int) $data['employee_id'] : null;

        $probe = new Invoice;
        $probe->company_id = $companyId;
        $probe->branch_id = $branchId;

        app(CompanyAuthorizationService::class)->authorize(
            $user,
            'create_invoice',
            $probe,
            delegatedByPolicy: true,
        );

        InvoiceForm::assertEmployeeBelongsToScope($employeeId, $companyId, $branchId, $user);

        return $data;
    }

    protected function afterCreate(): void
    {
        try {
            DB::transaction(function (): void {
                /** @var Invoice $record */
                $record = $this->getRecord();

                InvoiceFinancialService::recalculateTotals($record);
                InvoiceFinancialService::activate($record->refresh(), auth()->user());
                InvoiceFinancialService::recordCreationReceipt($record->refresh(), $this->data ?? [], auth()->user());
            });
        } catch (ValidationException $e) {
            Log::warning('Invoice creation receipt validation failed', [
                'user_id' => auth()->id(),
                'company_id' => $this->data['company_id'] ?? null,
                'branch_id' => $this->data['branch_id'] ?? null,
                'errors' => $e->errors(),
            ]);

            $firstError = collect($e->errors())->flatten()->first() ?? __('financial.errors.collector_required');

            Notification::make()
                ->danger()
                ->title($firstError)
                ->send();

            throw $e;
        } catch (Throwable $e) {
            Log::error('Invoice creation failed in afterCreate', [
                'user_id' => auth()->id(),
                'company_id' => $this->data['company_id'] ?? null,
                'branch_id' => $this->data['branch_id'] ?? null,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            Notification::make()
                ->danger()
                ->title($e->getMessage())
                ->send();

            throw $e;
        }
    }
}
