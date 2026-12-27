<?php

namespace App\Services;

use App\Enums\TicketAction;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\Incident;
use App\Models\Ticket;
use App\Models\TicketHistory;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The jobs technicians have to visit, written the way Helpdesk posts them in the technicians' chat group:
 * who, what for, WhatsApp, shareloc and a note. Ticket numbers, the assigned crew and the written address
 * (often part of the customer's name already) are left out on purpose.
 */
class VisitListService
{
    /** Notes that say something about the visit, e.g. which day the customer asked for. */
    private const NOTE_ACTIONS = [
        TicketAction::ANTRI_TEKNISI, TicketAction::PERLU_TEKNISI, TicketAction::CATATAN_INFO_HELPDESK, TicketAction::CATATAN_URGENSI_CS,
    ];

    /** A check by Helpdesk starts over here, so notes from before it belong to an earlier visit. */
    private const CYCLE_STARTS = [TicketAction::KLAIM_HELPDESK, TicketAction::KONFIRMASI_TERKENDALA];

    /** Decided, but nobody is on it yet. */
    public const WAITING = [TicketStatus::ANTRIAN_TEKNISI, TicketStatus::PSB_ANTRIAN_SURVEY, TicketStatus::PSB_ANTRIAN_PASANG];

    /** A big gamas names only this many customers, so it does not bury the rest of the list. */
    private const MAX_NAMES = 10;

    /**
     * Every job waiting for or in the middle of a visit, oldest first, then those on hold.
     *
     * @return Collection<int, array{key: string, group: string, title: string, url: string, text: string}>
     */
    public function entries(): Collection
    {
        $tickets = Ticket::query()->complaints()
            ->whereIn('status', [TicketStatus::ANTRIAN_TEKNISI, TicketStatus::PERBAIKAN, TicketStatus::PENDING])
            ->with('histories')
            ->get()
            // On hold counts only when Helpdesk had already decided someone has to go.
            ->filter(fn (Ticket $ticket) => $ticket->status !== TicketStatus::PENDING || $this->visitReason($ticket) !== null)
            ->values();
        $incidents = $this->incidents();
        $customers = $this->customersFor($tickets->concat($incidents->flatMap->tickets));

        return $tickets->map(fn (Ticket $ticket) => [
            'date' => $ticket->created_at,
            'key' => "ticket-{$ticket->id}",
            'group' => $ticket->status->value,
            'title' => $ticket->customer_name,
            'url' => route('tickets.show', $ticket),
            'text' => $this->ticketText($ticket, $this->customerOf($ticket, $customers)),
        ])->toBase()->concat($incidents->map(fn (Incident $incident) => [
            'date' => $incident->created_at,
            'key' => "incident-{$incident->id}",
            'group' => TicketStatus::GAMAS->value,
            'title' => $incident->title,
            'url' => route('incidents.show', $incident),
            'text' => $this->incidentText($incident, $customers),
        ]))->sortBy([
            fn (array $a, array $b) => ($a['group'] === TicketStatus::PENDING->value) <=> ($b['group'] === TicketStatus::PENDING->value),
            fn (array $a, array $b) => $a['date'] <=> $b['date'],
        ])->map(fn (array $entry) => collect($entry)->except('date')->all())->values();
    }

    /**
     * The jobs already handed out, per crew: complaints and gamas, then new installations (PSB). A crew is an
     * exact set of technicians; it goes by the name its team was given on the team board, if any.
     *
     * @return Collection<int, array{key: string, heading: string, jobs: list<array>, installations: list<array>}>
     */
    public function crews(): Collection
    {
        $teams = collect(WorkAssignmentService::savedTeams())->keyBy(fn (array $team) => self::crewKey($team['technician_ids']));
        $order = $teams->keys()->flip();

        return $this->jobs()->where('waiting', false)->groupBy('crew')->map(function (Collection $jobs, string $crew) use ($teams) {
            [$installations, $complaints] = $jobs->partition('installation');

            return [
                'key' => $crew,
                'heading' => ($teams[$crew]['name'] ?? '')
                    ?: $jobs->first()['technicians']->map(fn (User $technician) => "Teknisi {$technician->name}")->implode(', ')
                    ?: 'Teknisi belum ditentukan',
                'jobs' => $complaints->values()->all(),
                'installations' => $installations->values()->all(),
            ];
        })->sortBy([
            fn (array $a, array $b) => ($order[$a['key']] ?? PHP_INT_MAX) <=> ($order[$b['key']] ?? PHP_INT_MAX),
            fn (array $a, array $b) => $a['heading'] <=> $b['heading'],
        ])->values();
    }

    /**
     * Every job that can be handed to a crew: those waiting for one, and those a crew already has. A job's
     * number is its place in the visit list, so technicians can match both posts.
     *
     * @return Collection<int, array{key: string, installation: bool, waiting: bool, crew: string, technicians: EloquentCollection<int, User>, state: string, number: ?int, started: bool, url: string, text: string}>
     */
    public function jobs(): Collection
    {
        $tickets = Ticket::query()->whereIn('status', [...self::WAITING, TicketStatus::PERBAIKAN, TicketStatus::PSB_SURVEY, TicketStatus::PSB_PEMASANGAN])
            ->with(['technicians', 'histories'])->get();
        $incidents = $this->incidents()->load('technicians')->filter(fn (Incident $incident) => $incident->technicians->isNotEmpty());
        $customers = $this->customersFor($tickets->concat($incidents->flatMap->tickets));
        $numbers = $this->entries()->pluck('key')->flip();

        return $tickets->toBase()->concat($incidents)->sortBy('created_at')->map(function (Ticket|Incident $job) use ($customers, $numbers) {
            $key = ($job instanceof Ticket ? 'ticket' : 'incident')."-{$job->id}";
            $installation = $job instanceof Ticket && $job->isInstallation();
            $waiting = $job instanceof Ticket && in_array($job->status, self::WAITING, true);

            return [
                'key' => $key,
                'installation' => $installation,
                'waiting' => $waiting,
                'crew' => $waiting ? '' : self::crewKey($job->technicians->modelKeys()),
                'technicians' => $job->technicians,
                'state' => self::state($job),
                'number' => $numbers->has($key) ? $numbers[$key] + 1 : null,
                'started' => ! $waiting && $job->repair_started_at !== null,
                'url' => $job instanceof Ticket ? route('tickets.show', $job) : route('incidents.show', $job),
                'text' => match (true) {
                    $installation => $this->installationText($job, $this->customerOf($job, $customers)),
                    $job instanceof Ticket => $this->lines([$this->ticketText($job, $this->customerOf($job, $customers)), $this->odpLine($job)]),
                    default => $this->incidentText($job, $customers),
                },
            ];
        })->values();
    }

    /**
     * The same technicians in any order are the same crew.
     *
     * @param  array<int>  $technicianIds
     */
    public static function crewKey(array $technicianIds): string
    {
        return collect($technicianIds)->map(fn ($id) => (int) $id)->unique()->sort()->implode('-');
    }

    /**
     * Where a job stood when a page was made, to notice that someone else has moved it since.
     */
    public static function state(Ticket|Incident $job): string
    {
        return $job->status->value.'|'.self::crewKey($job->technicians->modelKeys());
    }

    /**
     * Open gamas technicians have to go to, each with the tickets still waiting on it.
     *
     * @return EloquentCollection<int, Incident>
     */
    private function incidents(): EloquentCollection
    {
        return Incident::query()->open()->whereNotNull('visit_reason')
            ->with(['tickets' => fn ($query) => $query->where('tickets.status', TicketStatus::GAMAS)])
            ->get()
            // A ticket that has since joined another gamas is not waiting on this one.
            ->each(fn (Incident $incident) => $incident->setRelation('tickets', $incident->tickets->where('incident_id', $incident->id)->values()));
    }

    /**
     * @param  Collection<int, Ticket>  $tickets
     * @return Collection<string, Customer>
     */
    private function customersFor(Collection $tickets): Collection
    {
        $codes = $tickets->pluck('customer_id')->filter()->map(fn (string $code) => mb_strtolower(trim($code)))->unique()->values();

        return Customer::query()->whereIn(DB::raw('lower(code)'), $codes)->get()
            ->keyBy(fn (Customer $customer) => mb_strtolower($customer->code));
    }

    private function installationText(Ticket $ticket, ?Customer $customer): string
    {
        $job = in_array($ticket->status, [TicketStatus::PSB_ANTRIAN_SURVEY, TicketStatus::PSB_SURVEY], true) ? 'Survey PSB' : 'Pasang PSB';

        return $this->lines([
            $this->heading(["{$job} {$ticket->customer_name}", $ticket->package ? "Paket {$ticket->package}" : null], $ticket),
            "WA: {$ticket->customer_phone}",
            'Sharelok: '.($this->shareloc($ticket, $customer) ?? 'menunggu sharelok pelanggan'),
            $this->odpLine($ticket),
            $ticket->sales ? "Sales: {$ticket->sales}" : null,
            ($note = $this->installationNote($ticket)) ? "Note: {$note}" : null,
        ]);
    }

    /**
     * Where the cable comes from, with how much of it to expect.
     */
    private function odpLine(Ticket $ticket): ?string
    {
        $parts = array_filter([$ticket->odp, $ticket->odp_location ?: $ticket->odpMapsUrl(), $ticket->odp_distance ? "(Est. {$ticket->odp_distance} m)" : null]);

        return $parts ? 'ODP: '.implode(' ', $parts) : null;
    }

    /**
     * The newest thing Helpdesk or CS wrote for the crew: a note, or what the survey has to check.
     */
    private function installationNote(Ticket $ticket): ?string
    {
        $actions = [TicketAction::PSB_TUGAS_SURVEY, TicketAction::PSB_TUGAS_PASANG, TicketAction::CATATAN_INFO_HELPDESK, TicketAction::CATATAN_URGENSI_CS];
        if (in_array($ticket->status, [TicketStatus::PSB_ANTRIAN_SURVEY, TicketStatus::PSB_SURVEY], true)) {
            $actions[] = TicketAction::PSB_PERLU_SURVEY;
        }
        $history = $ticket->histories->last(fn (TicketHistory $history) => in_array($history->action, $actions, true)
            // Without a note of its own, an assignment is recorded as this sentence.
            && $history->notes && ! preg_match('~^Helpdesk \(.*\) menugaskan teknisi ~', $history->notes));

        return $history ? Str::squish($history->notes) : null;
    }

    private function ticketText(Ticket $ticket, ?Customer $customer): string
    {
        return $this->lines([
            $this->heading([$ticket->customer_name, $this->visitReason($ticket) ?? 'keterangan visit belum diisi'], $ticket),
            "WA: {$ticket->customer_phone}",
            'Sharelok: '.($this->shareloc($ticket, $customer) ?? 'menunggu sharelok pelanggan'),
            ($note = $this->note($ticket)) ? "Note: {$note}" : null,
        ]);
    }

    /**
     * @param  Collection<string, Customer>  $customers
     */
    private function incidentText(Incident $incident, Collection $customers): string
    {
        $names = $incident->tickets->pluck('customer_name');
        $contact = $incident->tickets->first();
        $located = $incident->tickets->first(fn (Ticket $ticket) => $this->shareloc($ticket, $this->customerOf($ticket, $customers)) !== null);

        return $this->lines([
            $this->heading(['GAMAS '.$incident->title, $incident->area, $incident->visit_reason], $incident),
            $names->isNotEmpty() ? "Pelanggan terdampak ({$names->count()}): ".$names->take(self::MAX_NAMES)->implode(', ')
                .($names->count() > self::MAX_NAMES ? ', dan '.($names->count() - self::MAX_NAMES).' lainnya' : '') : null,
            $contact ? "WA: {$contact->customer_phone} ({$contact->customer_name})" : null,
            $located ? 'Sharelok: '.$this->shareloc($located, $this->customerOf($located, $customers))." ({$located->customer_name})" : null,
        ]);
    }

    /**
     * "Name - what for (23 Des)", dated by when the complaint came in.
     *
     * @param  array<?string>  $parts
     */
    private function heading(array $parts, Ticket|Incident $job): string
    {
        return collect($parts)->map(fn (?string $part) => Str::squish((string) $part))->filter()->implode(' - ')
            .' ('.$job->created_at->translatedFormat('j M').')';
    }

    /**
     * @param  Collection<string, Customer>  $customers
     */
    private function customerOf(Ticket $ticket, Collection $customers): ?Customer
    {
        return $customers->get(mb_strtolower(trim((string) $ticket->customer_id)));
    }

    /**
     * The link the customer sent when there is one, else a link to their pin.
     */
    private function shareloc(Ticket $ticket, ?Customer $customer): ?string
    {
        return preg_match('~https?://\S+~i', (string) $ticket->customer_address, $match)
            ? $match[0]
            : $ticket->mapsUrl() ?? $customer?->mapsUrl();
    }

    /**
     * Why someone has to go, never the customer's complaint. Tickets sent out before the visit reason had its
     * own field carry it in their history: as Helpdesk typed it, or as the "Tugas: ..." of the assignment.
     */
    public function visitReason(Ticket $ticket): ?string
    {
        if ($ticket->visit_reason) {
            return $ticket->visit_reason;
        }

        $task = null;
        foreach ($ticket->histories->reverse() as $history) {
            if (in_array($history->action, self::CYCLE_STARTS, true)) {
                break;
            }
            if (! in_array($history->action, [TicketAction::ANTRI_TEKNISI, TicketAction::PERLU_TEKNISI], true) || ! $history->notes) {
                continue;
            }
            if (! preg_match('~^Helpdesk (menugaskan teknisi|\()~', $history->notes)) {
                return $history->notes;
            }
            $task ??= preg_match('~ Tugas: (.+)$~s', $history->notes, $match) ? $match[1] : null;
        }

        return $task;
    }

    /**
     * The newest note given with or since the decision to visit. Tickets on hold go without one: what they
     * wait on is for the office, not for the technicians.
     */
    private function note(Ticket $ticket): ?string
    {
        if ($ticket->status === TicketStatus::PENDING) {
            return null;
        }

        foreach ($ticket->histories->reverse() as $history) {
            if (in_array($history->action, self::CYCLE_STARTS, true)) {
                return null;
            }
            if (in_array($history->action, self::NOTE_ACTIONS, true) && ($note = $this->historyNote($history))) {
                return Str::squish($note);
            }
        }

        return null;
    }

    /**
     * Sending a technician is recorded as a full sentence (see TicketWorkflowService); only the part Helpdesk
     * typed belongs in the list.
     */
    private function historyNote(TicketHistory $history): ?string
    {
        if (! in_array($history->action, [TicketAction::ANTRI_TEKNISI, TicketAction::PERLU_TEKNISI], true)) {
            return $history->notes;
        }

        // Moved back on the team board: that says nothing about the visit.
        if (str_ends_with((string) $history->notes, WorkAssignmentService::REASON)) {
            return null;
        }

        return preg_match('~\nCatatan: (.+)$|mengembalikan tiket ke Antrian Teknisi .*?Alasan: (.+)$~s', (string) $history->notes, $match)
            ? end($match) : null;
    }

    /**
     * @param  array<?string>  $lines
     */
    private function lines(array $lines): string
    {
        return implode("\n", array_filter($lines));
    }
}
