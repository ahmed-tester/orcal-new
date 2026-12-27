<?php

namespace App\Filament\Resources\FinancialApprovalRequests\Tables;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Resources\FinancialApprovalRequests\FinancialApprovalRequestResource;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Services\Financial\Approvals\ApprovalHandlerRegistry;
use App\Services\Financial\Approvals\ApprovalWorkflowService;
use App\Services\Installments\InstallmentApprovalData;
use App\Services\Payroll\PayrollTreasuryPreviewService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;

class FinancialApprovalRequestsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns(static::columns())
            ->filters([
                Filter::make('unposted_cash')
                    ->label(__('direct_cash.outstanding'))
                    ->query(fn ($query) => $query->where('source_type', FinancialApprovalRequest::SOURCE_INSTALLMENT)
                        ->where('metadata->direct_cash->state', 'held')),
                SelectFilter::make('source_type')
                    ->label(__('financial.approval.columns.source_type'))
                    ->options(fn (): array => ApprovalHandlerRegistry::sourceOptions()),
                SelectFilter::make('status')
                    ->label(__('financial.approval.columns.status'))
                    ->options(FinancialApprovalStatus::class),
            ])
            ->recordUrl(fn (FinancialApprovalRequest $record): ?string => auth()->user() !== null
                && ApprovalWorkflowService::canViewRequest(auth()->user(), $record)
                ? FinancialApprovalRequestResource::getUrl('view', ['record' => $record])
                : null)
            ->recordActions([
                static::viewDetailsAction(),
                ...static::workflowActions(),
            ])
            ->defaultSort('id', 'desc');
    }

    /**
     * Shared workflow actions for both the requests table and the dedicated view page.
     *
     * @return array<int, Action>
     */
    public static function workflowActions(): array
    {
        return [
            static::approveTreasuryAction(),
            static::approveManagerAction(),
            static::rerouteAction(),
            static::decisionReasonAction(
                name: 'return_request',
                labelKey: 'financial.approval.actions.return',
                icon: 'heroicon-o-arrow-uturn-left',
                color: 'gray',
                handler: fn (FinancialApprovalRequest $record, string $reason) => ApprovalWorkflowService::returnRequest($record, auth()->user(), $reason, (int) $record->version),
                successKey: 'financial.approval.notifications.returned',
                notificationColor: 'warning',
            ),
            static::decisionReasonAction(
                name: 'reject_request',
                labelKey: 'financial.approval.actions.reject',
                icon: 'heroicon-o-x-circle',
                color: 'danger',
                handler: fn (FinancialApprovalRequest $record, string $reason) => ApprovalWorkflowService::rejectRequest($record, auth()->user(), $reason, (int) $record->version),
                successKey: 'financial.approval.notifications.rejected',
                notificationColor: 'danger',
            ),
        ];
    }

    /**
     * @return array<int, TextColumn>
     */
    protected static function columns(): array
    {
        return [
            TextColumn::make('request_number')
                ->label(__('financial.approval.columns.request_number'))
                ->searchable()
                ->sortable()
                ->badge()
                ->color('primary'),

            TextColumn::make('source_type')
                ->label(__('financial.approval.columns.source_type'))
                ->badge()
                ->formatStateUsing(fn (FinancialApprovalRequest $record): string => ApprovalWorkflowService::sourceLabel($record))
                ->color(fn (FinancialApprovalRequest $record): string => ApprovalWorkflowService::sourceColor($record)),

            TextColumn::make('payroll_month')
                ->label(__('financial.approval.columns.payroll_month'))
                ->formatStateUsing(fn (FinancialApprovalRequest $record): string => $record->isPayroll() ? ($record->payroll_month ?? '-') : '-')
                ->placeholder('-')
                ->sortable(),

            TextColumn::make('companies.trade_name')
                ->label(__('financial.approval.columns.companies'))
                ->badge()
                ->separator('، '),

            TextColumn::make('employees_count')
                ->label(__('financial.approval.columns.employees_count'))
                ->formatStateUsing(fn (FinancialApprovalRequest $record): string => $record->isPayroll() ? (string) $record->employees_count : '-')
                ->sortable(),

            TextColumn::make('total_amount')
                ->label(__('financial.approval.columns.total_amount'))
                ->numeric(decimalPlaces: 2)
                ->suffix(' '.__('services_tracking.currency_sar'))
                ->sortable(),

            TextColumn::make('submitter.name')
                ->label(__('financial.approval.columns.submitter'))
                ->searchable(),

            TextColumn::make('treasuryReviewer.name')
                ->label(__('financial.approval.columns.first_stage_reviewer'))
                ->placeholder('-'),

            TextColumn::make('managerUser.name')
                ->label(__('financial.approval.columns.manager'))
                ->placeholder('-'),

            TextColumn::make('status')
                ->label(__('financial.approval.columns.status'))
                ->formatStateUsing(fn (FinancialApprovalRequest $record): string => ApprovalWorkflowService::statusLabel($record))
                ->badge(),

            TextColumn::make('submitted_at')
                ->label(__('financial.approval.columns.submitted_at'))
                ->dateTime('Y-m-d H:i')
                ->sortable(),
        ];
    }

    protected static function viewDetailsAction(): Action
    {
        return Action::make('view_details')
            ->label(__('financial.approval.actions.view_details'))
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->visible(fn (FinancialApprovalRequest $record): bool => auth()->user() !== null
                && ApprovalWorkflowService::canViewRequest(auth()->user(), $record))
            ->url(fn (FinancialApprovalRequest $record): string => FinancialApprovalRequestResource::getUrl('view', ['record' => $record]));
    }

    protected static function payrollTreasuryModal(FinancialApprovalRequest $record): ?View
    {
        $user = auth()->user();
        if (! $record->isPayroll() || ! $user) {
            return null;
        }

        $current = $record->fresh(['companies']);
        if (! $current || ! ApprovalWorkflowService::canViewRequest($user, $current)) {
            return null;
        }

        $rows = PayrollTreasuryPreviewService::forRequest($current, $user);

        return $rows === [] ? null : view('filament.financial-approvals.partials.payroll-treasury-preview', ['rows' => $rows]);
    }

    protected static function approveTreasuryAction(): Action
    {
        return Action::make('approve_treasury')
            ->label(fn (FinancialApprovalRequest $record): string => InstallmentApprovalData::isDirectRequest($record)
                ? __('direct_cash.review')
                : (ApprovalHandlerRegistry::has((string) $record->source_type)
                ? ApprovalHandlerRegistry::for($record->source_type)->firstStageActionLabel()
                : __('financial.approval.actions.approve_treasury')))
            ->icon('heroicon-o-check-circle')
            ->color('warning')
            ->requiresConfirmation()
            ->modalWidth(fn (FinancialApprovalRequest $record): string => $record->isPayroll() ? '7xl' : 'md')
            ->modalContent(fn (FinancialApprovalRequest $record): ?View => static::payrollTreasuryModal($record))
            ->visible(fn (FinancialApprovalRequest $record): bool => auth()->user() !== null
                && ApprovalWorkflowService::canReviewFirstStage(auth()->user(), $record))
            ->form([
                Checkbox::make('cash_received')
                    ->visible(fn (FinancialApprovalRequest $record): bool => InstallmentApprovalData::isDirectRequest($record))
                    ->label(fn (FinancialApprovalRequest $record): string => __('direct_cash.'.(isset($record->metadata['direct_cash']) ? 'verify' : 'acknowledge'), [
                        'amount' => number_format((float) $record->total_amount, 2),
                        'company' => $record->companies->first()?->trade_name,
                        'contract' => $record->metadata['installment']['details']['installment_number'] ?? '',
                        'payer' => $record->metadata['installment']['details']['payer_name'] ?? '',
                    ]))
                    ->accepted(),
                Textarea::make('notes')
                    ->label(__('financial.approval.fields.notes'))
                    ->rows(2),
            ])
            ->action(function (FinancialApprovalRequest $record, array $data): void {
                try {
                    ApprovalWorkflowService::approveFirstStage($record, auth()->user(), $data['notes'] ?? null, (int) $record->version, (bool) ($data['cash_received'] ?? false));
                    if (InstallmentApprovalData::isDirectRequest($record)) {
                        $record->refresh();
                    }

                    Notification::make()
                        ->title($record->isViolationTransaction()
                            ? __('violations.transactions.approval.notifications.reviewed')
                            : __('financial.approval.notifications.treasury_approved'))
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title(__('financial.approval.notifications.action_failed'))
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    protected static function approveManagerAction(): Action
    {
        return Action::make('approve_manager')
            ->label(__('financial.approval.actions.approve_manager'))
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->requiresConfirmation()
            ->modalWidth(fn (FinancialApprovalRequest $record): string => $record->isPayroll() ? '7xl' : 'md')
            ->modalContent(fn (FinancialApprovalRequest $record): ?View => static::payrollTreasuryModal($record))
            ->modalDescription(fn (FinancialApprovalRequest $record): string => InstallmentApprovalData::isDirectRequest($record)
                ? __('direct_cash.manager')
                : (ApprovalHandlerRegistry::has((string) $record->source_type)
                ? ApprovalHandlerRegistry::for($record->source_type)->approveManagerDescription()
                : __('financial.approval.modals.approve_manager_desc')))
            ->visible(fn (FinancialApprovalRequest $record): bool => auth()->user() !== null
                && ApprovalWorkflowService::canApproveManager(auth()->user(), $record))
            ->form([
                Textarea::make('notes')
                    ->label(__('financial.approval.fields.notes'))
                    ->rows(2),
            ])
            ->action(function (FinancialApprovalRequest $record, array $data): void {
                try {
                    ApprovalWorkflowService::approveManager($record, auth()->user(), $data['notes'] ?? null, (int) $record->version);
                    if (InstallmentApprovalData::isDirectRequest($record)) {
                        $record->refresh();
                        Notification::make()->title(__('direct_cash.paid'))->success()->send();

                        return;
                    }

                    Notification::make()
                        ->title($record->isViolationTransaction()
                            ? __('violations.transactions.approval.notifications.manager_approved')
                            : __('financial.approval.notifications.manager_approved'))
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title(__('financial.approval.notifications.execution_failed'))
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    protected static function rerouteAction(): Action
    {
        return Action::make('reroute_request')
            ->label(__('financial.approval.actions.reroute'))
            ->icon('heroicon-o-arrow-path-rounded-square')
            ->color('info')
            ->modalWidth('md')
            ->modalDescription(fn (FinancialApprovalRequest $record): string => ApprovalHandlerRegistry::has((string) $record->source_type)
                ? ApprovalHandlerRegistry::for($record->source_type)->rerouteDescription()
                : __('financial.approval.modals.reroute_desc'))
            ->hidden()
            ->form([
                Textarea::make('reason')
                    ->label(__('financial.approval.fields.reason'))
                    ->required()
                    ->rows(3),
            ])
            ->action(function (FinancialApprovalRequest $record, array $data): void {
                try {
                    ApprovalWorkflowService::reroute($record, auth()->user(), (string) $data['reason'], (int) $record->version);

                    Notification::make()
                        ->title(__('financial.approval.notifications.rerouted'))
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title(__('financial.approval.notifications.action_failed'))
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    protected static function decisionReasonAction(
        string $name,
        string $labelKey,
        string $icon,
        string $color,
        callable $handler,
        string $successKey,
        string $notificationColor,
    ): Action {
        return Action::make($name)
            ->label(__($labelKey))
            ->icon($icon)
            ->color($color)
            ->modalWidth('md')
            ->visible(fn (FinancialApprovalRequest $record): bool => static::canDecide($record))
            ->form([
                Textarea::make('reason')
                    ->label(__('financial.approval.fields.reason'))
                    ->required()
                    ->rows(3),
            ])
            ->action(function (FinancialApprovalRequest $record, array $data) use ($handler, $successKey, $notificationColor): void {
                try {
                    $handler($record, (string) $data['reason']);
                    if (InstallmentApprovalData::isDirectRequest($record)) {
                        $record->refresh();
                    }

                    Notification::make()
                        ->title(__($successKey))
                        ->{$notificationColor}()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title(__('financial.approval.notifications.action_failed'))
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    protected static function canDecide(FinancialApprovalRequest $record): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        return ApprovalWorkflowService::canDecide($user, $record);
    }
}
