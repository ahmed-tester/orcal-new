<?php

namespace App\Services\Portal;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Notifications\TicketNotificationService;

class EmployeePortalTicketService
{
    /**
     * Create a support ticket for an authenticated portal user and dispatch notifications.
     *
     * @param  array{category: string, subject: string, description: string}  $data
     */
    public function createForUser(User $user, array $data): Ticket
    {
        $ticket = Ticket::create([
            'user_id' => $user->id,
            'company_id' => $user->company_id,
            'category' => $data['category'],
            'priority' => TicketPriority::MEDIUM,
            'status' => TicketStatus::OPEN,
            'subject' => trim((string) $data['subject']),
            'description' => trim((string) $data['description']),
        ]);

        TicketNotificationService::notifyTicketCreated($ticket);

        return $ticket;
    }
}
