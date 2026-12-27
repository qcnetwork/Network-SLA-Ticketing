<?php

namespace App\Services;

use App\Enums\IncidentAction;
use App\Enums\TicketAction;
use App\Enums\TicketStatus;
use App\Models\Incident;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The team board: teams of technicians with the jobs each one gets. Saving hands every moved job over through
 * the normal workflow, so histories, notifications and rules are those of assigning it on its own page.
 */
class WorkAssignmentService
{
    /** Recorded with a job that changes hands on the board. */
    public const REASON = 'Pembagian tim teknisi';

    /** Teams to start with when none were ever saved. */
    private const FIRST_TEAMS = 3;

    /** Telegram refuses messages over 4096 characters. */
    private const MAX_SUMMARY = 3800;

    public function __construct(
        private VisitListService $visits,
        private TicketWorkflowService $tickets,
        private IncidentWorkflowService $incidents,
        private TelegramOutbox $outbox,
    ) {}

    /**
     * The teams as last saved, so the next day starts with the same people.
     *
     * @return list<array{name: string, technician_ids: list<int>}>
     */
    public static function savedTeams(): array
    {
        return json_decode((string) Setting::read('assignment_teams'), true) ?: [];
    }

    /**
     * @param  ?array  $previous  an arrangement that was refused, to be shown again
     * @return array{jobs: Collection, technicians: Collection, teams: list<array>, pool: list<string>}
     */
    public function board(?array $previous = null): array
    {
        $jobs = $this->visits->jobs();
        // Someone deactivated since may still have work on them, and has to be visible to be replaced.
        $technicians = User::technicians()->get()->concat($jobs->flatMap(fn (array $job) => $job['technicians']))->unique('id')->values();
        $byCrew = $jobs->where('crew', '!=', '')->groupBy('crew')->map(fn (Collection $crew) => $crew->pluck('key')->all());

        $teams = collect(self::savedTeams())->map(fn (array $team) => [
            'name' => $team['name'],
            'technician_ids' => $technicians->pluck('id')->intersect($team['technician_ids'])->values()->all(),
        ])->filter(fn (array $team) => $team['technician_ids'] !== [])
            ->keyBy(fn (array $team) => VisitListService::crewKey($team['technician_ids']));
        // Crews put together on a ticket's own page are teams too.
        foreach ($byCrew->keys() as $crew) {
            $teams[$crew] ??= ['name' => '', 'technician_ids' => array_map('intval', explode('-', $crew))];
        }
        $teams = $teams->map(fn (array $team, string $crew) => [...$team, 'jobs' => $byCrew[$crew] ?? []])->values();
        if ($teams->isEmpty()) {
            $teams = collect(range(1, self::FIRST_TEAMS))->map(fn () => ['name' => '', 'technician_ids' => [], 'jobs' => []]);
        }

        if (is_array($previous['teams'] ?? null)) {
            $keys = $jobs->pluck('key');
            $teams = collect($previous['teams'])->filter(fn ($team) => is_array($team))->map(fn (array $team) => [
                'name' => is_string($team['name'] ?? null) ? $team['name'] : '',
                'technician_ids' => $technicians->pluck('id')->intersect((array) ($team['technician_ids'] ?? []))->values()->all(),
                'jobs' => $keys->intersect((array) ($team['jobs'] ?? []))->values()->all(),
            ])->values();
        }

        return [
            'jobs' => $jobs->map(fn (array $job) => collect($job)->except(['technicians', 'crew'])->all()),
            'technicians' => $technicians->map(fn (User $technician) => ['id' => $technician->id, 'name' => $technician->name]),
            'teams' => $teams->all(),
            'pool' => $jobs->pluck('key')->diff($teams->flatMap(fn (array $team) => $team['jobs']))->values()->all(),
        ];
    }

    /**
     * Hand over what changed. A job that cannot be moved is reported and does not stop the others.
     *
     * @param  array{teams: list<array{name: ?string, technician_ids: array<int>, jobs: array<string>}>, pool: array<string>, states: array<string, string>}  $board
     *                                                                                                                                                                `states` is where each job stood when the board was opened
     * @return array{moved: int, errors: list<string>}
     */
    public function save(array $board, User $actor): array
    {
        $teams = $this->checkedTeams($board['teams']);
        Setting::write(['assignment_teams' => json_encode($teams->filter(fn (array $team) => $team['technician_ids'] !== [])
            ->map(fn (array $team) => ['name' => $team['name'], 'technician_ids' => $team['technician_ids']])->values())]);

        $moved = 0;
        $errors = [];
        $summary = [];
        foreach ([...$teams, ['technician_ids' => [], 'jobs' => $board['pool']]] as $team) {
            foreach ($team['jobs'] as $key) {
                $job = $this->find($key);
                if (! $job) {
                    $errors[] = 'Ada pekerjaan yang sudah dihapus, papan sudah diperbarui';

                    continue;
                }
                $name = $job instanceof Ticket ? $job->customer_name : $job->title;
                try {
                    if ($this->handOver($job, $team['technician_ids'], $board['states'][$key] ?? '', $actor)) {
                        $moved++;
                        if ($job instanceof Ticket) {
                            $crew = User::query()->whereKey($team['technician_ids'])->orderBy('name')->pluck('name')->implode(', ');
                            $summary[$crew ?: 'Kembali ke antrian'][] = $name;
                        }
                    }
                } catch (ValidationException $exception) {
                    $errors[] = "{$name}: {$exception->getMessage()}";
                }
            }
        }

        if ($summary && Setting::read('notify_on_status_change') === '1') {
            $this->outbox->push($this->summary($summary, $actor), ['action' => 'PEMBAGIAN_TIM']);
        }

        return ['moved' => $moved, 'errors' => $errors];
    }

    /**
     * @param  list<array{name?: ?string, technician_ids: array<int>, jobs: array<string>}>  $teams
     * @return Collection<int, array{name: string, technician_ids: list<int>, jobs: array<string>}>
     */
    private function checkedTeams(array $teams): Collection
    {
        $seen = [];

        return collect($teams)->values()->map(function (array $team, int $index) use (&$seen) {
            $label = 'Tim '.($index + 1);
            $ids = array_values(array_unique(array_map('intval', $team['technician_ids'])));
            if ($ids === [] && $team['jobs'] !== []) {
                throw ValidationException::withMessages(['board' => "{$label} belum diisi teknisi"]);
            }
            $crew = VisitListService::crewKey($ids);
            if ($ids !== [] && isset($seen[$crew])) {
                throw ValidationException::withMessages(['board' => "{$seen[$crew]} dan {$label} isinya teknisi yang sama, gabungkan jadi satu"]);
            }
            $seen[$crew] = $label;

            return ['name' => trim((string) ($team['name'] ?? '')), 'technician_ids' => $ids, 'jobs' => $team['jobs']];
        });
    }

    private function find(string $key): Ticket|Incident|null
    {
        [$type, $id] = explode('-', $key, 2) + [1 => ''];

        return match ($type) {
            'ticket' => Ticket::query()->with(['technicians', 'histories'])->find((int) $id),
            'incident' => Incident::query()->with('technicians')->find((int) $id),
            default => null,
        };
    }

    /**
     * Give the job to these technicians, or back to the queue when there are none. False when nothing changes.
     *
     * @param  list<int>  $technicianIds
     */
    private function handOver(Ticket|Incident $job, array $technicianIds, string $seenState, User $actor): bool
    {
        $waiting = $job instanceof Ticket && in_array($job->status, VisitListService::WAITING, true);
        $crew = $waiting ? '' : VisitListService::crewKey($job->technicians->modelKeys());
        $wanted = VisitListService::crewKey($technicianIds);
        // Only what this user moved: the rest of the board may be out of date without harm.
        $seenWaiting = in_array(TicketStatus::tryFrom(Str::before($seenState, '|')), VisitListService::WAITING, true);
        if ($wanted === ($seenWaiting ? '' : Str::after($seenState, '|')) || ($wanted === $crew && VisitListService::state($job) === $seenState)) {
            return false;
        }
        if (VisitListService::state($job) !== $seenState) {
            throw ValidationException::withMessages(['board' => 'sudah diubah orang lain, cek lagi posisinya']);
        }

        if ($job instanceof Incident) {
            if ($technicianIds === []) {
                throw ValidationException::withMessages(['board' => 'gamas tidak bisa dikembalikan ke antrian, pindahkan ke tim lain']);
            }
            $this->incidents->perform($job, IncidentAction::TUGASKAN_TEKNISI, $actor, ['technician_ids' => $technicianIds]);

            return true;
        }

        $data = ['technician_ids' => $technicianIds, 'quiet' => true];
        [$action, $extra] = match (true) {
            $technicianIds === [] => [$job->isInstallation() ? TicketAction::PSB_KEMBALI_ANTRIAN : TicketAction::ANTRI_TEKNISI, ['notes' => self::REASON]],
            // A ticket from before the visit reason had its own field gets the one in its history.
            $job->status === TicketStatus::ANTRIAN_TEKNISI => [TicketAction::PERLU_TEKNISI, ['visit_reason' => Str::limit((string) $this->visits->visitReason($job), 252)]],
            $job->status === TicketStatus::PSB_ANTRIAN_SURVEY => [TicketAction::PSB_TUGAS_SURVEY, []],
            $job->status === TicketStatus::PSB_ANTRIAN_PASANG => [TicketAction::PSB_TUGAS_PASANG, []],
            default => [TicketAction::UBAH_TEKNISI, ['notes' => self::REASON]],
        };
        $this->tickets->transition($job, $action, $actor, [...$data, ...$extra]);

        return true;
    }

    /**
     * One message for the whole board: Telegram limits how many a group may get per minute.
     *
     * @param  array<string, list<string>>  $summary  customer names per crew
     */
    private function summary(array $summary, User $actor): string
    {
        $e = TelegramService::escape(...);
        $text = "👷 <b>[PEMBAGIAN TIM TEKNISI]</b>\nOleh {$e($actor->name)} · ".now()->format('d/m/Y H:i')."\n";
        foreach ($summary as $crew => $names) {
            $lines = ["\n<b>{$e($crew)}</b> (".count($names).")\n", ...array_map(fn (string $name, int $i) => ($i + 1).". {$e($name)}\n", $names, array_keys($names))];
            foreach ($lines as $line) {
                if (mb_strlen($text.$line) > self::MAX_SUMMARY) {
                    return $text.'… selengkapnya di aplikasi';
                }
                $text .= $line;
            }
        }

        return $text;
    }
}
