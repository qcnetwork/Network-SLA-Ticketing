<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\StockMovementType;
use App\Models\CableRoll;
use App\Models\Item;
use App\Models\SerialUnit;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CableRollTest extends TestCase
{
    use RefreshDatabase;

    private User $warehouse;

    private User $technician;

    private Item $roll;

    private Item $meter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = $this->userWithRole(Role::GUDANG);
        $this->technician = $this->userWithRole(Role::TEKNISI, ['name' => 'Tim Baim']);
        $this->actingAs($this->warehouse)->post('/gudang/kabel/jenis', ['name' => 'Dropcore 1 core', 'roll_code' => 'drc-r', 'meter_code' => 'DRC-M', 'length' => 1000])
            ->assertSessionHasNoErrors();
        $this->roll = Item::query()->where('code', 'DRC-R')->sole();
        $this->meter = Item::query()->where('code', 'DRC-M')->sole();
    }

    private function held(Warehouse $warehouse, Item $item): int
    {
        return (int) Stock::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->value('quantity');
    }

    /** What every roll of the cable holds equals the main warehouse's meters, whatever moved them. */
    private function assertRollsMatchStock(): void
    {
        $this->assertSame($this->held(Warehouse::main(), $this->meter), (int) CableRoll::query()->where('meter_item_id', $this->meter->id)->sum('remaining'));
    }

    private function cut(array $data)
    {
        return $this->post('/gudang/kabel/potong', $data + ['roll' => $this->roll->id, 'technician_id' => $this->technician->id]);
    }

    private function receive(array $serials, int $length = 1000)
    {
        return $this->post('/gudang/kabel/masuk', ['supplier' => 'baru', 'supplier_name' => 'Toko Uji', 'roll' => $this->roll->id, 'serials' => implode("\n", $serials), 'length' => $length]);
    }

    private function unit(string $sn): SerialUnit
    {
        return SerialUnit::query()->where('serial_number', $sn)->sole();
    }

    public function test_a_new_cable_is_a_roll_item_with_an_sn_per_roll_handed_out_as_meters(): void
    {
        $this->assertSame('DROPCORE 1 CORE (ROLL)', $this->roll->name);
        $this->assertSame([$this->meter->id, 1000, 'roll', 'meter', true], [$this->roll->send_as_item_id, $this->roll->send_ratio, $this->roll->unit, $this->meter->unit, $this->roll->tracks_serial]);
        $this->post('/gudang/kabel/jenis', ['name' => 'X', 'roll_code' => 'DRC-R', 'meter_code' => 'DRC-M', 'length' => 1])->assertSessionHasErrors(['roll_code', 'meter_code']);

        $this->get('/gudang/kabel')->assertOk()->assertSee('DROPCORE 1 CORE')->assertSee('Belum ada roll yang dibuka');
        $this->actingAs($this->technician)->get('/gudang/kabel')->assertForbidden();
    }

    public function test_whole_rolls_stack_by_sn_until_one_is_opened_and_cut(): void
    {
        $this->post('/gudang/kabel/masuk', ['roll' => $this->roll->id, 'length' => 1000])->assertSessionHasErrors('serials');
        $this->receive(['roll-a', 'ROLL-B', 'ROLL-C'])->assertSessionHasNoErrors();
        $this->receive(['ROLL-D'], 500)->assertSessionHasNoErrors();
        $this->receive(['ROLL-A'])->assertSessionHasErrors('serials');
        $main = Warehouse::main();
        $own = Warehouse::of($this->technician);
        $this->assertSame(4, $this->held($main, $this->roll));
        $this->assertSame([1000, 500], [$this->unit('ROLL-A')->length, $this->unit('ROLL-D')->length]);
        $this->get('/gudang/kabel')->assertSee('3.500')->assertSee('Scan SN roll yang dipotong');

        // A cut needs the roll scanned; scanning whole roll D opens it, at its own length.
        $this->cut(['meters' => 200])->assertSessionHasErrors('sn');
        $this->cut(['meters' => 200, 'sn' => 'NOPE'])->assertSessionHasErrors('sn');
        $this->cut(['meters' => 200, 'sn' => 'roll-d', 'open_notes' => 'Merk Fiberhome'])->assertSessionHasNoErrors();
        $d = CableRoll::query()->where('code', 'ROLL-D')->sole();
        $this->assertSame([500, 300, 'Merk Fiberhome', $this->unit('ROLL-D')->id], [$d->length, $d->remaining, $d->notes, $d->serial_unit_id]);
        $this->assertNull($this->unit('ROLL-D')->warehouse_id);
        $this->assertSame(3, $this->held($main, $this->roll));
        $this->assertSame(300, $this->held($main, $this->meter));
        $this->assertSame(200, $this->held($own, $this->meter));
        $this->assertSame(2, StockMovement::query()->where('type', StockMovementType::BUKA_ROLL)->count());
        $this->get('/gudang/unit/'.$this->unit('ROLL-D')->id)->assertOk()->assertSee('Dibuka jadi meter');

        // Roll A opened on its own; a cut longer than D's rest takes the remainder from A.
        $this->post('/gudang/kabel/buka', ['roll' => $this->roll->id, 'sn' => 'ROLL-A'])->assertSessionHasNoErrors();
        $a = CableRoll::query()->where('code', 'ROLL-A')->sole();
        // Scanning an opened roll cuts from it.
        $this->cut(['meters' => 500, 'sn' => 'ROLL-D'])->assertSessionHasNoErrors();
        $this->assertSame([0, 800], [$d->fresh()->remaining, $a->fresh()->remaining]);
        $this->assertSame(700, $this->held($own, $this->meter));
        $this->assertRollsMatchStock();
        // An opened roll is no longer a whole roll to open.
        $this->post('/gudang/kabel/buka', ['roll' => $this->roll->id, 'sn' => 'ROLL-A'])->assertSessionHasErrors('sn');
        $this->cut(['meters' => 10, 'sn' => 'ROLL-D'])->assertSessionHasErrors('sn');

        $this->get('/gudang/kabel')->assertOk()->assertSee('ROLL-A')->assertSee('1 roll sudah habis');
        $this->get("/gudang/kabel/roll/{$d->id}")->assertOk()->assertSee('Merk Fiberhome')->assertSee('Tim Baim')->assertSee('-300');
        $this->put("/gudang/kabel/roll/{$a->id}", ['notes' => 'Sisa dari proyek'])->assertSessionHasNoErrors();
        $this->assertSame('Sisa dari proyek', $a->fresh()->notes);
    }

    public function test_cuts_need_cable_and_returns_or_adjustments_keep_the_rolls_in_step(): void
    {
        $this->cut(['meters' => 10, 'source' => 'baru'])->assertSessionHasErrors('roll');
        $this->receive(['SHORT-1'], 300)->assertSessionHasNoErrors();
        $this->post('/gudang/kabel/buka', ['roll' => $this->roll->id, 'sn' => 'SHORT-1', 'notes' => 'Roll pendek'])->assertSessionHasNoErrors();
        $opened = CableRoll::query()->where('is_pool', false)->sole();
        $this->assertSame(300, $opened->remaining);

        $this->cut(['meters' => 301, 'source' => (string) $opened->id])->assertSessionHasErrors('quantity');
        $this->cut(['meters' => 250, 'source' => (string) $opened->id, 'taken_by' => $this->warehouse->id])->assertSessionHasErrors('taken_by');
        $this->cut(['meters' => 250, 'source' => (string) $opened->id])->assertSessionHasNoErrors();

        // Leftover returned by the technician sits apart from any roll, and is cut last.
        $own = Warehouse::of($this->technician);
        $this->post("/gudang/{$own->id}/retur", ['item' => 'DRC-M', 'quantity' => 40])->assertSessionHasNoErrors();
        $pool = CableRoll::query()->where('is_pool', true)->sole();
        $this->assertSame(40, $pool->remaining);
        $this->cut(['meters' => 60, 'source' => (string) $opened->id])->assertSessionHasNoErrors();
        $this->assertSame([0, 30], [$opened->fresh()->remaining, $pool->fresh()->remaining]);
        $this->assertRollsMatchStock();

        $this->post('/gudang/adjust-stok', ['warehouse_id' => Warehouse::main()->id, 'item' => 'DRC-M', 'quantity' => 5, 'reason' => 'Hitung ulang'])->assertSessionHasNoErrors();
        $this->assertRollsMatchStock();
        $this->get("/gudang/kabel/roll/{$pool->id}")->assertOk()->assertSee('Sisa / retur (tanpa roll)');
    }

    public function test_a_whole_roll_sent_by_its_sn_gives_the_technician_its_own_length(): void
    {
        $this->receive(['ROLL-X', 'ROLL-Y'], 750)->assertSessionHasNoErrors();
        Item::query()->create(['code' => 'MDM001', 'name' => 'ONT', 'tracks_serial' => true]);
        $this->post('/gudang/masuk-sn', ['supplier' => 'baru', 'supplier_name' => 'Toko Uji', 'item' => 'MDM001', 'serials' => [['sn' => 'ONT-1']]])->assertSessionHasNoErrors();
        $send = fn (string $serials) => $this->post('/gudang/kabel/kirim', ['roll' => $this->roll->id, 'serials' => $serials, 'technician_id' => $this->technician->id]);

        $send("ROLL-X\nONT-1")->assertSessionHasErrors('serials');
        $send("ROLL-X\nNOPE")->assertSessionHasErrors('serials');
        $send('roll-x')->assertSessionHasNoErrors();
        // Through the stock page's SN send too.
        $this->post('/gudang/kirim-sn', ['technician_id' => $this->technician->id, 'serials' => [['sn' => 'ROLL-Y']]])->assertSessionHasNoErrors();

        $this->assertSame(1500, $this->held(Warehouse::of($this->technician), $this->meter));
        $roll = CableRoll::query()->where('code', 'ROLL-X')->sole();
        $this->assertSame([750, 0, $this->unit('ROLL-X')->id], [$roll->length, $roll->remaining, $roll->serial_unit_id]);
        $this->assertStringContainsString('Dikirim utuh ke Tim Baim', $roll->notes);
        $this->assertRollsMatchStock();
    }

    public function test_rolls_counted_before_sns_still_open_and_send(): void
    {
        $old = Item::query()->create(['code' => 'KBL001', 'name' => 'DROPCORE 1 ROLL', 'unit' => 'roll', 'send_as_item_id' => $this->meter->id, 'send_ratio' => 1000]);
        $this->post('/gudang/kabel/masuk', ['roll' => $old->id, 'count' => 3, 'length' => 1000])->assertSessionHasNoErrors();
        $this->post('/gudang/kabel/potong', ['roll' => $old->id, 'technician_id' => $this->technician->id, 'meters' => 100, 'source' => 'baru'])->assertSessionHasNoErrors();
        $this->post('/gudang/kirim', ['item' => 'KBL001', 'quantity' => 1, 'technician_id' => $this->technician->id])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->held(Warehouse::main(), $old));
        $this->assertSame(1100, $this->held(Warehouse::of($this->technician), $this->meter));
        $this->assertSame(['KBL001-001', 'KBL001-002'], CableRoll::query()->where('roll_item_id', $old->id)->orderBy('id')->pluck('code')->all());
        $this->assertRollsMatchStock();
    }
}
