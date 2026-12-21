<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\SerialUnit;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ModemSheetSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SupplierTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://script.google.com/macros/s/AKfyMODEM123/exec';

    private User $warehouse;

    private User $technician;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = $this->userWithRole(Role::GUDANG);
        $this->technician = $this->userWithRole(Role::TEKNISI, ['name' => 'Tim Rasyid']);
        $modems = ItemCategory::query()->firstOrCreate(['name' => 'Modem / ONT'], ['requires_serial' => true]);
        $routers = ItemCategory::query()->firstOrCreate(['name' => 'Router & Mikrotik'], ['requires_serial' => true]);
        Item::query()->create(['code' => 'MDM031', 'name' => 'FIBERHOME HG6145D2', 'tracks_serial' => true, 'item_category_id' => $modems->id]);
        Item::query()->create(['code' => 'RTR001', 'name' => 'MIKROTIK HAP LITE', 'tracks_serial' => true, 'item_category_id' => $routers->id]);
    }

    private function receive(string $item, array $serials, array $supplier, ?string $notes = null)
    {
        return $this->actingAs($this->warehouse)->post('/gudang/masuk-sn', [
            'item' => $item, 'serials' => array_map(fn ($sn) => ['sn' => $sn], $serials), 'notes' => $notes, ...$supplier,
        ]);
    }

    public function test_a_scanned_batch_keeps_its_shop_and_note_wherever_the_units_go(): void
    {
        $this->receive('MDM031', ['SN-A'], [])->assertSessionHasErrors('supplier');
        $this->receive('MDM031', ['SN-A'], ['supplier' => 'baru'])->assertSessionHasErrors('supplier_name');
        $this->assertSame(0, SerialUnit::query()->count());

        $this->receive('MDM031', ['SN-A', 'SN-B'], ['supplier' => 'baru', 'supplier_name' => '  Toko  Sinar Jaya '], 'Nota 0123')
            ->assertSessionHasNoErrors()->assertSessionHas('success', '2 unit MDM031 masuk Gudang Utama · dari Toko Sinar Jaya');
        $shop = Supplier::query()->sole();
        $this->assertSame('Toko Sinar Jaya', $shop->name);

        // The same shop typed again in another case is not a second shop.
        $this->receive('RTR001', ['RT-1'], ['supplier' => 'baru', 'supplier_name' => 'toko sinar jaya'])->assertSessionHasNoErrors();
        $this->assertSame(1, Supplier::query()->count());
        $this->receive('MDM031', ['SN-C'], ['supplier' => (string) $shop->id])->assertSessionHasNoErrors();

        $unit = SerialUnit::query()->where('serial_number', 'SN-A')->sole();
        $this->assertSame($shop->id, $unit->supplier_id);
        $this->assertSame('Nota 0123', $unit->purchase_note);
        $this->assertSame(today()->toDateString(), $unit->received_at->toDateString());

        // Sent out to a technician, it still says where it was bought.
        $this->post('/gudang/kirim-sn', ['technician_id' => $this->technician->id, 'serials' => [['sn' => 'SN-A']]])->assertSessionHasNoErrors();
        $this->assertSame($shop->id, $unit->refresh()->supplier_id);
        $this->get("/gudang/unit/{$unit->id}")->assertOk()->assertSee('Toko Sinar Jaya')->assertSee('Nota 0123');

        // Cari SN by shop, and by the shop's name.
        $this->get("/gudang/tracking?toko={$shop->id}")->assertOk()->assertSee('SN-A')->assertSee('SN-C')->assertSee('RT-1');
        $this->get('/gudang/tracking?q=sinar')->assertOk()->assertSee('SN-B');
        $this->get('/gudang/tracking?toko=tanpa')->assertOk()->assertDontSee('SN-B');

        // A switched-off shop cannot be picked any more.
        $shop->update(['active' => false]);
        $this->receive('MDM031', ['SN-D'], ['supplier' => (string) $shop->id])->assertSessionHasErrors('supplier');
    }

    public function test_the_shop_of_an_older_unit_can_be_filled_in_or_corrected(): void
    {
        $old = SerialUnit::query()->create(['item_id' => Item::query()->where('code', 'MDM031')->value('id'), 'serial_number' => 'OLD-1']);
        $this->actingAs($this->warehouse)->get("/gudang/unit/{$old->id}")->assertOk()->assertSee('Belum dicatat');
        $this->get('/gudang/toko')->assertOk()->assertSee('1 unit');

        $this->put("/gudang/unit/{$old->id}/toko", ['supplier' => 'baru', 'supplier_name' => 'Toko B', 'purchase_note' => 'beli 2025'])->assertSessionHasNoErrors();
        $this->assertSame('Toko B', $old->refresh()->supplier->name);
        $this->assertSame('beli 2025', $old->purchase_note);

        $this->actingAs($this->technician)->put("/gudang/unit/{$old->id}/toko", ['supplier' => 'baru', 'supplier_name' => 'X'])->assertForbidden();
    }

    public function test_the_warehouse_keeps_the_list_of_shops(): void
    {
        $this->actingAs($this->warehouse)->post('/gudang/toko', ['name' => 'Toko A', 'phone' => '0812'])->assertSessionHasNoErrors();
        $this->post('/gudang/toko', ['name' => 'toko a'])->assertSessionHasErrors('name');
        $shop = Supplier::query()->sole();
        $this->get('/gudang/toko')->assertOk()->assertSee('Toko A')->assertSee('0812');
        $this->get('/gudang')->assertOk()->assertSee('Toko A');

        $this->put("/gudang/toko/{$shop->id}", ['name' => 'Toko A Baru', 'active' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($shop->refresh()->active);
        $this->assertSame('Toko A Baru', $shop->name);

        $this->actingAs($this->technician)->get('/gudang/toko')->assertForbidden();
    }

    public function test_only_modems_go_to_the_modem_sheet_on_their_shops_tab_and_follow_each_move(): void
    {
        Http::fake([self::URL => Http::response(['ok' => true])]);
        $this->receive('MDM031', ['SN-A', 'SN-B'], ['supplier' => 'baru', 'supplier_name' => 'Toko A'], 'Nota 1');
        $this->receive('RTR001', ['RT-1'], ['supplier' => 'baru', 'supplier_name' => 'Toko A']);
        $sync = app(ModemSheetSync::class);

        // Not set up: nothing is sent, and the modems wait.
        $this->assertSame(0, $sync->push());
        Http::assertNothingSent();

        Setting::write(['modem_sheets_url' => self::URL, 'modem_sheets_secret' => 'rahasia']);
        $this->assertSame(2, $sync->pendingCount());
        $this->assertSame(2, $sync->push());
        Http::assertSent(fn (Request $request) => $request['secret'] === 'rahasia'
            && count($request['units']) === 2
            && $request['units'][0]['toko'] === 'Toko A' && $request['units'][0]['sn'] === 'SN-A' && $request['units'][0]['catatan'] === 'Nota 1'
            && $request['units'][0]['status'] === 'Di Gudang Utama' && $request['units'][0]['tipe'] === 'FIBERHOME HG6145D2');
        $this->assertSame(0, $sync->push());
        Http::assertSentCount(1);

        // Sent to a technician: that row goes again, right after the page, with where it is now.
        $this->actingAs($this->warehouse)->post('/gudang/kirim-sn', ['technician_id' => $this->technician->id, 'serials' => [['sn' => 'SN-B']]])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $request) => count($request['units'] ?? []) === 1
            && $request['units'][0]['sn'] === 'SN-B' && $request['units'][0]['status'] === 'Dipegang teknisi' && $request['units'][0]['teknisi'] === 'Tim Rasyid');
        $this->assertSame(0, $sync->pendingCount());

        // A renamed shop moves its rows to the new tab.
        $shop = Supplier::query()->sole();
        $this->put("/gudang/toko/{$shop->id}", ['name' => 'Toko A: Pusat', 'active' => '1'])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $request) => count($request['units'] ?? []) === 2 && $request['units'][1]['toko'] === 'Toko A Pusat');
        $this->assertSame(0, $sync->pendingCount());
        $this->assertSame('Toko A Pusat', ModemSheetSync::tabName($shop->refresh()));
        $this->assertSame(Supplier::NO_SUPPLIER, ModemSheetSync::tabName(null));
    }

    public function test_a_failed_send_waits_for_the_next_try(): void
    {
        Setting::write(['modem_sheets_url' => self::URL, 'modem_sheets_secret' => 'salah']);
        Http::fake([self::URL => Http::response(['ok' => false, 'error' => 'Kode rahasia tidak cocok'])]);
        $this->receive('MDM031', ['SN-A'], ['supplier' => 'baru', 'supplier_name' => 'Toko A']);

        $this->assertSame(0, app(ModemSheetSync::class)->push());
        $this->artisan('inventory:sync-modem-sheet')->expectsOutputToContain('1 belum')->assertFailed();
    }

    public function test_the_supervisor_sets_up_a_separate_modem_sheet(): void
    {
        $spv = $this->userWithRole(Role::SPV);
        Setting::write(['sheets_url' => 'https://script.google.com/macros/s/AKfyGUDANG/exec']);
        $this->receive('MDM031', ['SN-A'], ['supplier' => 'baru', 'supplier_name' => 'Toko A']);

        $this->actingAs($spv)->put('/settings/modem-sheets', ['modem_sheets_url' => 'https://contoh.com/hook'])->assertSessionHasErrors('modem_sheets_url');
        $this->put('/settings/modem-sheets', ['modem_sheets_url' => 'https://script.google.com/macros/s/AKfyGUDANG/exec'])->assertSessionHasErrors('modem_sheets_url');
        $this->put('/settings/modem-sheets', ['modem_sheets_url' => self::URL])->assertSessionHasNoErrors();
        $this->assertSame(40, strlen((string) Setting::read('modem_sheets_secret')));
        $this->get('/settings')->assertOk()->assertSee(Setting::read('modem_sheets_secret'))->assertSee('1 modem belum terkirim');

        Http::fake([self::URL => Http::response(['ok' => true])]);
        $this->post('/settings/modem-sheets-sync')->assertSessionHasNoErrors()->assertSessionHas('success', 'Spreadsheet Modem tersambung, 1 modem terkirim.');
        Http::assertSent(fn (Request $request) => $request['ping'] ?? false);
        $this->assertSame(0, app(ModemSheetSync::class)->pendingCount());

        $this->actingAs($this->warehouse)->put('/settings/modem-sheets', ['modem_sheets_url' => self::URL])->assertForbidden();
    }
}
