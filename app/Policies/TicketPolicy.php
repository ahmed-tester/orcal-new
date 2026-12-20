<?php

namespace App\Policies;

use App\Models\Ticket;
use App\Models\User;

class TicketPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Ticket $ticket): bool
    {
        return (int) $ticket->user_id === (int) $user->id || $ticket->canBeManagedBy($user);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Ticket $ticket): bool
    {
        return $ticket->canBeManagedBy($user);
    }

    public function delete(User $user, Ticket $ticket): bool
    {
        return $ticket->canBeManagedBy($user);
    }

    public function reply(User $user, Ticket $ticket): bool
    {
        return (int) $ticket->user_id === (int) $user->id || $ticket->canBeManagedBy($user);
    }

    public function assign(User $user, Ticket $ticket): bool
    {
        return $ticket->canBeManagedBy($user);
    }
}
