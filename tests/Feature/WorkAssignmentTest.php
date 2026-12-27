<?php

namespace Tests\Feature;

use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Enums\TicketKind;
use App\Enums\TicketStatus;
use App\Models\Incident;
use App\Models\Setting;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/komplain/pembagian';

    public function test_jobs_are_grouped_per_crew_with_their_number_in_the_visit_list(): void
    {
        $this->travelTo('2026-12-25 07:00');
        [$riski, $farel, $adrian] = array_map(fn ($name) => $this->userWithRole(Role::TEKNISI, ['name' => $name]), ['Riski', 'Farel', 'Adrian']);
        $this->userWithRole(Role::TEKNISI, ['name' => 'Warji']);
        $this->userWithRole(Role::TEKNISI, ['name' => 'Keluar', 'active' => false]);
        $base = ['customer_id' => null, 'customer_phone' => '6281', 'customer_address' => 'https://maps.app.goo.gl/a'];

        Ticket::factory()->status(TicketStatus::ANTRIAN_TEKNISI)->create([...$base, 'created_at' => '2026-12-22 08:00']);
        Ticket::factory()->status(TicketStatus::PERBAIKAN)->assignedTo($farel, $adrian)->create([
            ...$base, 'customer_name' => 'Ciswo', 'visit_reason' => 'Cek lokasi', 'created_at' => '2026-12-24 08:00', 'repair_started_at' => now(),
        ]);
        Ticket::factory()->status(TicketStatus::PERBAIKAN)->assignedTo($adrian, $farel)->create([
            ...$base, 'customer_name' => 'Elisah', 'visit_reason' => 'LOS', 'created_at' => '2026-12-23 08:00', 'odp_location' => 'https://maps.app.goo.gl/odp', 'odp_distance' => 200,
        ]);
        $survey = Ticket::factory()->status(TicketStatus::PSB_SURVEY)->assignedTo($riski)->create([
            ...$base, 'kind' => TicketKind::PSB, 'customer_name' => 'Sakdiyah', 'sales' => 'Syarif', 'created_at' => '2026-12-24 08:00',
        ]);
        foreach ([['PSB_PERLU_SURVEY', 'cek jalur kabel'], ['PSB_TUGAS_SURVEY', 'Helpdesk (ESA) menugaskan teknisi [Riski] untuk survey lokasi.']] as [$action, $notes]) {
            $survey->histories()->create(['actor_name' => 'ESA', 'action' => $action, 'to_status' => TicketStatus::PSB_SURVEY, 'notes' => $notes]);
        }

        $response = $this->actingAs($this->userWithRole(Role::HELPDESK))->get(self::URL)->assertOk()->assertSee('1 tiket masih di antrian');
        [$pair, $solo] = $response->viewData('crews')->all();

        $this->assertSame('Teknisi Adrian, Teknisi Farel', $pair['heading']);
        $this->assertSame([
            [2, false, "Elisah - LOS (23 Des)\nWA: 6281\nSharelok: https://maps.app.goo.gl/a\nODP: https://maps.app.goo.gl/odp (Est. 200 m)"],
            [3, true, "Ciswo - Cek lokasi (24 Des)\nWA: 6281\nSharelok: https://maps.app.goo.gl/a"],
        ], array_map(fn ($job) => [$job['number'], $job['started'], $job['text']], $pair['jobs']));
        $this->assertSame([], $solo['jobs']);
        $this->assertSame("Survey PSB Sakdiyah (24 Des)\nWA: 6281\nSharelok: https://maps.app.goo.gl/a\nSales: Syarif\nNote: cek jalur kabel", $solo['installations'][0]['text']);
        $this->assertSame(['Warji'], $response->viewData('idle')->all());
    }

    public function test_a_gamas_goes_to_its_crew(): void
    {
        $technician = $this->userWithRole(Role::TEKNISI);
        Incident::factory()->status(IncidentStatus::PERBAIKAN)->assignedTo($technician)->create(['title' => 'LOS satu ODP', 'visit_reason' => 'Cek ODP']);

        $crews = $this->actingAs($this->userWithRole(Role::SPV))->get(self::URL)->assertOk()->viewData('crews');
        $this->assertStringStartsWith('GAMAS LOS satu ODP', $crews[0]['jobs'][0]['text']);
    }

    public function test_the_standing_notes_are_saved_for_everyone(): void
    {
        $this->actingAs($this->userWithRole(Role::HELPDESK))->get(self::URL)->assertSee('wajib mengirim RESUME');
        $this->put(self::URL.'/catatan', ['notice' => '', 'notes' => "1. Absen\r\n2. Resume"])->assertRedirect(self::URL)->assertSessionHasNoErrors();

        $this->assertSame('', Setting::read('assignment_notice'));
        $this->assertSame("1. Absen\n2. Resume", Setting::read('assignment_notes'));
        $this->assertSame('', $this->get(self::URL)->viewData('notice'));
    }

    public function test_only_the_office_opens_it(): void
    {
        foreach ([Role::TEKNISI, Role::GUDANG] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->get(self::URL)->assertForbidden();
            $this->put(self::URL.'/catatan', ['notes' => 'x'])->assertForbidden();
        }
        $this->actingAs($this->userWithRole(Role::CS))->get('/komplain')->assertSee(self::URL);
    }
}
