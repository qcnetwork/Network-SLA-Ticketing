<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\CustomerMaterial;
use App\Models\CustomerMaterialLog;
use App\Models\UnassignedOnu;
use App\Services\OnuImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class UnassignedOnuTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '/gudang/pelanggan/sn-tanpa-pelanggan';

    private function onu(string $sn, string $name, array $more = []): UnassignedOnu
    {
        return UnassignedOnu::query()->create(['serial_number' => $sn, 'name' => $name, 'olt' => 'ZTE_CONTOH', 'pon' => '1/2/1', 'onu_number' => '7', 'status' => 'working', 'online' => true, 'brand' => 'ZTE'] + $more);
    }

    private function customer(string $code, string $name, ?string $address = null): Customer
    {
        return Customer::query()->create(['code' => $code, 'name' => $name, 'phone' => '', 'address' => $address]);
    }

    public function test_helpdesk_pairs_an_sn_with_a_candidate_and_it_leaves_the_list(): void
    {
        $this->customer('2026.10', 'Hasan Basri Contohsari', 'Contohsari');
        $onu = $this->onu('ZTEGC0000001', 'KhasanBisriContohsari');
        $user = $this->userWithRole(Role::HELPDESK);

        $this->actingAs($user)->get(self::PAGE)->assertOk()->assertSee('KhasanBisriContohsari')->assertSee('Hasan Basri Contohsari');
        $this->get('/gudang/pelanggan')->assertOk()->assertSee('1 SN terpakai belum punya pelanggan');
        $this->post(self::PAGE."/{$onu->id}/pasangkan", ['customer_code' => '2026.10'])->assertSessionHasNoErrors();

        $material = CustomerMaterial::query()->sole();
        $this->assertSame(['2026.10', 'ZTEGC0000001'], [$material->customer_code, $material->serial_number]);
        $this->assertSame($user->id, CustomerMaterialLog::query()->sole()->user_id);
        $this->get(self::PAGE)->assertDontSee('KhasanBisriContohsari');

        // The same SN a second time, as from a page left open.
        $this->post(self::PAGE."/{$onu->id}/pasangkan", ['customer_code' => '2026.10', 'allow_second' => 1])->assertSessionHasErrors('customer_code');
        // Taken off the wrong customer, it is waiting again.
        $material->update(['removed_at' => now()]);
        $this->get(self::PAGE)->assertSee('KhasanBisriContohsari');
    }

    public function test_a_second_modem_needs_to_be_meant_and_an_unknown_id_is_refused(): void
    {
        $this->customer('C1', 'Andi Desa');
        $first = $this->onu('ZTEGC0000001', 'Andi Desa');
        $second = $this->onu('ZTEGC0000002', 'Andi Desa');
        $this->actingAs($this->userWithRole(Role::GUDANG))->post(self::PAGE."/{$first->id}/pasangkan", ['customer_code' => 'c1'])->assertSessionHasNoErrors();

        $this->get(self::PAGE)->assertSee('Sudah punya SN');
        $this->getJson(self::PAGE.'/cari?q=andi')->assertOk()->assertJsonPath('0.serials', 'ZTEGC0000001');
        $this->post(self::PAGE."/{$second->id}/pasangkan", ['customer_code' => 'C1'])->assertSessionHasErrors('customer_code');
        $this->post(self::PAGE."/{$second->id}/pasangkan", ['customer_code' => 'TIDAK-ADA'])->assertSessionHasErrors('customer_code');
        $this->assertSame(1, CustomerMaterial::query()->count());
        $this->post(self::PAGE."/{$second->id}/pasangkan", ['customer_code' => 'C1', 'allow_second' => 1])->assertSessionHasNoErrors();
        $this->assertSame(2, CustomerMaterial::query()->count());
    }

    public function test_an_sn_can_be_set_aside_and_brought_back_and_technicians_are_kept_out(): void
    {
        $onu = $this->onu('ZTEGC0000001', 'Entah Siapa');
        $this->actingAs($this->userWithRole(Role::HELPDESK))->post(self::PAGE."/{$onu->id}/lewati");
        $this->get(self::PAGE)->assertDontSee('Entah Siapa');
        $this->get(self::PAGE.'?ignored=1')->assertSee('Entah Siapa');
        $this->post(self::PAGE."/{$onu->id}/lewati");
        $this->get(self::PAGE)->assertSee('Entah Siapa');

        $this->actingAs($this->userWithRole(Role::TEKNISI))->get(self::PAGE)->assertForbidden();
        $this->post(self::PAGE."/{$onu->id}/pasangkan", ['customer_code' => 'C1'])->assertForbidden();
    }

    public function test_the_matching_result_fills_the_list_and_can_leave_customers_alone(): void
    {
        $this->customer('C1', 'Andi Desa');
        $this->customer('C2', 'Siti Desa');
        $this->customer('C3', 'Joko Desa');
        $book = new Spreadsheet;
        $tail = ['OLT', 'PON', 'No ONU', 'Status', 'Merk'];
        $port = ['ZTE_CONTOH', '1/2/1', '7', 'working', 'ZTE'];
        $book->getActiveSheet()->setTitle('Yakin')->fromArray([['ID Pelanggan', 'Nama', 'SN', ...$tail], ['C1', 'Andi', 'ZTEGC0000001', ...$port]]);
        $book->createSheet()->setTitle('Ragu')->fromArray([['Benar? (isi YA)', 'SN', 'Nama', 'ID Pelanggan Saran', 'Kenapa Ragu', ...$tail],
            ['ya', 'ZTEGC0000002', 'Siti', 'C2', 'Nama umum', ...$port], ['', 'ZTEGC0000003', 'Joko', 'C3', 'Nama umum', ...$port]]);
        $book->createSheet()->setTitle('Tidak Ketemu')->fromArray([['SN', 'Nama', ...$tail], ['ZTEGC0000004', 'Entah', ...$port]]);
        $path = tempnam(sys_get_temp_dir(), 'hasil').'.xlsx';
        (new Xlsx($book))->save($path);

        app(OnuImport::class)->import($path, listOnly: true);
        $this->assertSame(0, CustomerMaterial::query()->count());
        $this->assertSame(['ZTEGC0000003' => 'C3', 'ZTEGC0000004' => null], UnassignedOnu::query()->orderBy('serial_number')->pluck('suggested_code', 'serial_number')->all());

        UnassignedOnu::query()->where('serial_number', 'ZTEGC0000004')->update(['ignored_at' => now()]);
        app(OnuImport::class)->import($path);
        $this->assertSame(['C1' => 'ZTEGC0000001', 'C2' => 'ZTEGC0000002'], CustomerMaterial::query()->orderBy('customer_code')->pluck('serial_number', 'customer_code')->all());
        $this->assertSame(2, UnassignedOnu::query()->count());
        $this->assertSame(1, UnassignedOnu::query()->whereNotNull('ignored_at')->count());
    }

    public function test_a_checked_id_that_has_another_sn_already_is_left_to_pair_by_hand(): void
    {
        $this->customer('C1', 'Andi Desa');
        CustomerMaterial::query()->create(['customer_code' => 'C1', 'item_name' => 'Modem', 'serial_number' => 'ZTEGC0000009', 'quantity' => 1, 'installed_at' => today()]);
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([['ID Pelanggan', 'Nama', 'SN', 'OLT', 'PON', 'No ONU', 'Status', 'Merk'], ['C1', 'Andi Desa', 'ZTEGC0000001', 'ZTE_CONTOH', '1/2/1', '7', 'working', 'ZTE']]);
        $path = tempnam(sys_get_temp_dir(), 'hasil').'.xlsx';
        (new Xlsx($book))->save($path);

        $this->assertSame(0, app(OnuImport::class)->import($path)['imported']);
        $this->assertSame(1, CustomerMaterial::query()->count());
        $this->assertSame('ZTEGC0000001', UnassignedOnu::query()->sole()->serial_number);
    }
}
