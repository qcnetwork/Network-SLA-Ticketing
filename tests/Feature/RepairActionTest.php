<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Models\CustomerMaterial;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\RepairAction;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RepairActionTest extends TestCase
{
    use RefreshDatabase;

    private User $technician;

    private User $spv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->technician = $this->userWithRole(Role::TEKNISI);
        $this->spv = $this->userWithRole(Role::SPV);
    }

    private function repairing(string $category = 'LOS Merah / Kabel Putus'): Ticket
    {
        $ticket = Ticket::factory()->status(TicketStatus::PERBAIKAN)->create(['category' => $category, 'repair_started_at' => now()]);
        $ticket->technicians()->attach($this->technician);

        return $ticket;
    }

    private function report(Ticket $ticket, array $data)
    {
        return $this->actingAs($this->technician)->post("/tickets/{$ticket->ticket_number}/actions/LAPOR_PERBAIKAN_SELESAI", $data);
    }

    public function test_a_first_list_of_actions_comes_with_the_app(): void
    {
        $splice = RepairAction::query()->where('name', 'Splice ulang FO')->firstOrFail();
        $this->assertContains('LOS Merah / Kabel Putus', $splice->ticket_categories);
        $this->assertTrue(RepairAction::query()->where('name', 'Ganti modem / ONT')->value('replaces_device'));
    }

    public function test_the_actions_picked_lead_the_repair_resume(): void
    {
        $ticket = $this->repairing();

        $this->report($ticket, ['repair_actions' => ['Splice ulang FO', 'Ganti patch cord'], 'notes' => 'Redaman akhir -19 dBm'])->assertSessionHasNoErrors();

        $ticket->refresh();
        $this->assertSame(TicketStatus::MENUNGGU_KONFIRMASI, $ticket->status);
        $this->assertSame(['Splice ulang FO', 'Ganti patch cord'], $ticket->repair_actions);
        $this->assertSame("Tindakan: Splice ulang FO, Ganti patch cord.\nRedaman akhir -19 dBm", $ticket->technician_notes);
        $this->assertStringContainsString('Tindakan: Splice ulang FO, Ganti patch cord.', $ticket->histories()->latest('id')->value('notes'));
    }

    public function test_actions_alone_make_a_resume_and_unknown_or_inactive_ones_are_refused(): void
    {
        RepairAction::query()->where('name', 'Bersihkan konektor')->update(['active' => false]);
        $ticket = $this->repairing();

        $this->report($ticket, ['repair_actions' => ['Ngarang']])->assertSessionHasErrors('repair_actions.0');
        $this->report($ticket, ['repair_actions' => ['Bersihkan konektor']])->assertSessionHasErrors('repair_actions.0');
        $this->report($ticket, ['repair_actions' => ['Splice ulang FO']])->assertSessionHasNoErrors();
        $this->assertSame('Tindakan: Splice ulang FO.', $ticket->fresh()->technician_notes);
    }

    public function test_a_typed_resume_without_actions_still_works(): void
    {
        $ticket = $this->repairing();

        $this->report($ticket, ['notes' => 'Ganti konektor'])->assertSessionHasNoErrors();

        $this->assertNull($ticket->fresh()->repair_actions);
        $this->assertSame('Ganti konektor', $ticket->fresh()->technician_notes);
    }

    public function test_the_resume_sheet_offers_the_actions_for_the_ticket_category_first(): void
    {
        $ticket = $this->repairing('Router / Modem Rusak (Mati Total)');

        $this->actingAs($this->technician)->get("/tickets/{$ticket->ticket_number}")->assertOk()
            ->assertSee('Isi Laporan Perbaikan')->assertSee('Apa yang dikerjakan?')->assertSee('Reset');
        $actions = collect(RepairAction::forResume('Router / Modem Rusak (Mati Total)'));
        $this->assertTrue($actions->firstWhere('name', 'Ganti modem / ONT')['suggested']);
        $this->assertTrue($actions->first()['suggested']);
        $this->assertFalse($actions->firstWhere('name', 'Splice ulang FO')['suggested']);
        $this->assertFalse($actions->last()['suggested']);
    }

    public function test_a_supervisor_manages_the_actions(): void
    {
        $modems = ItemCategory::query()->create(['name' => 'Modem Uji']);

        $this->actingAs($this->spv)->get('/tindakan-perbaikan')->assertOk()->assertSee('Splice ulang FO');
        $this->post('/tindakan-perbaikan', [
            'name' => 'Ganti splitter ODP',
            'ticket_categories' => ['LOS Merah / Kabel Putus'],
            'materials' => [['ref' => "category:{$modems->id}", 'quantity' => 2], ['ref' => 'item:TIDAK-ADA', 'quantity' => 1]],
            'replaces_device' => '1',
        ])->assertSessionHasNoErrors();

        $action = RepairAction::query()->where('name', 'Ganti splitter ODP')->firstOrFail();
        $this->assertSame(['LOS Merah / Kabel Putus'], $action->ticket_categories);
        $this->assertSame([['type' => 'category', 'ref' => (string) $modems->id, 'quantity' => 2]], $action->materials);
        $this->assertTrue($action->replaces_device);
        $this->assertTrue($action->active);

        $this->put("/tindakan-perbaikan/{$action->id}", ['name' => 'Ganti splitter', 'sort_order' => 5, 'active' => '0'])->assertSessionHasNoErrors();
        $action->refresh();
        $this->assertSame('Ganti splitter', $action->name);
        $this->assertFalse($action->active);
        $this->assertSame([], $action->materials);
        $this->assertNotContains('Ganti splitter', RepairAction::activeNames());

        $this->post('/tindakan-perbaikan', ['name' => 'Splice ulang FO'])->assertSessionHasErrors('name');
        $this->post('/tindakan-perbaikan', ['name' => 'X', 'ticket_categories' => ['Bukan kategori']])->assertSessionHasErrors('ticket_categories.0');

        $this->delete("/tindakan-perbaikan/{$action->id}")->assertSessionHasNoErrors();
        $this->assertModelMissing($action);
    }

    public function test_an_action_already_on_a_ticket_is_only_switched_off(): void
    {
        $this->report($this->repairing(), ['repair_actions' => ['Splice ulang FO']])->assertSessionHasNoErrors();
        $splice = RepairAction::query()->where('name', 'Splice ulang FO')->firstOrFail();

        $this->actingAs($this->spv)->delete("/tindakan-perbaikan/{$splice->id}")->assertSessionHasErrors('action');
        $this->assertModelExists($splice);
        $this->assertSame(1, $splice->ticketCount());
    }

    public function test_only_a_supervisor_reaches_the_page(): void
    {
        $this->actingAs($this->technician)->get('/tindakan-perbaikan')->assertForbidden();
        $this->actingAs($this->userWithRole(Role::HELPDESK))->post('/tindakan-perbaikan', ['name' => 'X'])->assertForbidden();
        $this->actingAs($this->spv)->get('/settings')->assertOk()->assertSee('Tindakan Perbaikan');
    }

    public function test_the_device_the_customer_has_on_record_is_offered_for_the_swap(): void
    {
        $ticket = $this->repairing('Modem Mati / Tidak Ada Daya');
        $ticket->update(['customer_id' => 'CUST-9']);
        $modem = Item::query()->create(['code' => 'MDM001', 'name' => 'ONT ZTE F609', 'tracks_serial' => true,
            'item_category_id' => ItemCategory::query()->where('name', 'like', 'Modem%')->value('id')]);
        CustomerMaterial::query()->create(['customer_code' => 'cust-9', 'item_id' => $modem->id, 'item_name' => 'ONT ZTE F609', 'serial_number' => 'ZTEGOLD777',
            'mac' => 'AABBCCDDEEFF', 'quantity' => 1, 'unit' => 'pcs', 'installed_at' => now()->subYear()]);
        CustomerMaterial::query()->create(['customer_code' => 'CUST-9', 'item_name' => 'Modem dulu', 'serial_number' => 'GONE1',
            'quantity' => 1, 'unit' => 'pcs', 'installed_at' => now()->subYears(2), 'removed_at' => now()->subYear()]);

        $this->actingAs($this->technician)->get("/tickets/{$ticket->ticket_number}")->assertOk()
            ->assertSee('ZTEGOLD777')->assertSee('AA:BB:CC:DD:EE:FF')->assertDontSee('GONE1')
            ->assertSee('Terpasang di pelanggan (Gudang Pelanggan)');
    }
}
