<?php

namespace App\Http\Controllers\Api;

use App\Enums\TicketKind;
use App\Enums\TicketStatus;
use App\Http\Controllers\Api\Concerns\RespondsWithPages;
use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\TicketHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Complaint (GANGGUAN) and new installation (PSB) tickets, read-only, for other applications.
 * The list is a summary; one ticket by number adds its notes and full history.
 */
class TicketController extends Controller
{
    use RespondsWithPages;

    /**
     * ?kind=GANGGUAN|PSB, ?status=, ?open=1|0, ?customer_id=, ?incident=, ?q= (number, name, phone),
     * ?created_from= / ?created_to= (dates), ?updated_since= to keep a copy in sync.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['nullable', Rule::enum(TicketKind::class)],
            'status' => ['nullable', Rule::enum(TicketStatus::class)],
            'open' => ['nullable', 'boolean'],
            'customer_id' => ['nullable', 'string', 'max:50'],
            'incident' => ['nullable', 'string', 'max:50'],
            'q' => ['nullable', 'string', 'max:100'],
            'created_from' => ['nullable', 'date'],
            'created_to' => ['nullable', 'date'],
            'updated_since' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $final = collect(TicketStatus::cases())->filter->isFinal()->map->value->values()->all();
        $search = trim((string) ($data['q'] ?? ''));

        $tickets = Ticket::query()
            ->with(['technicians:id,name', 'helpdesk:id,name', 'incident:id,incident_number'])
            ->when($data['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(isset($data['open']), fn ($query) => $request->boolean('open')
                ? $query->whereNotIn('status', $final)
                : $query->whereIn('status', $final))
            ->when($data['customer_id'] ?? null, fn ($query, $code) => $query->whereRaw('lower(customer_id) = ?', [mb_strtolower(trim($code))]))
            ->when($data['incident'] ?? null, fn ($query, $number) => $query->whereHas('incident', fn ($q) => $q->where('incident_number', $number)))
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q->where('ticket_number', 'like', "%{$search}%")
                ->orWhere('customer_name', 'like', "%{$search}%")
                ->orWhere('customer_phone', 'like', "%{$search}%")
                ->orWhere('customer_id', 'like', "%{$search}%")))
            ->when($data['created_from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($data['created_to'] ?? null, fn ($query, $to) => $query->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when($data['updated_since'] ?? null, fn ($query, $since) => $query->where('updated_at', '>', Carbon::parse($since)))
            ->orderBy('id')
            ->paginate($data['per_page'] ?? 100)
            ->withQueryString();

        return $this->page($tickets, fn (Ticket $ticket) => $this->present($ticket));
    }

    public function show(string $number): JsonResponse
    {
        $ticket = Ticket::query()
            ->with(['technicians:id,name', 'helpdesk:id,name', 'creator:id,name', 'incident:id,incident_number', 'histories'])
            ->where('ticket_number', $number)
            ->first();
        abort_unless($ticket, 404, 'Tiket tidak ditemukan');

        return response()->json(['data' => [
            ...$this->present($ticket),
            'created_by' => $ticket->creator?->name,
            'notes' => [
                'remote_resolution' => $ticket->remote_resolution_notes,
                'technician' => $ticket->technician_notes,
                'survey' => $ticket->survey_notes,
                'confirmation' => $ticket->confirmation_notes,
            ],
            'history' => $ticket->histories->map(fn (TicketHistory $history) => [
                'action' => $history->action?->value,
                'from_status' => $history->from_status?->value,
                'to_status' => $history->to_status?->value,
                'by' => $history->actor_name,
                'notes' => $history->notes,
                'at' => $history->created_at?->toIso8601String(),
            ]),
        ]]);
    }

    /** @return array<string, mixed> */
    private function present(Ticket $ticket): array
    {
        return [
            'number' => $ticket->ticket_number,
            'kind' => $ticket->kind->value,
            'status' => $ticket->status->value,
            'status_label' => $ticket->status->label(),
            'is_open' => ! $ticket->status->isFinal(),
            'priority' => $ticket->priority?->value,
            'category' => $ticket->category,
            'complaint' => $ticket->complaint,
            'customer' => [
                'id' => $ticket->customer_id,
                'name' => $ticket->customer_name,
                'phone' => $ticket->customer_phone ?: null,
                'address' => $ticket->customer_address,
                'latitude' => $ticket->latitude,
                'longitude' => $ticket->longitude,
                'maps_url' => $ticket->mapsUrl(),
            ],
            'installation' => $ticket->isInstallation() ? [
                'package' => $ticket->package,
                'sales' => $ticket->sales,
                'odp' => $ticket->odp,
                'odp_latitude' => $ticket->odp_latitude,
                'odp_longitude' => $ticket->odp_longitude,
                'odp_distance' => $ticket->odp_distance,
            ] : null,
            'incident' => $ticket->incident?->incident_number,
            // Why Helpdesk sent a technician on site; null until the ticket was escalated to a visit.
            'visit_reason' => $ticket->visit_reason,
            // Why the ticket is on hold and since when; only while it is Pending (or a PSB whose data is still incomplete).
            'pending' => in_array($ticket->status, [TicketStatus::PENDING, TicketStatus::PSB_LENGKAPI_DATA], true)
                ? ['notes' => $ticket->pending_notes, 'since' => $ticket->pending_at?->toIso8601String()] : null,
            'helpdesk' => $ticket->helpdesk?->name,
            'technicians' => $ticket->technicians->pluck('name')->values(),
            'repair_started_at' => $ticket->repair_started_at?->toIso8601String(),
            'resolved_at' => $ticket->resolved_at?->toIso8601String(),
            'closed_at' => $ticket->closed_at?->toIso8601String(),
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
        ];
    }
}
