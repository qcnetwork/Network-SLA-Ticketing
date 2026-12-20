<?php

namespace App\Models;

use App\Enums\MaterialRequestStatus;
use App\Enums\Role;
use App\Enums\StockMovementType;
use App\Enums\TicketKind;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Concerns\HasTechnicians;
use App\Services\NetaWebhook;
use App\Services\TelegramTicketList;
use App\Services\TicketNotifier;
use App\Support\GeoLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Ticket extends Model
{
    use HasFactory, HasTechnicians;

    /**
     * A ticket waiting for customer confirmation closes itself after this long without a response.
     */
    public const CONFIRMATION_TIMEOUT_HOURS = 48;

    /**
     * A PSB order still in Lengkapi Data this many days after it got there is closed by itself.
     */
    public const INCOMPLETE_DATA_TIMEOUT_DAYS = 7;

    /**
     * Closed tickets drop off the dashboard this long after closing. They stay in the database,
     * in reports and in search results.
     */
    public const CLOSED_VISIBLE_DAYS = 4;

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['kind' => 'GANGGUAN'];

    /**
     * Every change that moves a ticket between nodes, from any workflow, refreshes the Telegram master list
     * and notifies the roles that work on the node it reached.
     */
    protected static function booted(): void
    {
        static::saved(function (Ticket $ticket) {
            if ($ticket->wasRecentlyCreated || $ticket->wasChanged(['status', 'customer_name'])) {
                TelegramTicketList::queueRefresh();
            }
        });
        static::deleted(fn () => TelegramTicketList::queueRefresh());

        // Joining a gamas, whether made straight into it or linked later, is kept in its history.
        static::saved(function (Ticket $ticket) {
            if ($ticket->incident_id && ($ticket->wasRecentlyCreated || $ticket->wasChanged('incident_id'))) {
                $ticket->incidents()->syncWithoutDetaching([$ticket->incident_id]);
            }
        });

        // The customer's modem stays with them: a new ticket (or one moved to another customer ID) starts
        // with it, and a modem typed on their latest ticket replaces it. Clearing it on a ticket keeps it.
        static::saving(function (Ticket $ticket) {
            if (! $ticket->modem && $ticket->customer_id && (! $ticket->exists || $ticket->isDirty('customer_id'))) {
                $ticket->modem = Customer::query()->withCode($ticket->customer_id)->value('modem');
            }
        });
        static::saved(function (Ticket $ticket) {
            if ($ticket->modem && $ticket->customer_id && ($ticket->wasRecentlyCreated || $ticket->wasChanged(['modem', 'customer_id']))) {
                $ticket->rememberModem();
            }
        });

        // created/updated rather than saved: wasRecentlyCreated stays true for later saves in the same request.
        // NETA (the Telegram group bot) hears about tickets reaching Antrian Teknisi and Perbaikan.
        static::created(function (Ticket $ticket) {
            app(TicketNotifier::class)->statusChanged($ticket, auth()->user());
            app(NetaWebhook::class)->ticketMoved($ticket);
        });
        static::updated(function (Ticket $ticket) {
            if ($ticket->wasChanged('status')) {
                app(TicketNotifier::class)->statusChanged($ticket, auth()->user());
                app(NetaWebhook::class)->ticketMoved($ticket);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'kind' => TicketKind::class,
            'status' => TicketStatus::class,
            'priority' => TicketPriority::class,
            'repair_started_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'pending_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'odp_latitude' => 'float',
            'odp_longitude' => 'float',
            'odp_distance' => 'integer',
            'repair_actions' => 'array',
        ];
    }

    /**
     * Keep this ticket's modem on the customer, unless a newer ticket of theirs already records another.
     */
    private function rememberModem(): void
    {
        $customer = Customer::query()->withCode($this->customer_id)->first();
        $newer = static::query()->where('customer_id', $this->customer_id)->where('id', '>', $this->id)
            ->whereNotNull('modem')->where('modem', '!=', '')->exists();

        if ($customer && ! $newer && $customer->modem !== $this->modem) {
            $customer->update(['modem' => $this->modem]);
        }
    }

    public function isInstallation(): bool
    {
        return $this->kind === TicketKind::PSB;
    }

    /**
     * Customer complaints (gangguan): what the dashboard, the reports and the archive deal with.
     */
    public function scopeComplaints(Builder $query): Builder
    {
        return $query->where('kind', TicketKind::GANGGUAN);
    }

    /**
     * New installation orders (PSB).
     */
    public function scopeInstallations(Builder $query): Builder
    {
        return $query->where('kind', TicketKind::PSB);
    }

    public function hasLocation(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    public function hasOdpLocation(): bool
    {
        return $this->odp_latitude !== null && $this->odp_longitude !== null;
    }

    public function odpMapsUrl(): ?string
    {
        return $this->hasOdpLocation() ? GeoLocation::mapsUrl($this->odp_latitude, $this->odp_longitude) : null;
    }

    public function odpRouteUrl(): ?string
    {
        return $this->hasLocation() && $this->hasOdpLocation()
            ? GeoLocation::routeUrl($this->odp_latitude, $this->odp_longitude, $this->latitude, $this->longitude)
            : null;
    }

    public function mapsUrl(): ?string
    {
        return $this->hasLocation() ? GeoLocation::mapsUrl($this->latitude, $this->longitude) : null;
    }

    public function getRouteKeyName(): string
    {
        return 'ticket_number';
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function helpdesk(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_helpdesk_id');
    }

    /** The gamas the ticket is in now, or the last one it was in. */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    /** Every gamas the ticket has been part of, oldest first. */
    public function incidents(): BelongsToMany
    {
        return $this->belongsToMany(Incident::class)->withTimestamps()->orderBy('incident_ticket.created_at')->orderBy('incidents.id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(TicketHistory::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Material that left a technician's warehouse for this ticket, once the warehouse approved the resume.
     */
    public function materials(): HasMany
    {
        return $this->hasMany(StockMovement::class)->where('type', StockMovementType::PAKAI)->orderBy('id');
    }

    /**
     * Material reported in each repair resume, with the warehouse's approval.
     */
    public function materialRequests(): HasMany
    {
        return $this->hasMany(MaterialRequest::class)->orderBy('id');
    }

    /** Devices taken off the customer on this ticket (alat cabutan). */
    public function removedDevices(): HasMany
    {
        return $this->hasMany(RemovedDevice::class)->orderBy('id');
    }

    /**
     * The warehouse turned down the latest material and nothing has been sent again since.
     */
    public function awaitsMaterialResubmission(): bool
    {
        return $this->materialRequests->last()?->status === MaterialRequestStatus::REJECTED;
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class)->orderBy('id');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(TicketShare::class);
    }

    public function isSharedWith(User $user): bool
    {
        return $this->shares()->active()->where('user_id', $user->id)->exists();
    }

    /**
     * Tickets currently shared with the user through the archive.
     */
    public function scopeSharedWith(Builder $query, User $user): Builder
    {
        return $query->whereHas('shares', fn (Builder $share) => $share->active()->where('user_id', $user->id));
    }

    /**
     * Limit the query to tickets the given user may see.
     * Technicians only see the tickets they are on site for (a repair, a survey or an installation);
     * the warehouse only sees tickets with material to approve.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->role === Role::TEKNISI) {
            $query->whereIn('status', array_filter(TicketStatus::cases(), fn (TicketStatus $status) => $status->isFieldWork()))->assignedTo($user);
        }
        if ($user->role === Role::GUDANG) {
            $query->whereHas('materialRequests');
        }

        return $query;
    }

    public function scopeFilter(Builder $query, array $filters): Builder
    {
        if (! empty($filters['status']) && $filters['status'] !== 'ALL') {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['priority']) && $filters['priority'] !== 'ALL') {
            $query->where('priority', $filters['priority']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(function (Builder $q) use ($term) {
                $q->where('ticket_number', 'like', $term)
                    ->orWhere('customer_name', 'like', $term)
                    ->orWhere('customer_phone', 'like', $term)
                    ->orWhere('customer_id', 'like', $term)
                    ->orWhere('complaint', 'like', $term)
                    ->orWhereHas('technicians', fn (Builder $t) => $t->where('name', 'like', $term));
            });
        }

        return $query;
    }

    /**
     * When the ticket will be closed automatically, or null if it is not waiting for confirmation.
     */
    public function autoCloseAt(): ?Carbon
    {
        if ($this->status !== TicketStatus::MENUNGGU_KONFIRMASI || ! $this->resolved_at) {
            return null;
        }

        return $this->resolved_at->copy()->addHours(self::CONFIRMATION_TIMEOUT_HOURS);
    }

    public function scopeWithoutStaleClosed(Builder $query): Builder
    {
        $final = array_filter(TicketStatus::cases(), fn (TicketStatus $status) => $status->isFinal());

        return $query->where(fn (Builder $q) => $q->whereNotIn('status', $final)
            ->orWhereNull('closed_at')
            ->orWhere('closed_at', '>=', now()->subDays(self::CLOSED_VISIBLE_DAYS)));
    }

    public function scopeAwaitingConfirmation(Builder $query): Builder
    {
        return $query->where('status', TicketStatus::MENUNGGU_KONFIRMASI);
    }
}
