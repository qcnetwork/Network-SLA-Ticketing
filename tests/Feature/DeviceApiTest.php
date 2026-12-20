<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerMaterial;
use App\Models\Item;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.customer_api.tokens' => [self::TOKEN], 'services.customer_api.write_tokens' => []]);

        Customer::query()->create(['code' => 'QC-0012', 'name' => 'Rika Sucianti', 'phone' => '6281234567890']);
        Customer::query()->create(['code' => 'QC-0013', 'name' => 'Budi', 'phone' => '6281234567891']);
        $modem = Item::query()->create(['code' => 'MDM001', 'name' => 'MODEM ZTE F670L', 'tracks_serial' => true]);
        $cable = Item::query()->create(['code' => 'KBL001', 'name' => 'KABEL FO 1 CORE', 'unit' => 'meter']);

        $this->material(['customer_code' => 'QC-0012', 'item_id' => $modem->id, 'serial_number' => 'ZTE-A', 'mac' => 'F42D06F5757C', 'technician' => 'Dian']);
        $this->material(['customer_code' => 'QC-0012', 'item_id' => $modem->id, 'serial_number' => 'ZTE-OLD', 'removed_at' => now(), 'removed_reason' => 'Rusak']);
        $this->material(['customer_code' => 'QC-0012', 'item_id' => $cable->id, 'item_name' => 'KABEL FO 1 CORE', 'quantity' => 75]);
        $this->material(['customer_code' => 'QC-0013', 'item_id' => $modem->id, 'serial_number' => 'ZTE-B']);
    }

    private function material(array $attributes): CustomerMaterial
    {
        return CustomerMaterial::query()->create(array_merge([
            'item_name' => 'MODEM ZTE F670L',
            'quantity' => 1,
            'installed_at' => today(),
        ], $attributes));
    }

    private function api(): self
    {
        return $this->withToken(self::TOKEN);
    }

    public function test_it_needs_a_token(): void
    {
        foreach (['/api/v1/devices', '/api/v1/devices/ZTE-A', '/api/v1/customers/QC-0012/devices'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_it_lists_the_devices_at_customers(): void
    {
        $this->api()->getJson('/api/v1/devices')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.serial_number', 'ZTE-A')
            ->assertJsonPath('data.0.mac', 'F4:2D:06:F5:75:7C')
            ->assertJsonPath('data.0.item', ['code' => 'MDM001', 'name' => 'MODEM ZTE F670L'])
            ->assertJsonPath('data.0.customer', ['id' => 'QC-0012', 'name' => 'Rika Sucianti'])
            ->assertJsonPath('data.0.technician', 'Dian')
            ->assertJsonPath('data.0.is_installed', true);

        $this->api()->getJson('/api/v1/devices?status=all')->assertJsonPath('meta.total', 3);
        $this->api()->getJson('/api/v1/devices?status=removed')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.removed_reason', 'Rusak');
        $this->api()->getJson('/api/v1/devices?customer_id=qc-0013')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.serial_number', 'ZTE-B');
        $this->api()->getJson('/api/v1/devices?q=zte-b')->assertJsonPath('meta.total', 1);
        $this->api()->getJson('/api/v1/devices?q=f4:2d:06')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.serial_number', 'ZTE-A');
        $this->api()->getJson('/api/v1/devices?updated_since='.urlencode(now()->addMinute()->toIso8601String()))->assertJsonPath('meta.total', 0);
        $this->api()->getJson('/api/v1/devices?status=bukan')->assertUnprocessable();
    }

    public function test_it_finds_the_customer_of_an_sn(): void
    {
        $this->api()->getJson('/api/v1/devices/zte-a')
            ->assertOk()
            ->assertJsonPath('data.customer.id', 'QC-0012')
            ->assertJsonPath('data.is_installed', true);

        // Taken off and not installed anywhere since: the last customer it was at.
        $this->api()->getJson('/api/v1/devices/ZTE-OLD')
            ->assertOk()
            ->assertJsonPath('data.is_installed', false)
            ->assertJsonPath('data.customer.name', 'Rika Sucianti');

        $this->api()->getJson('/api/v1/devices/TIDAK-ADA')->assertNotFound();
    }

    public function test_it_lists_one_customers_devices(): void
    {
        $this->api()->getJson('/api/v1/customers/qc-0012/devices')
            ->assertOk()
            ->assertJsonPath('customer', ['id' => 'QC-0012', 'name' => 'Rika Sucianti'])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.serial_number', 'ZTE-A');

        $this->api()->getJson('/api/v1/customers/QC-0012/devices?include_removed=1')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.serial_number', 'ZTE-OLD');

        $this->api()->getJson('/api/v1/customers/TIDAK-ADA/devices')->assertNotFound();
    }
}
