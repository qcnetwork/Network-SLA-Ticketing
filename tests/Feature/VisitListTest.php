<?php

namespace Tests\Feature;

use App\Enums\IncidentStatus;
use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\Incident;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VisitListTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/komplain/list-visit';

    /**
     * @return array<string>
     */
    private function texts(): array
    {
        return $this->get(self::URL)->assertOk()->viewData('entries')->pluck('text')->all();
    }

    public function test_lists_only_visits_with_pending_ones_last_without_ticket_numbers(): void
    {
        $this->travelTo('2026-12-27 09:00');
        Ticket::factory()->status(TicketStatus::ANTRIAN_TEKNISI)->create([
            'customer_name' => 'Agus', 'customer_phone' => '6282100000001', 'customer_id' => null, 'visit_reason' => 'Ganti FH D2',
            'customer_address' => 'Sinangohprendeng https://maps.app.goo.gl/abc123', 'created_at' => '2026-12-23 10:00',
        ]);
        Ticket::factory()->status(TicketStatus::PENDING)->create([
            'customer_name' => 'Sri', 'customer_phone' => '6282100000002', 'customer_id' => null, 'visit_reason' => 'Minta dicabangkan',
            'pending_notes' => 'menunggu pelanggan membeli cctv', 'customer_address' => '-7.0379662, 109.5621306',
            'latitude' => -7.0379662, 'longitude' => 109.5621306, 'created_at' => '2026-12-21 10:00',
        ]);
        // On hold without a visit planned, still with Helpdesk, or finished: nothing to visit.
        Ticket::factory()->status(TicketStatus::PENDING)->create();
        Ticket::factory()->status(TicketStatus::HELPDESK_CEK)->create(['visit_reason' => 'Lama']);
        Ticket::factory()->status(TicketStatus::TUTUP)->create(['visit_reason' => 'Lama', 'closed_at' => now()]);

        $this->actingAs($this->userWithRole(Role::HELPDESK));
        $this->assertSame([
            "Agus - Ganti FH D2 (23 Des)\nWA: 6282100000001\nSharelok: https://maps.app.goo.gl/abc123",
            "Sri - Minta dicabangkan (21 Des)\nWA: 6282100000002\nSharelok: https://www.google.com/maps?q=-7.0379662,109.5621306",
        ], $this->texts());
        $this->assertStringNotContainsString('TCK-', implode($this->texts()));
    }

    public function test_the_pin_falls_back_to_the_customer_record_and_the_address_is_left_out(): void
    {
        Customer::create(['code' => 'QC-1', 'name' => 'Budi', 'phone' => '6282100000003', 'address' => 'Krompeng', 'latitude' => -6.98, 'longitude' => 109.72]);
        Ticket::factory()->status(TicketStatus::ANTRIAN_TEKNISI)->create(['customer_name' => 'Budi', 'customer_id' => 'qc-1', 'customer_address' => null, 'visit_reason' => 'HTB']);
        Ticket::factory()->status(TicketStatus::ANTRIAN_TEKNISI)->create(['customer_name' => 'Dwi', 'customer_id' => null, 'customer_address' => 'Karanganyar', 'visit_reason' => 'Ganti modem']);

        $this->actingAs($this->userWithRole(Role::CS));
        [$budi, $dwi] = $this->texts();
        $this->assertStringContainsString('Budi - HTB (', $budi);
        $this->assertStringContainsString('Sharelok: https://www.google.com/maps?q=-6.98,109.72', $budi);
        $this->assertStringContainsString('Dwi - Ganti modem (', $dwi);
        $this->assertStringContainsString('Sharelok: menunggu sharelok pelanggan', $dwi);
    }

    public function test_the_note_helpdesk_typed_follows_the_ticket_and_a_newer_one_replaces_it(): void
    {
        $technician = $this->userWithRole(Role::TEKNISI, ['name' => 'Alif']);
        $ticket = Ticket::factory()->status(TicketStatus::HELPDESK_CEK)->create();
        $url = "/tickets/{$ticket->ticket_number}/actions";
        $this->actingAs($this->userWithRole(Role::HELPDESK));

        $this->post("{$url}/ANTRI_TEKNISI", ['visit_reason' => 'Pasang kabel', 'notes' => 'request hari senin'])->assertSessionHasNoErrors();
        $this->assertStringEndsWith("\nNote: request hari senin", $this->texts()[0]);

        // Assigning a crew without a note keeps the earlier one.
        $this->post("{$url}/PERLU_TEKNISI", ['technician_ids' => [$technician->id]])->assertSessionHasNoErrors();
        $this->assertStringEndsWith("\nNote: request hari senin", $this->texts()[0]);
        $this->assertStringNotContainsString('Alif', $this->texts()[0]);

        $this->post("{$url}/CATATAN_INFO_HELPDESK", ['notes' => 'minta hari kamis'])->assertSessionHasNoErrors();
        $this->assertStringEndsWith("\nNote: minta hari kamis", $this->texts()[0]);

        $this->post("{$url}/ANTRI_TEKNISI", ['notes' => 'pelanggan tidak di rumah'])->assertSessionHasNoErrors();
        $this->assertStringEndsWith("\nNote: pelanggan tidak di rumah", $this->texts()[0]);
    }

    public function test_a_ticket_without_a_visit_reason_takes_it_from_the_history_not_the_complaint(): void
    {
        $assigned = 'Helpdesk menugaskan teknisi lapangan [ALI]. Tugas: Perlu pengecekan di lokasi';
        $returned = 'Helpdesk (ESA) mengembalikan tiket ke Antrian Teknisi dari teknisi [ALI]. Alasan: pic tidak di rumah';
        $cases = [
            [['ANTRI_TEKNISI', 'ganti modem fh'], ['PERLU_TEKNISI', $assigned], ['ANTRI_TEKNISI', $returned]],
            [['PERLU_TEKNISI', $assigned]],
            [['ANTRI_TEKNISI', 'kunjungan lama'], ['KLAIM_HELPDESK', 'cek lagi']],
        ];
        foreach ($cases as $i => $notes) {
            $ticket = Ticket::factory()->status(TicketStatus::ANTRIAN_TEKNISI)->create(['complaint' => 'internet mati total', 'created_at' => now()->subDays(9 - $i)]);
            foreach ($notes as [$action, $note]) {
                $ticket->histories()->create(['actor_name' => 'ESA', 'action' => $action, 'to_status' => TicketStatus::ANTRIAN_TEKNISI, 'notes' => $note]);
            }
        }

        $this->actingAs($this->userWithRole(Role::HELPDESK));
        $texts = $this->texts();
        $this->assertStringContainsString(' - ganti modem fh (', $texts[0]);
        $this->assertStringEndsWith("\nNote: pic tidak di rumah", $texts[0]);
        $this->assertStringContainsString(' - Perlu pengecekan di lokasi (', $texts[1]);
        $this->assertStringContainsString(' - keterangan visit belum diisi (', $texts[2]);
        $this->assertStringNotContainsString('internet mati total', implode($texts));
    }

    public function test_a_gamas_needing_a_visit_is_one_entry_with_its_customers(): void
    {
        $incident = Incident::factory()->status(IncidentStatus::PERBAIKAN)->create(['title' => 'LOS satu ODP', 'area' => 'Jetak Kidul', 'visit_reason' => 'Cek ODP']);
        Incident::factory()->create();
        foreach (['Khaeron', 'Nurul'] as $name) {
            Ticket::factory()->status(TicketStatus::GAMAS)->create(['customer_name' => $name, 'customer_phone' => '6282100000009', 'incident_id' => $incident->id]);
        }

        $this->actingAs($this->userWithRole(Role::SPV));
        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertStringStartsWith('GAMAS LOS satu ODP - Jetak Kidul - Cek ODP (', $texts[0]);
        $this->assertStringContainsString("Pelanggan terdampak (2): Khaeron, Nurul\nWA: 6282100000009 (Khaeron)", $texts[0]);
    }

    public function test_only_the_office_opens_the_list(): void
    {
        foreach ([Role::TEKNISI, Role::GUDANG] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->get(self::URL)->assertForbidden();
            $this->get('/komplain')->assertDontSee(self::URL);
        }
        $this->actingAs($this->userWithRole(Role::HELPDESK));
        $this->get('/komplain')->assertSee(self::URL);
        $this->get(self::URL)->assertOk()->assertSee('Belum ada tiket yang perlu dikunjungi teknisi');
    }
}
