<?php

namespace Tests\Feature;

use App\Enums\TicketStatus;
use App\Models\Incident;
use App\Models\Item;
use App\Models\Stock;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DataApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.customer_api.tokens' => [self::TOKEN], 'services.customer_api.write_tokens' => []]);
    }

    private function api(): self
    {
        return $this->withToken(self::TOKEN);
    }

    public function test_every_endpoint_needs_a_token(): void
    {
        foreach (['/api/v1/tickets', '/api/v1/incidents', '/api/v1/inventory/items', '/api/v1/inventory/warehouses', '/api/v1/reference/ticket-statuses'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_it_lists_and_filters_tickets(): void
    {
        $technician = User::factory()->create(['name' => 'Budi Teknisi']);
        $open = Ticket::factory()->status(TicketStatus::PERBAIKAN)->assignedTo($technician)->create(['customer_id' => 'CUST-1', 'customer_name' => 'Rika']);
        Ticket::factory()->status(TicketStatus::TUTUP)->create(['customer_id' => 'CUST-2']);

        $this->api()->getJson('/api/v1/tickets')->assertOk()->assertJsonPath('meta.total', 2);

        $this->api()->getJson('/api/v1/tickets?open=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.number', $open->ticket_number)
            ->assertJsonPath('data.0.status', 'PERBAIKAN')
            ->assertJsonPath('data.0.is_open', true)
            ->assertJsonPath('data.0.customer.id', 'CUST-1')
            ->assertJsonPath('data.0.technicians', ['Budi Teknisi'])
            ->assertJsonPath('data.0.installation', null);

        $this->api()->getJson('/api/v1/tickets?customer_id=cust-2')->assertJsonPath('meta.total', 1);
        $this->api()->getJson('/api/v1/tickets?q=Rika')->assertJsonPath('meta.total', 1);
        $this->api()->getJson('/api/v1/tickets?status=BUKAN')->assertUnprocessable();
    }

    public function test_one_ticket_comes_with_notes_and_history(): void
    {
        $ticket = Ticket::factory()->create(['technician_notes' => 'Ganti patchcord']);
        $ticket->histories()->create(['action' => 'TIKET_DIBUAT', 'to_status' => 'ANTRIAN_HELPDESK', 'actor_name' => 'CS']);

        $this->api()->getJson("/api/v1/tickets/{$ticket->ticket_number}")
            ->assertOk()
            ->assertJsonPath('data.notes.technician', 'Ganti patchcord')
            ->assertJsonPath('data.history.0.action', 'TIKET_DIBUAT')
            ->assertJsonPath('data.history.0.by', 'CS');

        $this->api()->getJson('/api/v1/tickets/TCK-TIDAK-ADA')->assertNotFound();
    }

    public function test_it_lists_incidents_with_their_tickets(): void
    {
        $incident = Incident::factory()->create();
        Ticket::factory()->status(TicketStatus::GAMAS)->create(['incident_id' => $incident->id]);

        $this->api()->getJson('/api/v1/incidents?open=1')
            ->assertOk()
            ->assertJsonPath('data.0.number', $incident->incident_number)
            ->assertJsonPath('data.0.ticket_count', 1);

        $this->api()->getJson("/api/v1/incidents/{$incident->incident_number}")
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.status', 'GAMAS');
    }

    public function test_it_shows_items_with_stock_per_warehouse(): void
    {
        $item = Item::query()->create(['code' => 'ADP001', 'name' => 'ADAPTOR 12 V 1 A', 'min_stock' => 5]);
        $technician = Warehouse::of(User::factory()->create(['name' => 'Budi Teknisi']));
        Stock::query()->create(['warehouse_id' => Warehouse::main()->id, 'item_id' => $item->id, 'quantity' => 4]);
        Stock::query()->create(['warehouse_id' => $technician->id, 'item_id' => $item->id, 'quantity' => 2]);
        Item::query()->create(['code' => 'KBL001', 'name' => 'KABEL LAN']);

        $this->api()->getJson('/api/v1/inventory/items')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.stock', ['main' => 4, 'technicians' => 2, 'is_low' => true]);

        $this->api()->getJson('/api/v1/inventory/items?low=1')->assertJsonPath('meta.total', 1);

        $this->api()->getJson('/api/v1/inventory/items/ADP001')
            ->assertOk()
            ->assertJsonCount(2, 'data.stocks')
            ->assertJsonPath('data.stocks.1.technician', 'Budi Teknisi');

        $this->api()->getJson('/api/v1/inventory/warehouses')
            ->assertOk()
            ->assertJsonPath('data.0.is_main', true)
            ->assertJsonPath('data.0.stocks.0.quantity', 4);
    }

    public function test_reference_lists(): void
    {
        $this->api()->getJson('/api/v1/reference/ticket-statuses')
            ->assertOk()
            ->assertJsonFragment(['value' => 'TUTUP', 'label' => 'Tutup / Selesai', 'kind' => 'GANGGUAN', 'is_final' => true]);
        $this->api()->getJson('/api/v1/reference/ticket-categories')->assertOk();
        $this->api()->getJson('/api/v1/reference/packages')->assertOk();
    }
}
