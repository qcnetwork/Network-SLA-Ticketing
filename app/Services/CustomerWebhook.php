<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushes the customer directory to the GIS (FTTH mapping app) so its copy always matches: every
 * customer whose row changed since the last successful push is posted, signed with a shared secret.
 *
 * The position reached is kept as a timestamp, moved only once the GIS has taken every customer changed
 * since, so a crash, an outage or a bulk import never skips anyone. A customer may arrive twice, which
 * the GIS handles by upserting on the customer ID.
 * Ticket saves, imports and the GIS's own OLT/ODP updates all touch updated_at, so all are covered.
 */
class CustomerWebhook
{
    public const CURSOR = 'customer_webhook_cursor';

    private const BATCH = 500;

    public function enabled(): bool
    {
        return filled(config('services.customer_webhook.url')) && filled(config('services.customer_webhook.secret'));
    }

    /** Push once the response has gone out, so saving a ticket does not wait for the GIS. */
    public function queue(): void
    {
        if ($this->enabled()) {
            defer(fn () => $this->push(), 'customer-webhook', always: true);
        }
    }

    /**
     * Send every customer changed since the last push. Returns how many were sent, or null when the GIS
     * could not be reached (they go with the next push).
     */
    public function push(): ?int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $lock = Cache::lock('customer-webhook', 300);
        if (! $lock->get()) {
            return 0;
        }

        try {
            $since = Setting::read(self::CURSOR);
            // The mark is the current second, and the next push starts from it again: a customer saved
            // later in this same second is sent then, at the cost of resending this second's few rows.
            $mark = now()->startOfSecond();
            $sent = 0;
            Customer::query()
                ->when($since, fn ($query) => $query->where('updated_at', '>=', Carbon::parse($since)->format('Y-m-d H:i:s')))
                ->chunkById(self::BATCH, function ($customers) use (&$sent) {
                    $this->post(['event' => 'customers.upserted', 'customers' => $customers->map->toDirectoryArray()->values()->all()]);
                    $sent += $customers->count();
                });
            Setting::write([self::CURSOR => $mark->format('Y-m-d H:i:s')]);

            return $sent;
        } catch (Throwable $e) {
            Log::warning('Kirim data pelanggan ke GIS gagal, dicoba lagi nanti', ['error' => $e->getMessage()]);

            return null;
        } finally {
            $lock->release();
        }
    }

    /** Send everyone again from the start, e.g. when the GIS database was rebuilt. */
    public function resend(): ?int
    {
        Setting::write([self::CURSOR => '']);

        return $this->push();
    }

    private function post(array $payload): void
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", (string) config('services.customer_webhook.secret'));

        Http::timeout(30)->acceptJson()
            ->withHeaders(['X-Ticketing-Timestamp' => $timestamp, 'X-Ticketing-Signature' => "sha256={$signature}"])
            ->withBody($body, 'application/json')
            ->post((string) config('services.customer_webhook.url'))
            ->throw();
    }
}
