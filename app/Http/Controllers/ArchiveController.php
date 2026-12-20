<?php

namespace App\Http\Controllers;

use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Models\Incident;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Every ticket ever made, closed ones included, for looking up past cases. CS, Helpdesk and
 * supervisors search all of it; a technician only sees the tickets shared with them.
 * Finished gamas are kept here too, on their own tab; the Gamas page shows only the open ones.
 */
class ArchiveController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $isTechnician = $user->role === Role::TEKNISI;
        // A technician sees a gamas only while it is open and theirs, so there is no finished one to show them.
        if ($request->query('type') === 'gamas' && ! $isTechnician) {
            return $this->incidents($request);
        }

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['ALL', 'OPEN', 'TUTUP'])],
            'category' => ['nullable', 'string', 'max:100'],
            'gamas' => ['nullable', Rule::in(['ya', 'tidak'])],
            'technician' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $status = $filters['status'] ?? 'ALL';

        $tickets = Ticket::query()->complaints()
            ->with('technicians')->withCount('incidents')
            ->when($isTechnician, fn (Builder $query) => $query->sharedWith($user)
                ->with(['shares' => fn ($share) => $share->active()->where('user_id', $user->id)]))
            // The warehouse may open only tickets that carry material, so it searches only those.
            ->when($user->role === Role::GUDANG, fn (Builder $query) => $query->whereHas('materialRequests'))
            ->when(filled($filters['q'] ?? null), fn (Builder $query) => $this->search($query, trim($filters['q'])))
            ->when($status === 'OPEN', fn (Builder $query) => $query->where('status', '!=', TicketStatus::TUTUP))
            ->when($status === 'TUTUP', fn (Builder $query) => $query->where('status', TicketStatus::TUTUP))
            ->when($filters['category'] ?? null, fn (Builder $query, string $category) => $query->where('category', $category))
            // A ticket counts as part of a gamas if it ever joined one, even after the gamas ended.
            ->when(($filters['gamas'] ?? null) === 'ya', fn (Builder $query) => $query->whereHas('incidents'))
            ->when(($filters['gamas'] ?? null) === 'tidak', fn (Builder $query) => $query->whereDoesntHave('incidents'))
            ->when(! $isTechnician ? ($filters['technician'] ?? null) : null, fn (Builder $query, int $id) => $query->whereHas('technicians', fn (Builder $crew) => $crew->whereKey($id)))
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->whereDate('created_at', '<=', $to))
            ->latest('created_at')->latest('id')
            ->paginate(25)->withQueryString();

        return view('archive.index', [
            'tickets' => $tickets,
            'filters' => $filters + ['q' => '', 'status' => 'ALL', 'category' => '', 'gamas' => '', 'technician' => '', 'from' => '', 'to' => ''],
            'isTechnician' => $isTechnician,
            'type' => 'tiket',
            // Categories and technicians no longer in use still label old tickets, so they stay in the lists.
            'categories' => TicketCategory::query()->ordered()->pluck('name'),
            'technicians' => $isTechnician ? collect() : $this->technicians(),
        ]);
    }

    /**
     * Finished gamas, newest first: by number, title or area, and by the day they were finished.
     */
    private function incidents(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'technician' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $incidents = Incident::query()->where('status', IncidentStatus::SELESAI)
            ->with('technicians')->withCount('tickets')
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereRaw("incident_number like ? escape '!'", [$like])
                ->orWhereRaw("title like ? escape '!'", [$like])
                ->orWhereRaw("area like ? escape '!'", [$like])))
            ->when($filters['technician'] ?? null, fn (Builder $query, int $id) => $query->whereHas('technicians', fn (Builder $crew) => $crew->whereKey($id)))
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->whereDate('resolved_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->whereDate('resolved_at', '<=', $to))
            ->latest('resolved_at')->latest('id')
            ->paginate(25)->withQueryString();

        return view('archive.index', [
            'incidents' => $incidents,
            'filters' => $filters + ['q' => '', 'status' => 'ALL', 'category' => '', 'gamas' => '', 'technician' => '', 'from' => '', 'to' => ''],
            'isTechnician' => false,
            'type' => 'gamas',
            'technicians' => $this->technicians(),
        ]);
    }

    /**
     * Every technician, past ones too, for the crew filter.
     *
     * @return Collection<int, User>
     */
    private function technicians(): Collection
    {
        return User::query()->where('role', Role::TEKNISI)->orderBy('name')->get(['id', 'name', 'active']);
    }

    /**
     * Match the ticket number, customer name, or customer ID. % and _ are matched literally.
     */
    private function search(Builder $query, string $term): void
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $query->where(fn (Builder $match) => $match
            ->whereRaw("ticket_number like ? escape '!'", [$like])
            ->orWhereRaw("customer_name like ? escape '!'", [$like])
            ->orWhereRaw("customer_id like ? escape '!'", [$like]));
    }
}
