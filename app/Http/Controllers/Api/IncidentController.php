<?php

namespace App\Http\Controllers\Api;

use App\Enums\IncidentStatus;
use App\Http\Controllers\Api\Concerns\RespondsWithPages;
use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Mass outages (gamas), read-only: the list with how many tickets each holds, one by number with its
 * tickets and progress updates.
 */
class IncidentController extends Controller
{
    use RespondsWithPages;

    /** ?status=AKTIF|PERBAIKAN|SELESAI, ?open=1|0, ?updated_since= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(IncidentStatus::class)],
            'open' => ['nullable', 'boolean'],
            'updated_since' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $incidents = Incident::query()
            ->with('technicians:id,name')
            ->withCount('tickets')
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(isset($data['open']), fn ($query) => $request->boolean('open')
                ? $query->where('status', '!=', IncidentStatus::SELESAI)
                : $query->where('status', IncidentStatus::SELESAI))
            ->when($data['updated_since'] ?? null, fn ($query, $since) => $query->where('updated_at', '>', Carbon::parse($since)))
            ->orderBy('id')
            ->paginate($data['per_page'] ?? 100)
            ->withQueryString();

        return $this->page($incidents, fn (Incident $incident) => $this->present($incident));
    }

    public function show(string $number): JsonResponse
    {
        $incident = Incident::query()
            ->with(['technicians:id,name', 'tickets:tickets.id,tickets.ticket_number,tickets.customer_id,tickets.customer_name,tickets.status', 'updates'])
            ->withCount('tickets')
            ->where('incident_number', $number)
            ->first();
        abort_unless($incident, 404, 'Gamas tidak ditemukan');

        return response()->json(['data' => [
            ...$this->present($incident),
            'resolution_notes' => $incident->resolution_notes,
            'tickets' => $incident->tickets->map(fn ($ticket) => [
                'number' => $ticket->ticket_number,
                'customer_id' => $ticket->customer_id,
                'customer_name' => $ticket->customer_name,
                'status' => $ticket->status->value,
            ]),
            'updates' => $incident->updates->map(fn (IncidentUpdate $update) => [
                'action' => $update->action?->value,
                'by' => $update->actor_name,
                'notes' => $update->notes,
                'at' => $update->created_at?->toIso8601String(),
            ]),
        ]]);
    }

    /** @return array<string, mixed> */
    private function present(Incident $incident): array
    {
        return [
            'number' => $incident->incident_number,
            'title' => $incident->title,
            'area' => $incident->area,
            'cause' => $incident->cause,
            // Why Helpdesk sent technicians out; null until a crew was assigned.
            'visit_reason' => $incident->visit_reason,
            'status' => $incident->status->value,
            'status_label' => $incident->status->label(),
            'is_open' => $incident->isOpen(),
            'ticket_count' => $incident->tickets_count,
            'technicians' => $incident->technicians->pluck('name')->values(),
            'estimated_resolved_at' => $incident->estimated_resolved_at?->toIso8601String(),
            'repair_started_at' => $incident->repair_started_at?->toIso8601String(),
            'resolved_at' => $incident->resolved_at?->toIso8601String(),
            'created_at' => $incident->created_at?->toIso8601String(),
            'updated_at' => $incident->updated_at?->toIso8601String(),
        ];
    }
}
