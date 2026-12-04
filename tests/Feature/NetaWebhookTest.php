<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Models\NetaDelivery;
use App\Models\Ticket;
use App\Models\User;
use App\Services\NetaWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NetaWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://neta.test/webhooks/tiket-app';

    private const VISIT = ['visit_reason' => 'LOS merah, perlu cek ODP'];

    private User $helpdesk;

    private User $technician;

    private User $otherTechnician;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.neta_webhook' => ['url' => self::URL, 'secret' => 'rahasia-neta']]);
        $this->helpdesk = $this->userWithRole(Role::HELPDESK);
        $this->technician = $this->userWithRole(Role::TEKNISI);
        $this->otherTechnician = $this->userWithRole(Role::TEKNISI);
    }

    private function act(User $user, Ticket $ticket, string $action, array $data = []): void
    {
        $this->actingAs($user)->post("/tickets/{$ticket->ticket_number}/actions/{$action}", $data)->assertSessionHasNoErrors();
    }

    /** @return list<Request> */
    private function requests(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0])->values()->all();
    }

    private function checkedTicket(): Ticket
    {
        $ticket = Ticket::factory()->create();
        $this->act($this->helpdesk, $ticket, 'KLAIM_HELPDESK');

        return $ticket;
    }

    public function test_queue_repair_and_crew_changes_are_posted_in_netas_format(): void
    {
        Http::fake([self::URL => Http::response(['ok' => true])]);
        $ticket = $this->checkedTicket();
        // Helpdesk Cek is not a node NETA watches.
        Http::assertNothingSent();

        $this->act($this->helpdesk, $ticket, 'ANTRI_TEKNISI', self::VISIT + ['notes' => 'Tunggu jadwal']);
        $this->act($this->helpdesk, $ticket, 'PERLU_TEKNISI', ['technician_ids' => [$this->technician->id]]);
        $this->act($this->helpdesk, $ticket, 'UBAH_TEKNISI', ['technician_ids' => [$this->otherTechnician->id], 'notes' => 'Ganti tim']);
        // Starting the repair is not a node change or a crew change.
        $this->act($this->otherTechnician, $ticket, 'MULAI_PERBAIKAN');

        $requests = $this->requests();
        $this->assertSame(['ANTRIAN_TEKNISI', 'PERBAIKAN', 'PERBAIKAN'], array_map(fn (Request $r) => $r['to_status'], $requests));

        foreach ($requests as $request) {
            $body = json_decode($request->body(), true);
            $this->assertSame(['event_type', 'number', 'to_status', 'at', 'event_id'], array_keys($body));
            $this->assertSame('ticket.status_changed', $body['event_type']);
            $this->assertSame($ticket->ticket_number, $body['number']);
            $this->assertSame($body['event_id'], $request->header('X-Request-ID')[0]);
            $timestamp = $request->header('X-Webhook-Timestamp')[0];
            $this->assertSame(hash_hmac('sha256', "{$timestamp}.{$request->body()}", 'rahasia-neta'), $request->header('X-Webhook-Signature-V2')[0]);
        }
        $this->assertCount(3, array_unique(array_map(fn (Request $r) => $r['event_id'], $requests)));
        $this->assertSame(3, NetaDelivery::query()->whereNotNull('delivered_at')->count());
    }

    public function test_a_rejected_event_is_retried_later_with_the_same_body_and_event_id(): void
    {
        Http::fake([self::URL => Http::sequence()->push('down', 503)->push('down', 503)->push(['ok' => true])]);
        $ticket = $this->checkedTicket();
        $this->act($this->helpdesk, $ticket, 'ANTRI_TEKNISI', self::VISIT + ['notes' => 'x']);

        // The step itself went through; the event waits in the outbox.
        $this->assertSame(TicketStatus::ANTRIAN_TEKNISI, $ticket->fresh()->status);
        $delivery = NetaDelivery::query()->sole();
        $this->assertNull($delivery->delivered_at);
        $this->assertSame(1, $delivery->attempts);

        // Not due yet: nothing is sent.
        $this->artisan('neta:deliver')->assertSuccessful();
        Http::assertSentCount(1);

        $this->travel(2)->minutes();
        $this->artisan('neta:deliver');
        $this->travel(3)->minutes();
        $this->artisan('neta:deliver');

        $this->assertNotNull($delivery->fresh()->delivered_at);
        $requests = $this->requests();
        $this->assertCount(3, $requests);
        $this->assertCount(1, array_unique(array_map(fn (Request $r) => $r->body(), $requests)));
        $this->assertCount(1, array_unique(array_map(fn (Request $r) => $r->header('X-Request-ID')[0], $requests)));
    }

    public function test_an_event_is_given_up_on_after_the_last_retry(): void
    {
        Http::fake([self::URL => Http::response('Unauthorized', 401)]);
        $ticket = $this->checkedTicket();
        $this->act($this->helpdesk, $ticket, 'ANTRI_TEKNISI', self::VISIT + ['notes' => 'x']);

        for ($i = 0; $i < 10; $i++) {
            $this->travel(5)->hours();
            app(NetaWebhook::class)->deliverDue();
        }

        $delivery = NetaDelivery::query()->sole();
        $this->assertNotNull($delivery->failed_at);
        $this->assertSame(9, $delivery->attempts);
        $this->assertStringContainsString('HTTP 401', $delivery->last_error);
    }

    public function test_a_failed_step_and_an_unconfigured_app_send_nothing(): void
    {
        Http::fake();
        $ticket = $this->checkedTicket();
        // Missing visit reason: the step is refused, so no event is recorded.
        $this->actingAs($this->helpdesk)->post("/tickets/{$ticket->ticket_number}/actions/ANTRI_TEKNISI", ['notes' => 'x'])
            ->assertSessionHasErrors('visit_reason');

        config(['services.neta_webhook' => ['url' => self::URL, 'secret' => null]]);
        $this->act($this->helpdesk, $ticket, 'ANTRI_TEKNISI', self::VISIT + ['notes' => 'x']);

        Http::assertNothingSent();
        $this->assertSame(0, NetaDelivery::query()->count());
    }
}
