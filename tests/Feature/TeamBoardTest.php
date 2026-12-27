<?php

namespace Tests\Feature;

use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Enums\TicketKind;
use App\Enums\TicketStatus;
use App\Models\Incident;
use App\Models\TelegramLog;
use App\Models\Ticket;
use App\Models\User;
use App\Services\VisitListService;
use App\Services\WorkAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TeamBoardTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/komplain/pembagian/tim';

    private User $ali;

    private User $budi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ali = $this->userWithRole(Role::TEKNISI, ['name' => 'Ali']);
        $this->budi = $this->userWithRole(Role::TEKNISI, ['name' => 'Budi']);
        $this->actingAs($this->userWithRole(Role::HELPDESK));
    }

    private function waiting(array $attributes = []): Ticket
    {
        return Ticket::factory()->status(TicketStatus::ANTRIAN_TEKNISI)->create(['visit_reason' => 'Ganti modem', ...$attributes]);
    }

    /**
     * @return array<string, string>
     */
    private function states(): array
    {
        return app(VisitListService::class)->jobs()->pluck('state', 'key')->all();
    }

    private function save(array $teams, array $pool = [], ?array $states = null): TestResponse
    {
        $key = fn (Ticket|Incident $job) => ($job instanceof Ticket ? 'ticket-' : 'incident-').$job->id;

        return $this->put(self::URL, ['board' => json_encode([
            'teams' => array_map(fn (array $team) => [
                'name' => $team[2] ?? '', 'technician_ids' => array_map(fn (User $user) => $user->id, $team[0]), 'jobs' => array_map($key, $team[1]),
            ], $teams),
            'pool' => array_map($key, $pool),
            'states' => $states ?? $this->states(),
        ])]);
    }

    public function test_jobs_of_every_kind_go_to_their_team_with_one_group_message(): void
    {
        $first = $this->waiting();
        $legacy = $this->waiting(['visit_reason' => null]);
        $legacy->histories()->create(['actor_name' => 'ESA', 'action' => 'ANTRI_TEKNISI', 'to_status' => TicketStatus::ANTRIAN_TEKNISI, 'notes' => 'ganti modem fh']);
        $survey = $this->waiting(['kind' => TicketKind::PSB, 'status' => TicketStatus::PSB_ANTRIAN_SURVEY]);
        $install = $this->waiting(['kind' => TicketKind::PSB, 'status' => TicketStatus::PSB_ANTRIAN_PASANG]);
        $left = $this->waiting();

        $this->save([[[$this->budi, $this->ali], [$first, $survey], 'GL Rasyid, PKL'], [[$this->budi], [$legacy, $install]], [[], []]], [$left])
            ->assertRedirect('/komplain/pembagian')->assertSessionHasNoErrors()->assertSessionHas('success', '4 pekerjaan berhasil dibagi');

        $this->assertSame([TicketStatus::PERBAIKAN, 'Ali, Budi'], [$first->refresh()->status, $first->technicianNames()]);
        $this->assertSame([TicketStatus::PERBAIKAN, 'Budi', 'ganti modem fh'], [$legacy->refresh()->status, $legacy->technicianNames(), $legacy->visit_reason]);
        $this->assertSame([TicketStatus::PSB_SURVEY, 'Ali, Budi'], [$survey->refresh()->status, $survey->technicianNames()]);
        $this->assertSame([TicketStatus::PSB_PEMASANGAN, 'Budi'], [$install->refresh()->status, $install->technicianNames()]);
        $this->assertSame(TicketStatus::ANTRIAN_TEKNISI, $left->refresh()->status);
        $this->assertSame(4, $this->ali->notifications()->count() + $this->budi->notifications()->count() - 2);
        $this->assertSame(['PEMBAGIAN_TIM'], TelegramLog::all()->pluck('metadata.action')->all());

        // The text uses the team's name, and the teams are there again next time, empty ones left out.
        $this->assertSame(['GL Rasyid, PKL', 'Teknisi Budi'], $this->get('/komplain/pembagian')->viewData('crews')->pluck('heading')->all());
        $this->assertSame([["ticket-{$first->id}", "ticket-{$survey->id}"], ["ticket-{$legacy->id}", "ticket-{$install->id}"]], array_column($this->get(self::URL)->assertOk()->viewData('teams'), 'jobs'));
    }

    public function test_jobs_change_team_or_go_back_and_untouched_ones_stay_as_they_are(): void
    {
        $repair = fn () => Ticket::factory()->status(TicketStatus::PERBAIKAN)->assignedTo($this->ali)->create(['visit_reason' => 'LOS', 'repair_started_at' => now()]);
        [$moves, $returns, $stays] = [$repair(), $repair(), $repair()];
        $returns->histories()->create(['actor_name' => 'ESA', 'action' => 'CATATAN_INFO_HELPDESK', 'to_status' => TicketStatus::PERBAIKAN, 'notes' => 'minta hari kamis']);
        $gamas = Incident::factory()->status(IncidentStatus::PERBAIKAN)->assignedTo($this->ali)->create(['visit_reason' => 'Cek ODP']);

        $this->save([[[$this->ali], [$stays]], [[$this->budi], [$moves, $gamas]]], [$returns])->assertSessionHasNoErrors();

        $this->assertSame(['Budi', null], [$moves->refresh()->technicianNames(), $moves->repair_started_at]);
        $this->assertSame('Budi', $gamas->refresh()->technicianNames());
        $this->assertSame([TicketStatus::ANTRIAN_TEKNISI, ''], [$returns->refresh()->status, $returns->technicianNames()]);
        $this->assertSame([0, 'Ali'], [$stays->histories()->count(), $stays->refresh()->technicianNames()]);
        $this->assertNotNull($stays->repair_started_at);
        // The board's own reason does not push the customer's wish out of the visit list.
        $this->assertStringEndsWith('Note: minta hari kamis', app(VisitListService::class)->jobs()->firstWhere('key', "ticket-{$returns->id}")['text']);
    }

    public function test_a_job_someone_else_moved_meanwhile_is_reported_and_the_rest_is_saved(): void
    {
        [$taken, $free, $finished] = [$this->waiting(['customer_name' => 'Agus']), $this->waiting(), $this->waiting()];
        $states = $this->states();
        $taken->update(['status' => TicketStatus::PERBAIKAN]);
        $taken->technicians()->attach($this->budi);
        // Gone from the queue but not touched on this board: nothing to complain about.
        $finished->update(['status' => TicketStatus::MENUNGGU_KONFIRMASI]);

        $this->save([[[$this->ali], [$taken, $free]]], [$finished], $states)->assertRedirect(self::URL)->assertSessionHas('success', '1 pekerjaan berhasil dibagi');
        $this->assertSame(['Agus: sudah diubah orang lain, cek lagi posisinya'], session('errors')->all());
        $this->assertSame('Budi', $taken->refresh()->technicianNames());
        $this->assertSame('Ali', $free->refresh()->technicianNames());
        $this->assertSame(TicketStatus::MENUNGGU_KONFIRMASI, $finished->refresh()->status);
    }

    public function test_a_refused_board_saves_nothing_and_keeps_the_arrangement(): void
    {
        $ticket = $this->waiting();
        $this->from(self::URL)->followingRedirects();
        $page = $this->save([[[$this->ali], []], [[], [$ticket]]])->assertOk()->assertSee('Tim 2 belum diisi teknisi');
        $this->assertSame([[], ["ticket-{$ticket->id}"]], array_column($page->viewData('teams'), 'jobs'));
        $this->assertSame([], WorkAssignmentService::savedTeams());

        $this->followingRedirects();
        $this->save([[[$this->ali, $this->budi], [$ticket]], [[$this->budi, $this->ali], []]])->assertSee('isinya teknisi yang sama');
        $this->assertSame(TicketStatus::ANTRIAN_TEKNISI, $ticket->refresh()->status);
    }

    public function test_the_first_board_offers_three_teams_and_only_helpdesk_and_supervisors_open_it(): void
    {
        $this->assertCount(3, $this->get(self::URL)->assertOk()->viewData('teams'));
        foreach ([Role::CS, Role::TEKNISI, Role::GUDANG] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->get(self::URL)->assertForbidden();
            $this->put(self::URL, ['board' => '{}'])->assertForbidden();
        }
        $this->actingAs($this->userWithRole(Role::CS))->get('/komplain/pembagian')->assertOk()->assertDontSee(self::URL);
    }
}
