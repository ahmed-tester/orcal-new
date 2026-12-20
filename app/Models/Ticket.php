<?php

namespace App\Models;

use App\Contracts\HasAuthorizationCompany;
use App\Enums\TicketCategory;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Services\CompanyAuthorizationService;
use App\Traits\HasHijriDates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model implements HasAuthorizationCompany
{
    use HasFactory, HasHijriDates;

    public function getHijriDateFieldNames(): array
    {
        return [
            'last_reply_at',
            'resolved_at',
            'closed_at',
        ];
    }

    protected $fillable = [
        'ticket_number',
        'user_id',
        'company_id',
        'assigned_to',
        'category',
        'priority',
        'status',
        'subject',
        'description',
        'attachments',
        'last_reply_at',
        'resolved_at',
        'closed_at',
        'metadata',
    ];

    protected $casts = [
        'category' => TicketCategory::class,
        'priority' => TicketPriority::class,
        'status' => TicketStatus::class,
        'attachments' => 'array',
        'last_reply_at' => 'datetime',
        'resolved_at' => 'datetime',
        'closed_at' => 'datetime',
        'metadata' => 'array',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (Ticket $ticket) {
            if (empty($ticket->ticket_number)) {
                $year = date('Y');
                $latest = static::whereYear('created_at', $year)->latest('id')->first();
                $seq = $latest ? ((int) substr($latest->ticket_number, -4)) + 1 : 1;
                $ticket->ticket_number = sprintf('TCK-%s-%04d', $year, $seq);
            }

            if (empty($ticket->company_id) && auth()->check()) {
                $ticket->company_id = auth()->user()->company_id;
            }

            if (empty($ticket->last_reply_at)) {
                $ticket->last_reply_at = now();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class)->oldest();
    }

    /**
     * Scope query based on user's permissions:
     * - Super admin / Users with 'manage_tickets' or 'view_any_ticket' can see all tickets.
     * - Regular users only see their own tickets.
     */
    public function scopeAccessibleBy(Builder $query, ?User $user = null): Builder
    {
        $user = $user ?? auth()->user();

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user): void {
            $q->where('tickets.user_id', $user->id)
                ->orWhere(fn (Builder $managed) => app(CompanyAuthorizationService::class)->scopeForAbility($managed, $user, 'manage_tickets'));
        });
    }

    /**
     * Helper to check if user can manage this ticket.
     */
    public function canBeManagedBy(?User $user = null, bool $fresh = false): bool
    {
        $user = $user ?? auth()->user();

        return $user !== null
            && app(CompanyAuthorizationService::class)->can($user, 'manage_tickets', $this, $fresh);
    }

    public function authorizationCompanyId(bool $fresh = false): ?int
    {
        $attrs = $this->getAttributes();
        $needsReload = $this->exists && (
            $fresh
            || ! array_key_exists('company_id', $attrs)
            || ! array_key_exists('user_id', $attrs)
        );

        $source = $needsReload
            ? static::query()->select(['id', 'company_id', 'user_id'])->find($this->getKey())
            : $this;

        if (! $source) {
            return null;
        }

        $ownCompanyId = is_numeric($source->company_id) ? (int) $source->company_id : null;
        if ($ownCompanyId !== null && $ownCompanyId > 0) {
            return $ownCompanyId;
        }

        if ($source->user_id) {
            $employee = (! $fresh && $source->relationLoaded('user') && $source->getRelation('user')?->relationLoaded('employee'))
                ? $source->getRelation('user')?->getRelation('employee')
                : Employee::query()->select(['id', 'user_id', 'company_id'])->where('user_id', $source->user_id)->first();

            if ($employee && is_numeric($employee->company_id) && (int) $employee->company_id > 0) {
                return (int) $employee->company_id;
            }
        }

        return null;
    }
}
