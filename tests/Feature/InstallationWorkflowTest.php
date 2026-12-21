<?php

namespace Tests\Feature;

use App\Enums\MaterialRequestStatus;
use App\Enums\Role;
use App\Enums\TicketKind;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\Item;
use App\Models\SerialUnit;
use App\Models\ServicePackage;
use App\Models\Stock;
use App\Models\TelegramLog;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InstallationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $cs;

    private User $helpdesk;

    private User $technician;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(TicketAttachment::DISK);

        $this->cs = $this->userWithRole(Role::CS);
        $this->helpdesk = $this->userWithRole(Role::HELPDESK);
        $this->technician = $this->userWithRole(Role::TEKNISI);
        ServicePackage::query()->create(['name' => 'Home 20 Mbps', 'sort_order' => 10]);
    }

    private function order(array $overrides = []): Ticket
    {
        $this->actingAs($this->cs)->post('/psb', $overrides + [
            'customer_name' => 'Budi Santoso',
            'customer_phone' => '0812-1111-2222',
            'customer_address' => '-6.2088, 106.8456',
            'package' => 'Home 20 Mbps',
            'sales' => 'Andi',
            'photos' => [UploadedFile::fake()->image('rumah.jpg')],
        ])->assertSessionHasNoErrors();

        return Ticket::query()->installations()->latest('id')->firstOrFail();
    }

    private function assertNotified(User $user, string $text): void
    {
        $this->assertTrue($user->notifications()->get()->contains(fn ($notification) => str_contains($notification->data['body'], $text)),
            "{$user->name} tidak menerima notifikasi berisi \"{$text}\"");
    }

    private function act(User $user, Ticket $ticket, string $action, array $data = [])
    {
        return $this->actingAs($user)->post("/tickets/{$ticket->ticket_number}/actions/{$action}", $data);
    }

    public function test_cs_takes_an_order_with_the_house_photo(): void
    {
        $this->actingAs($this->cs)->get('/psb/baru')->assertOk()->assertSee('Home 20 Mbps');
        $this->post('/psb', ['customer_name' => 'Budi', 'customer_phone' => '08121111222', 'customer_address' => 'Jl. Mawar', 'package' => 'Home 20 Mbps'])
            ->assertSessionHasErrors('photos');
        $this->post('/psb', ['customer_name' => 'Budi', 'customer_phone' => '08121111222', 'customer_address' => 'Jl. Mawar', 'package' => 'Paket Lain',
            'photos' => [UploadedFile::fake()->image('rumah.jpg')]])->assertSessionHasErrors('package');

        $ticket = $this->order();

        $this->assertMatchesRegularExpression('/^PSB-\d{8}-0001$/', $ticket->ticket_number);
        $this->assertSame(TicketKind::PSB, $ticket->kind);
        $this->assertSame(TicketStatus::PSB_CEK_LOKASI, $ticket->status);
        $this->assertSame('Home 20 Mbps', $ticket->package);
        $this->assertSame('Andi', $ticket->sales);
        $this->assertTrue($ticket->hasLocation());
        $this->assertNull($ticket->customer_id);
        $this->assertCount(1, $ticket->attachments);
        $this->assertStringContainsString('ORDER PASANG BARU', TelegramLog::query()->latest('id')->value('message'));
        // Helpdesk is told to check the location.
        $this->assertStringContainsString('cek lokasi', $this->helpdesk->notifications()->sole()->data['body']);

        $this->get("/tickets/{$ticket->ticket_number}")->assertOk()->assertSee('Calon Pelanggan')->assertSee('Foto Depan Rumah');
        // Only Helpdesk decides on the location.
        $this->act($this->cs, $ticket, 'PSB_LANGSUNG_PASANG')->assertForbidden();
    }

    public function test_order_goes_through_survey_install_and_activation(): void
    {
        $adaptor = Item::query()->create(['code' => 'DC150', 'name' => 'DROPCORE 150 M']);
        Stock::query()->create(['warehouse_id' => Warehouse::of($this->technician)->id, 'item_id' => $adaptor->id, 'quantity' => 2]);
        $ticket = $this->order();

        // Coverage unsure: survey first.
        $this->act($this->helpdesk, $ticket, 'PSB_PERLU_SURVEY')->assertSessionHasErrors('notes');
        $this->act($this->helpdesk, $ticket, 'PSB_PERLU_SURVEY', ['notes' => 'Cek jalur tiang', 'odp' => 'ODP-12'])->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame(TicketStatus::PSB_ANTRIAN_SURVEY, $ticket->status);
        $this->assertSame($this->helpdesk->id, $ticket->assigned_helpdesk_id);

        $this->act($this->helpdesk, $ticket, 'PSB_TUGAS_SURVEY', ['technician_ids' => [$this->technician->id]])->assertSessionHasNoErrors();
        $this->assertSame(TicketStatus::PSB_SURVEY, $ticket->fresh()->status);
        $this->assertNotified($this->technician, 'survey lokasi');

        // The survey crew opens the order and reports from site.
        $this->actingAs($this->technician)->get("/tickets/{$ticket->ticket_number}")->assertOk()->assertSee('Hasil Survey');
        $this->act($this->technician, $ticket, 'PSB_SURVEY_LAYAK', ['notes' => 'Tarik 120 m dari ODP-12'])->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame(TicketStatus::PSB_ANTRIAN_PASANG, $ticket->status);
        $this->assertSame('Tarik 120 m dari ODP-12', $ticket->survey_notes);
        $this->assertTrue($ticket->technicians->isEmpty());
        // With the survey done the technician has no business on the order any more.
        $this->actingAs($this->technician)->get("/tickets/{$ticket->ticket_number}")->assertForbidden();

        $this->act($this->helpdesk, $ticket, 'PSB_TUGAS_PASANG', ['technician_ids' => [$this->technician->id]])->assertSessionHasNoErrors();
        $this->assertSame(TicketStatus::PSB_PEMASANGAN, $ticket->fresh()->status);
        $this->act($this->technician, $ticket, 'PSB_PASANG_SELESAI', ['notes' => 'x'])->assertSessionHasErrors('action');
        $this->act($this->technician, $ticket, 'PSB_MULAI_PASANG')->assertSessionHasNoErrors();
        $this->actingAs($this->technician)->get("/tickets/{$ticket->ticket_number}")->assertSee('Laporan Pemasangan')->assertSee('DROPCORE 150 M');
        $this->act($this->technician, $ticket, 'PSB_PASANG_SELESAI', [
            'notes' => 'ONT online, redaman -19 dBm',
            'modem' => 'ZTE F670L',
            'materials' => [['technician_id' => $this->technician->id, 'code' => 'DC150', 'quantity' => 1]],
        ])->assertSessionHasNoErrors()->assertRedirect('/psb');

        $ticket->refresh();
        $this->assertSame(TicketStatus::PSB_KONFIRMASI, $ticket->status);
        $this->assertSame('ZTE F670L', $ticket->modem);
        $this->assertSame(MaterialRequestStatus::PENDING, $ticket->materialRequests->sole()->status);
        $this->assertNotified($this->cs, 'konfirmasi');

        // Not live yet: back to the crew, then confirmed.
        $this->act($this->cs, $ticket, 'PSB_BELUM_AKTIF')->assertSessionHasErrors('notes');
        $this->act($this->cs, $ticket, 'PSB_BELUM_AKTIF', ['notes' => 'Lampu LOS merah'])->assertSessionHasNoErrors();
        $this->assertSame(TicketStatus::PSB_PEMASANGAN, $ticket->fresh()->status);
        $this->act($this->technician, $ticket, 'PSB_PASANG_SELESAI', ['notes' => 'Konektor diganti, ONT online'])->assertSessionHasNoErrors();

        $this->act($this->cs, $ticket, 'PSB_AKTIF', ['customer_code' => 'QC-0099'])->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame(TicketStatus::PSB_SELESAI, $ticket->status);
        $this->assertSame('QC-0099', $ticket->customer_id);
        $this->assertNotNull($ticket->closed_at);
        $customer = Customer::query()->withCode('QC-0099')->sole();
        $this->assertSame('Budi Santoso', $customer->name);
        $this->assertSame('6281211112222', $customer->phone);
        $this->assertNotNull($customer->latitude);
        $this->actingAs($this->cs)->get('/psb?tab=selesai')->assertOk()->assertSee('QC-0099');
        $this->get("/tickets/{$ticket->ticket_number}")->assertOk()->assertSee('Pelanggan sudah aktif dengan ID QC-0099');
    }

    public function test_supervisor_manages_the_service_packages(): void
    {
        $supervisor = $this->userWithRole(Role::SPV);
        $this->actingAs($supervisor)->get('/settings')->assertOk()->assertSee('Paket Layanan');
        $this->get('/packages')->assertOk()->assertSee('Home 20 Mbps');
        $this->post('/packages', ['name' => 'Bisnis 50 Mbps'])->assertRedirect('/packages');
        $this->assertSame(['Home 20 Mbps', 'Bisnis 50 Mbps'], ServicePackage::activeNames());
        $this->actingAs($this->cs)->get('/packages')->assertForbidden();
    }

    public function test_order_without_survey_and_without_customer_id_gets_one(): void
    {
        $ticket = $this->order();
        $this->act($this->helpdesk, $ticket, 'PSB_LANGSUNG_PASANG', ['odp' => 'ODP-3'])->assertSessionHasNoErrors();
        $this->assertSame(TicketStatus::PSB_ANTRIAN_PASANG, $ticket->fresh()->status);
        $this->act($this->helpdesk, $ticket, 'PSB_TUGAS_PASANG', ['technician_ids' => [$this->technician->id]]);
        // Helpdesk records the visit for a crew reporting by phone.
        $this->act($this->helpdesk, $ticket, 'PSB_MULAI_PASANG')->assertSessionHasNoErrors();
        $this->act($this->helpdesk, $ticket, 'PSB_PASANG_SELESAI', ['notes' => 'Terpasang'])->assertSessionHasNoErrors();
        $this->act($this->cs, $ticket, 'PSB_AKTIF')->assertSessionHasNoErrors();

        $ticket->refresh();
        $this->assertMatchesRegularExpression('/^CUST-\d{6}$/', $ticket->customer_id);
        $this->assertTrue(Customer::query()->withCode($ticket->customer_id)->exists());
        $this->assertSame('ODP-3', $ticket->odp);
    }

    public function test_a_modem_installed_on_a_psb_is_tracked_to_that_ticket(): void
    {
        // The crew carries a modem with an SN.
        $warehouse = $this->userWithRole(Role::GUDANG);
        Item::query()->create(['code' => 'MDM049', 'name' => 'MODEM FIBERHOME HG6145D2', 'tracks_serial' => true, 'scans_mac' => true]);
        $this->actingAs($warehouse)->post('/gudang/masuk-sn', ['supplier' => 'baru', 'supplier_name' => 'Toko Uji', 'item' => 'MDM049', 'serials' => [['sn' => 'FHTTC1FA89B6', 'mac' => '28:6D:DA:0C:D4:60']]])->assertSessionHasNoErrors();
        $this->post('/gudang/kirim-sn', ['technician_id' => $this->technician->id, 'serials' => [['sn' => 'FHTTC1FA89B6']]])->assertSessionHasNoErrors();

        $ticket = $this->order();
        $this->act($this->helpdesk, $ticket, 'PSB_LANGSUNG_PASANG', ['odp' => 'ODP-3'])->assertSessionHasNoErrors();
        $this->act($this->helpdesk, $ticket, 'PSB_TUGAS_PASANG', ['technician_ids' => [$this->technician->id]])->assertSessionHasNoErrors();
        $this->act($this->technician, $ticket, 'PSB_MULAI_PASANG')->assertSessionHasNoErrors();
        $this->act($this->technician, $ticket, 'PSB_PASANG_SELESAI', [
            'notes' => 'ONT online',
            'materials' => [['technician_id' => $this->technician->id, 'code' => 'MDM049', 'serial' => 'FHTTC1FA89B6']],
        ])->assertSessionHasNoErrors();

        // Until the warehouse approves, the modem is still the crew's.
        $unit = SerialUnit::query()->where('serial_number', 'FHTTC1FA89B6')->sole();
        $this->assertSame(Warehouse::of($this->technician)->id, $unit->warehouse_id);

        $this->actingAs($warehouse)->post('/gudang/pengajuan/'.$ticket->materialRequests()->sole()->id.'/setujui')->assertSessionHasNoErrors();
        $unit->refresh();
        $this->assertNull($unit->warehouse_id);
        $this->assertSame($ticket->id, $unit->ticket_id);
        $this->assertSame('pelanggan', $unit->destination());
        $this->assertSame([$this->technician->name, 'PEMASANGAN BARU'], [$unit->holder_name, $unit->install_status]);
        $this->assertStringContainsString('Budi Santoso', $unit->installed_to);

        // The tracking page lists it at the customer, linked to the PSB ticket.
        $this->get('/gudang/tracking?q=FHTTC1FA89B6')->assertOk()
            ->assertSee('Budi Santoso · '.$ticket->ticket_number)->assertSee(route('tickets.show', $ticket), false);
        $this->get("/gudang/unit/{$unit->id}")->assertOk()->assertSee($ticket->ticket_number)->assertSee('Dipakai di Tiket');
    }

    public function test_odp_shareloc_gives_the_distance_to_the_house(): void
    {
        $ticket = $this->order();
        $this->act($this->helpdesk, $ticket, 'PSB_LANGSUNG_PASANG', [
            'odp' => 'ODP Tambakroto 03',
            'odp_location' => '-6.2100, 106.8456',
            'odp_distance' => 180,
        ])->assertSessionHasNoErrors();

        $ticket->refresh();
        $this->assertSame('ODP Tambakroto 03', $ticket->odp);
        $this->assertEqualsWithDelta(-6.21, $ticket->odp_latitude, 0.00001);
        $this->assertSame(180, $ticket->odp_distance);
        $this->assertStringContainsString('ODP: ODP Tambakroto 03, jarak kabel ±180 m.', $ticket->histories->last()->notes);
        $this->actingAs($this->helpdesk)->get("/tickets/{$ticket->ticket_number}")->assertOk()
            ->assertSee('±180 m')->assertSee('Lihat Rute ODP ke Rumah')->assertDontSee('Garis lurus');

        // A later step with the ODP fields left blank keeps them; the data form can clear them.
        $this->act($this->helpdesk, $ticket, 'PSB_TUGAS_PASANG', ['technician_ids' => [$this->technician->id]]);
        $this->act($this->technician, $ticket, 'PSB_MULAI_PASANG');
        // The distance is Helpdesk's to fill: the crew does not get the field, and a sent value is ignored.
        $this->actingAs($this->technician)->get("/tickets/{$ticket->ticket_number}")->assertDontSee('Jarak Kabel ODP ke Rumah');
        $this->act($this->technician, $ticket, 'PSB_PASANG_SELESAI', ['notes' => 'Terpasang', 'odp_distance' => 210])->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame('-6.2100, 106.8456', $ticket->odp_location);
        $this->assertSame(180, $ticket->odp_distance);
        $this->actingAs($this->cs)->put("/psb/{$ticket->ticket_number}/data", ['package' => 'Home 20 Mbps', 'sales' => 'Rina', 'odp' => 'ODP Tambakroto 03', 'odp_location' => '-6.2100, 106.8456'])
            ->assertSessionHasNoErrors();
        $this->assertSame(180, $ticket->fresh()->odp_distance);

        $this->actingAs($this->helpdesk)->put("/psb/{$ticket->ticket_number}/data", ['package' => 'Home 20 Mbps', 'sales' => 'Andi', 'odp' => 'ODP Tambakroto 03'])
            ->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertNull($ticket->odp_location);
        $this->assertNull($ticket->odp_latitude);
        $this->assertNull($ticket->odp_distance);
    }

    public function test_failed_survey_and_cancelling_end_the_order(): void
    {
        $ticket = $this->order();
        $this->act($this->helpdesk, $ticket, 'PSB_PERLU_SURVEY', ['notes' => 'Jauh dari ODP']);
        $this->act($this->helpdesk, $ticket, 'PSB_TUGAS_SURVEY', ['technician_ids' => [$this->technician->id]]);
        $this->act($this->technician, $ticket, 'PSB_SURVEY_TIDAK_LAYAK', ['notes' => 'ODP penuh'])->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame(TicketStatus::PSB_BATAL, $ticket->status);
        $this->assertStringContainsString('ODP penuh', $ticket->confirmation_notes);
        $this->act($this->cs, $ticket, 'PSB_BATAL', ['notes' => 'x'])->assertSessionHasErrors('action');

        $other = $this->order(['customer_name' => 'Sari']);
        $this->act($this->cs, $other, 'PSB_BATAL')->assertSessionHasErrors('notes');
        $this->act($this->cs, $other, 'PSB_BATAL', ['notes' => 'Calon pelanggan batal'])->assertSessionHasNoErrors();
        $this->assertSame(TicketStatus::PSB_BATAL, $other->fresh()->status);

        $this->actingAs($this->cs)->get('/psb?tab=batal')->assertOk()->assertSee('Calon pelanggan batal')->assertSee('ODP penuh');
    }

    public function test_installations_stay_out_of_complaint_pages_and_actions(): void
    {
        $ticket = $this->order();

        // The bell may mention the order, but the complaint board does not hold it.
        $this->assertSame(0, $this->actingAs($this->helpdesk)->get('/komplain')->assertOk()->viewData('total'));
        $this->get('/arsip?q=Budi')->assertOk()->assertDontSee($ticket->ticket_number);
        $this->get('/psb')->assertOk()->assertSee($ticket->ticket_number)->assertSee('Cek Lokasi');
        // Complaint steps do not apply to an installation, and the other way round.
        $this->act($this->helpdesk, $ticket, 'KLAIM_HELPDESK')->assertSessionHasErrors('action');
        $complaint = Ticket::factory()->status(TicketStatus::HELPDESK_CEK)->create();
        $this->act($this->helpdesk, $complaint, 'PSB_LANGSUNG_PASANG')->assertSessionHasErrors('action');

        // Notes work on installations too, and reach both desks.
        $this->act($this->helpdesk, $ticket, 'CATATAN_INFO_HELPDESK', ['notes' => 'Pelanggan minta pasang Sabtu', 'urgency_level' => 'INFO'])->assertSessionHasNoErrors();
        $this->assertNotified($this->cs, 'Pelanggan minta pasang Sabtu');

        // A technician only sees the PSB menu's visits assigned to them.
        $this->actingAs($this->technician)->get('/psb')->assertOk()->assertDontSee($ticket->ticket_number);
        $this->get('/psb/baru')->assertForbidden();
    }

    public function test_cs_and_helpdesk_edit_package_sales_and_odp(): void
    {
        $ticket = $this->order();
        $this->actingAs($this->helpdesk)->put("/psb/{$ticket->ticket_number}/data", ['package' => 'Home 20 Mbps', 'sales' => 'Rina', 'odp' => 'ODP-7'])
            ->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame('Rina', $ticket->sales);
        $this->assertSame('ODP-7', $ticket->odp);
        $this->assertStringContainsString('Sales: "Andi" → "Rina"', $ticket->histories->last()->notes);

        $this->put("/psb/{$ticket->ticket_number}/data", ['package' => 'Tidak Ada', 'sales' => 'Rina', 'odp' => 'ODP-7'])->assertSessionHasErrors('package');
        $this->actingAs($this->technician)->put("/psb/{$ticket->ticket_number}/data", ['sales' => 'X'])->assertForbidden();
    }

    public function test_an_order_with_incomplete_data_waits_in_lengkapi_data_and_moves_on_from_there(): void
    {
        $this->travelTo('2026-12-01 10:00');
        $ticket = $this->order();

        $this->act($this->cs, $ticket, 'PSB_LENGKAPI_DATA', ['notes' => 'x'])->assertForbidden();
        $this->act($this->helpdesk, $ticket, 'PSB_LENGKAPI_DATA')->assertSessionHasErrors('notes');
        $this->act($this->helpdesk, $ticket, 'PSB_LENGKAPI_DATA', ['notes' => 'Foto KTP belum dikirim'])->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame(TicketStatus::PSB_LENGKAPI_DATA, $ticket->status);
        $this->assertSame('Foto KTP belum dikirim', $ticket->pending_notes);
        $this->assertSame('2026-12-01 10:00', $ticket->pending_at->format('Y-m-d H:i'));
        $this->assertNotified($this->cs, 'Foto KTP belum dikirim');
        $this->actingAs($this->helpdesk)->get("/tickets/{$ticket->ticket_number}")->assertOk()
            ->assertSee('Data calon customer belum lengkap')->assertSee('08/12/2026 10:00');
        $this->get('/psb')->assertOk()->assertSee('Lengkapi Data Calon Customer')->assertSee('Foto KTP belum dikirim');

        // A new note keeps the week running from the first time.
        $this->travelTo('2026-12-03 10:00');
        $this->act($this->helpdesk, $ticket, 'PSB_LENGKAPI_DATA', ['notes' => 'Masih diskusi dengan keluarga'])->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame('Masih diskusi dengan keluarga', $ticket->pending_notes);
        $this->assertSame('2026-12-01 10:00', $ticket->pending_at->format('Y-m-d H:i'));

        // Once it is clear, the order goes on to survey as usual.
        $this->act($this->helpdesk, $ticket, 'PSB_PERLU_SURVEY', ['notes' => 'Cek jalur tiang'])->assertSessionHasNoErrors();
        $this->assertSame(TicketStatus::PSB_ANTRIAN_SURVEY, $ticket->fresh()->status);
        $this->act($this->helpdesk, $ticket, 'PSB_LENGKAPI_DATA', ['notes' => 'x'])->assertSessionHasErrors('action');
    }

    public function test_lengkapi_data_closes_itself_after_a_week(): void
    {
        $this->travelTo('2026-12-01 10:00');
        $expired = $this->order(['customer_name' => 'Calon Lama']);
        $this->act($this->helpdesk, $expired, 'PSB_LENGKAPI_DATA', ['notes' => 'Paket belum dipilih'])->assertSessionHasNoErrors();
        $this->travelTo('2026-12-01 12:00');
        $recent = $this->order();
        $this->act($this->helpdesk, $recent, 'PSB_LENGKAPI_DATA', ['notes' => 'Belum pasti'])->assertSessionHasNoErrors();
        $moved = $this->order();
        $this->act($this->helpdesk, $moved, 'PSB_LENGKAPI_DATA', ['notes' => 'Belum pasti'])->assertSessionHasNoErrors();
        $this->act($this->helpdesk, $moved, 'PSB_LANGSUNG_PASANG')->assertSessionHasNoErrors();

        $this->travelTo('2026-12-08 11:00');
        $this->artisan('tickets:auto-close')->expectsOutput('1 PSB data belum lengkap ditutup otomatis.')->assertSuccessful();

        $expired->refresh();
        $this->assertSame(TicketStatus::PSB_BATAL, $expired->status);
        $this->assertSame('2026-12-08 11:00', $expired->closed_at->format('Y-m-d H:i'));
        $this->assertStringContainsString('data calon customer tidak dilengkapi', $expired->confirmation_notes);
        $this->assertSame('PSB_TUTUP_OTOMATIS', $expired->histories->last()->action->value);
        $this->assertNull($expired->customer_id);
        $this->assertSame(0, Customer::query()->count());
        $this->assertStringContainsString('Calon Lama', TelegramLog::query()->latest('id')->value('message'));
        $this->assertSame(TicketStatus::PSB_LENGKAPI_DATA, $recent->fresh()->status);
        $this->assertSame(TicketStatus::PSB_ANTRIAN_PASANG, $moved->fresh()->status);

        $this->actingAs($this->userWithRole(Role::SPV))
            ->post("/tickets/{$recent->ticket_number}/actions/PSB_TUTUP_OTOMATIS")->assertNotFound();
    }

    public function test_an_order_waiting_to_be_installed_can_go_back_to_lengkapi_data(): void
    {
        $this->travelTo('2026-12-01 10:00');
        $ticket = $this->order();
        $this->act($this->helpdesk, $ticket, 'PSB_LANGSUNG_PASANG', ['odp' => 'ODP-12'])->assertSessionHasNoErrors();
        $this->actingAs($this->helpdesk)->get("/tickets/{$ticket->ticket_number}")->assertSee('Pindah ke Lengkapi Data');

        $this->travelTo('2026-12-02 09:00');
        $this->act($this->cs, $ticket, 'PSB_LENGKAPI_DATA', ['notes' => 'x'])->assertForbidden();
        $this->act($this->helpdesk, $ticket, 'PSB_LENGKAPI_DATA')->assertSessionHasErrors('notes');
        $this->act($this->helpdesk, $ticket, 'PSB_LENGKAPI_DATA', ['notes' => 'Foto KTP belum dikirim'])->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame(TicketStatus::PSB_LENGKAPI_DATA, $ticket->status);
        $this->assertSame('2026-12-02 09:00', $ticket->pending_at->format('Y-m-d H:i'));
        $this->assertSame('ODP-12', $ticket->odp);
        $this->assertSame(TicketStatus::PSB_ANTRIAN_PASANG, $ticket->histories->last()->from_status);

        // Once complete it goes back to the install queue, keeping the ODP Helpdesk found.
        $this->act($this->helpdesk, $ticket, 'PSB_LANGSUNG_PASANG')->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame(TicketStatus::PSB_ANTRIAN_PASANG, $ticket->status);
        $this->assertSame('ODP-12', $ticket->odp);

        // Not once a crew is on it.
        $this->act($this->helpdesk, $ticket, 'PSB_TUGAS_PASANG', ['technician_ids' => [$this->technician->id]])->assertSessionHasNoErrors();
        $this->act($this->helpdesk, $ticket, 'PSB_LENGKAPI_DATA', ['notes' => 'x'])->assertSessionHasErrors('action');
    }
}
