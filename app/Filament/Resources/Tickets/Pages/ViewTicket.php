<?php

namespace App\Filament\Resources\Tickets\Pages;

use App\Enums\TicketStatus;
use App\Filament\Resources\Tickets\TicketResource;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\Notifications\TicketNotificationService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;

class ViewTicket extends ViewRecord implements HasForms
{
    use InteractsWithForms;

    protected static string $resource = TicketResource::class;

    protected string $view = 'filament.resources.tickets.pages.view-ticket';

    public ?string $replyMessage = '';

    public array $replyAttachments = [];

    public bool $isInternalNote = false;

    public ?string $newStatus = null;

    protected function canManageCurrentTicket(bool $fresh = false): bool
    {
        return $this->record instanceof Ticket && $this->record->canBeManagedBy(auth()->user(), $fresh);
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->newStatus = $this->canManageCurrentTicket()
            ? TicketStatus::WAITING_USER_REPLY->value
            : TicketStatus::IN_PROGRESS->value;
    }

    protected function getHeaderActions(): array
    {
        return [
            /*
            Action::make('assign_to_me')
                ->label(__('tickets.actions.assign_to_me'))
                ->icon('heroicon-m-user-plus')
                ->color('success')
                ->visible(fn () => $isManager && $this->record->assigned_to !== auth()->id() && $this->record->status !== TicketStatus::CLOSED)
                ->requiresConfirmation()
                ->action(function () {
                    $currentUser = auth()->user();
                    $this->record->update([
                        'assigned_to' => $currentUser->id,
                        'status' => $this->record->status === TicketStatus::OPEN ? TicketStatus::IN_PROGRESS : $this->record->status,
                    ]);

                    TicketNotificationService::notifyTicketAssigned($this->record, $currentUser);

                    Notification::make()
                        ->title(__('tickets.notifications.ticket_assigned_success'))
                        ->success()
                        ->send();
                }),
            */

            Action::make('resolve_ticket')
                ->label(__('tickets.actions.resolve_ticket'))
                ->icon('heroicon-m-check-badge')
                ->color('success')
                ->visible(fn () => $this->canManageCurrentTicket() && $this->record->status !== TicketStatus::RESOLVED && $this->record->status !== TicketStatus::CLOSED)
                ->requiresConfirmation()
                ->action(function () {
                    if (! $this->canManageCurrentTicket(fresh: true)) {
                        throw new AuthorizationException(__('financial.errors.unauthorized_action'));
                    }

                    $this->record->update([
                        'status' => TicketStatus::RESOLVED,
                        'resolved_at' => now(),
                    ]);

                    TicketNotificationService::notifyStatusChanged($this->record, TicketStatus::RESOLVED);

                    Notification::make()
                        ->title(__('tickets.notifications.status_updated_success'))
                        ->success()
                        ->send();
                }),

            Action::make('close_ticket')
                ->label(__('tickets.actions.close_ticket'))
                ->icon('heroicon-m-lock-closed')
                ->color('gray')
                ->visible(fn () => ($this->canManageCurrentTicket() || (int) $this->record->user_id === (int) auth()->id()) && $this->record->status !== TicketStatus::CLOSED)
                ->requiresConfirmation()
                ->action(function () {
                    if (! $this->canManageCurrentTicket(fresh: true) && (int) $this->record->user_id !== (int) auth()->id()) {
                        throw new AuthorizationException(__('financial.errors.unauthorized_action'));
                    }

                    $this->record->update([
                        'status' => TicketStatus::CLOSED,
                        'closed_at' => now(),
                    ]);

                    TicketNotificationService::notifyStatusChanged($this->record, TicketStatus::CLOSED);

                    Notification::make()
                        ->title(__('tickets.notifications.status_updated_success'))
                        ->success()
                        ->send();
                }),

            Action::make('reopen_ticket')
                ->label(__('tickets.actions.reopen_ticket'))
                ->icon('heroicon-m-arrow-path')
                ->color('warning')
                ->visible(fn () => $this->record->status === TicketStatus::CLOSED || $this->record->status === TicketStatus::RESOLVED)
                ->requiresConfirmation()
                ->action(function () {
                    if (! $this->canManageCurrentTicket(fresh: true) && (int) $this->record->user_id !== (int) auth()->id()) {
                        throw new AuthorizationException(__('financial.errors.unauthorized_action'));
                    }

                    $this->record->update([
                        'status' => TicketStatus::OPEN,
                        'closed_at' => null,
                        'resolved_at' => null,
                    ]);

                    TicketNotificationService::notifyStatusChanged($this->record, TicketStatus::OPEN);

                    Notification::make()
                        ->title(__('tickets.notifications.status_updated_success'))
                        ->success()
                        ->send();
                }),

            EditAction::make()
                ->visible(fn () => $this->canManageCurrentTicket()),
        ];
    }

    public function postReply(): void
    {
        $this->validate([
            'replyMessage' => ['required', 'string', 'min:2'],
        ]);

        $user = auth()->user() ?? throw new AuthorizationException;
        $isManager = $this->canManageCurrentTicket(fresh: true);

        if (! $isManager && (int) $this->record->user_id !== (int) $user->id) {
            throw new AuthorizationException(__('financial.errors.unauthorized_action'));
        }

        $message = TicketMessage::create([
            'ticket_id' => $this->record->id,
            'user_id' => $user->id,
            'message' => $this->replyMessage,
            'attachments' => $this->replyAttachments ?: null,
            'is_internal_note' => $isManager && $this->isInternalNote,
        ]);

        // Auto update status if selected
        if (! empty($this->newStatus)) {
            $newStatusEnum = TicketStatus::tryFrom($this->newStatus);
            $canApplyStatus = $newStatusEnum
                && $newStatusEnum !== $this->record->status
                && ($isManager || $newStatusEnum !== TicketStatus::RESOLVED);

            if ($canApplyStatus) {
                $updateData = ['status' => $newStatusEnum];
                if ($newStatusEnum === TicketStatus::RESOLVED) {
                    $updateData['resolved_at'] = now();
                } elseif ($newStatusEnum === TicketStatus::CLOSED) {
                    $updateData['closed_at'] = now();
                }
                $this->record->update($updateData);
                TicketNotificationService::notifyStatusChanged($this->record, $newStatusEnum);
            }
        }

        // Send notifications
        TicketNotificationService::notifyTicketReplied($message);

        // Reset input fields
        $this->reset(['replyMessage', 'replyAttachments', 'isInternalNote']);
        $this->record->refresh();

        Notification::make()
            ->title(__('tickets.notifications.reply_sent_success'))
            ->success()
            ->send();
    }
}
