<?php

namespace App\Services;

use App\Enums\TicketAction;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\Incident;
use App\Models\Ticket;
use App\Models\TicketHistory;
use App\Support\GeoLocation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The jobs technicians have to visit, written the way Helpdesk posts them in the technicians' chat group:
 * who, where, what for, WhatsApp, shareloc and a note. Ticket numbers are left out on purpose.
 */
class VisitListService
{
    /** Notes that say something about the visit, e.g. which day the customer asked for. */
    private const NOTE_ACTIONS = [
        TicketAction::ANTRI_TEKNISI, TicketAction::PERLU_TEKNISI, TicketAction::CATATAN_INFO_HELPDESK, TicketAction::CATATAN_URGENSI_CS,
    ];

    /** A check by Helpdesk starts over here, so notes from before it belong to an earlier visit. */
    private const CYCLE_STARTS = [TicketAction::KLAIM_HELPDESK, TicketAction::KONFIRMASI_TERKENDALA];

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
            ->with(['technicians', 'histories'])
            ->get()
            // On hold counts only when Helpdesk had already decided someone has to go.
            ->filter(fn (Ticket $ticket) => $ticket->status !== TicketStatus::PENDING || $this->visitReason($ticket) !== null)
            ->values();
        $incidents = Incident::query()->open()->whereNotNull('visit_reason')
            ->with(['technicians', 'tickets' => fn ($query) => $query->where('tickets.status', TicketStatus::GAMAS)])
            ->get()
            // A ticket that has since joined another gamas is not waiting on this one.
            ->each(fn (Incident $incident) => $incident->setRelation('tickets', $incident->tickets->where('incident_id', $incident->id)->values()));

        $codes = $tickets->concat($incidents->flatMap->tickets)->pluck('customer_id')->filter()
            ->map(fn (string $code) => mb_strtolower(trim($code)))->unique()->values();
        $customers = Customer::query()->whereIn(DB::raw('lower(code)'), $codes)->get()
            ->keyBy(fn (Customer $customer) => mb_strtolower($customer->code));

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

    private function ticketText(Ticket $ticket, ?Customer $customer): string
    {
        return $this->lines([
            $this->heading([$ticket->customer_name, $this->address($ticket, $customer), $this->visitReason($ticket) ?? 'keterangan visit belum diisi'], $ticket),
            "WA: {$ticket->customer_phone}",
            'Sharelok: '.($this->shareloc($ticket, $customer) ?? 'menunggu sharelok pelanggan'),
            $ticket->technicians->isNotEmpty() ? "Teknisi: {$ticket->technicianNames()}" : null,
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
            $incident->technicians->isNotEmpty() ? "Teknisi: {$incident->technicianNames()}" : null,
        ]);
    }

    /**
     * "Name - address - what for (23 Des)", dated by when the complaint came in.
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
     * The written address. The ticket's field often holds only a shareloc, then the customer's record has it.
     */
    private function address(Ticket $ticket, ?Customer $customer): string
    {
        return $this->writtenAddress($ticket->customer_address) ?: $this->writtenAddress($customer?->address);
    }

    private function writtenAddress(?string $address): string
    {
        if (GeoLocation::isPair($address)) {
            return '';
        }

        return trim((string) preg_replace('~https?://\S+~i', '', (string) $address), " \t\n\r,;:-");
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
    private function visitReason(Ticket $ticket): ?string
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
     * What the ticket is on hold for, or the newest note given with or since the decision to visit.
     */
    private function note(Ticket $ticket): ?string
    {
        if ($ticket->status === TicketStatus::PENDING) {
            return Str::squish((string) $ticket->pending_notes) ?: null;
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
