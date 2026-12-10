<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Setting;
use App\Services\CustomerWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://gis.test/api/ticketing/customers';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.customer_webhook' => ['url' => self::URL, 'secret' => 'rahasia-gis']]);
    }

    private function webhook(): CustomerWebhook
    {
        return app(CustomerWebhook::class);
    }

    public function test_changed_customers_are_pushed_signed_and_only_once(): void
    {
        Http::fake([self::URL => Http::response(['ok' => true])]);
        $budi = Customer::query()->create(['code' => 'QC-001', 'name' => 'Budi', 'phone' => '6281111', 'latitude' => -6.9, 'longitude' => 109.6, 'odp' => 'ODP-12']);
        $this->travel(5)->seconds();

        $this->assertSame(1, $this->webhook()->push());
        Http::assertSent(function (Request $request) {
            [$timestamp, $signature] = [$request->header('X-Ticketing-Timestamp')[0], $request->header('X-Ticketing-Signature')[0]];
            $customer = $request['customers'][0];

            return $signature === 'sha256='.hash_hmac('sha256', "{$timestamp}.{$request->body()}", 'rahasia-gis')
                && $request['event'] === 'customers.upserted'
                && $customer['id'] === 'QC-001' && $customer['name'] === 'Budi' && $customer['network']['odp'] === 'ODP-12';
        });

        // Nothing changed since: nothing is sent.
        $this->travel(5)->seconds();
        $this->assertSame(0, $this->webhook()->push());
        Http::assertSentCount(1);

        // A change made afterwards goes out on the next push, without the untouched customers.
        Customer::query()->create(['code' => 'QC-002', 'name' => 'Ani', 'phone' => '6282222']);
        $budi->update(['address' => 'Jl. Mawar 1']);
        $this->travel(5)->seconds();
        $this->assertSame(2, $this->webhook()->push());
        Http::assertSent(fn (Request $request) => collect($request['customers'])->pluck('id')->sort()->values()->all() === ['QC-001', 'QC-002']);
    }

    public function test_customers_written_by_a_bulk_import_are_pushed_too(): void
    {
        Http::fake([self::URL => Http::response(['ok' => true])]);
        $this->webhook()->push();
        $this->travel(5)->seconds();

        DB::table('customers')->insert(['code' => 'QC-IMP', 'name' => 'Impor', 'phone' => '6283333', 'created_at' => now(), 'updated_at' => now()]);
        $this->travel(5)->seconds();

        $this->assertSame(1, $this->webhook()->push());
    }

    public function test_an_unreachable_gis_gets_everything_on_the_next_push(): void
    {
        Customer::query()->create(['code' => 'QC-001', 'name' => 'Budi', 'phone' => '6281111']);
        $this->travel(5)->seconds();
        Http::fake([self::URL => Http::sequence()->push('down', 503)->push('down', 503)->push(['ok' => true])]);

        $this->assertNull($this->webhook()->push());
        $this->assertSame('', (string) Setting::read(CustomerWebhook::CURSOR), 'the mark does not move');
        $this->artisan('customers:push-gis')->assertFailed();

        // The GIS is back.
        $this->artisan('customers:push-gis')->expectsOutputToContain('1 pelanggan terkirim')->assertSuccessful();
    }

    public function test_nothing_is_sent_without_a_url_and_secret(): void
    {
        config(['services.customer_webhook' => ['url' => null, 'secret' => null]]);
        Http::fake();
        Customer::query()->create(['code' => 'QC-001', 'name' => 'Budi', 'phone' => '6281111']);

        $this->assertSame(0, $this->webhook()->push());
        Http::assertNothingSent();
    }
}
