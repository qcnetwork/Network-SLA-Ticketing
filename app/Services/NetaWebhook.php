<?php

namespace App\Services;

use App\Enums\TicketStatus;
use App\Models\NetaDelivery;
use App\Models\Ticket;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells NETA (the Telegram group bot) whenever a ticket enters Antrian Teknisi or Perbaikan (Teknisi),
 * and whenever the crew on a repair is changed. NETA reads everything else from the API, so each event
 * carries only the ticket number, the node and an event_id.
 *
 * Events go into an outbox (neta_deliveries) in the same transaction as the step, so a step that fails
 * sends nothing. They are posted right after the response, and `neta:deliver` (every minute) retries
 * whatever NETA did not accept, with the same body and event_id so NETA can drop duplicates.
 */
class NetaWebhook
{
    /** The nodes NETA is told about. */
    public const NODES = [TicketStatus::ANTRIAN_TEKNISI, TicketStatus::PERBAIKAN];

    /** Minutes to wait before each retry; after the last one the event is given up on. */
    private const BACKOFF = [1, 2, 5, 10, 30, 60, 120, 240];

    public function enabled(): bool
    {
        return filled(config('services.neta_webhook.url')) && filled(config('services.neta_webhook.secret'));
    }

    /** The ticket's status just changed (or it was created). */
    public function ticketMoved(Ticket $ticket): void
    {
        if (in_array($ticket->status, self::NODES, true)) {
            $this->record($ticket);
        }
    }

    /** The technicians on a ticket in repair were replaced or joined by others. */
    public function crewChanged(Ticket $ticket): void
    {
        if ($ticket->status === TicketStatus::PERBAIKAN) {
            $this->record($ticket);
        }
    }

    /**
     * Post every due event, oldest first. Stops at the first one NETA does not accept, so events never
     * overtake each other. Returns how many were accepted.
     */
    public function deliverDue(): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $lock = Cache::lock('neta-webhook', 120);
        if (! $lock->get()) {
            return 0;
        }

        try {
            $sent = 0;
            foreach (NetaDelivery::query()->due()->orderBy('id')->limit(100)->get() as $delivery) {
                if (! $this->attempt($delivery)) {
                    break;
                }
                $sent++;
            }

            return $sent;
        } finally {
            $lock->release();
        }
    }

    private function record(Ticket $ticket): void
    {
        if (! $this->enabled()) {
            return;
        }
        $eventId = (string) Str::uuid();
        $body = json_encode([
            'event_type' => 'ticket.status_changed',
            'number' => $ticket->ticket_number,
            'to_status' => $ticket->status->value,
            'at' => now()->toIso8601String(),
            'event_id' => $eventId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        NetaDelivery::query()->create(['event_id' => $eventId, 'body' => $body, 'next_attempt_at' => now()]);
        defer(fn () => $this->deliverDue(), 'neta-webhook', always: true);
    }

    private function attempt(NetaDelivery $delivery): bool
    {
        // Signed afresh on every try: NETA rejects stale timestamps, but the body stays byte for byte the same.
        // NETA's V2 scheme: HMAC-SHA256 of "<timestamp>.<body>", bare lowercase hex.
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$delivery->body}", (string) config('services.neta_webhook.secret'));

        try {
            $response = Http::timeout(5)->acceptJson()
                ->withHeaders([
                    'X-Request-ID' => $delivery->event_id,
                    'X-Webhook-Timestamp' => $timestamp,
                    'X-Webhook-Signature-V2' => $signature,
                ])
                ->withBody($delivery->body, 'application/json')
                ->post((string) config('services.neta_webhook.url'));
            $error = $response->successful() ? null : "HTTP {$response->status()}: ".Str::limit($response->body(), 300);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        $attempts = $delivery->attempts + 1;
        if ($error === null) {
            $delivery->update(['attempts' => $attempts, 'delivered_at' => now(), 'last_error' => null]);

            return true;
        }

        $giveUp = $attempts > count(self::BACKOFF);
        $delivery->update([
            'attempts' => $attempts,
            'last_error' => $error,
            'next_attempt_at' => $giveUp ? null : now()->addMinutes(self::BACKOFF[$attempts - 1]),
            'failed_at' => $giveUp ? now() : null,
        ]);
        Log::warning($giveUp ? 'Kirim ke NETA gagal terus, kejadian ini dihentikan' : 'Kirim ke NETA gagal, dicoba lagi nanti',
            ['event_id' => $delivery->event_id, 'attempts' => $attempts, 'error' => $error]);

        return false;
    }
}
