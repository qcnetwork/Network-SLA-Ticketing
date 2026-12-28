<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerMaterial;
use App\Models\CustomerMaterialLog;
use App\Services\OnuImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class OnuImportTest extends TestCase
{
    use RefreshDatabase;

    private function workbook(array $rows): string
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Semua ONU')->fromArray([
            ['OLT', 'PON', 'No ONU', 'Nama', 'SN', 'Deskripsi', 'Status', 'Redaman (dBm)', 'Merk'],
            ...array_map(fn ($i, $row) => ['ZTE_CONTOH', '1/2/1', $i + 1, $row[0], $row[1], '', $row[2] ?? 'working', -20, 'ZTE'], array_keys($rows), $rows),
        ]);
        $path = tempnam(sys_get_temp_dir(), 'onu').'.xlsx';
        (new Xlsx($book))->save($path);

        return $path;
    }

    private function customer(string $code, string $name): void
    {
        Customer::query()->create(['code' => $code, 'name' => $name, 'phone' => '']);
    }

    private function import(string $file, bool $dryRun = false): array
    {
        return app(OnuImport::class)->import($file, $dryRun);
    }

    public function test_only_a_name_that_is_exactly_one_customers_is_recorded(): void
    {
        $this->customer('2026.10', 'BUDI  CONTOH');
        $this->customer('C2', 'Muniah Desa');
        $this->customer('C3', 'Kembar Desa');
        $this->customer('C4', 'KEMBAR DESA');
        $file = $this->workbook([
            ['BudiContoh', 'ztegc0000001'],
            ['Warniah Desa', 'ZTEGC0000002'],
            ['Kembar Desa', 'ZTEGC0000003'],
            ['Budi Contoh', 'x'],
        ]);

        $this->assertSame(1, $this->import($file, dryRun: true)['imported']);
        $this->assertSame(0, CustomerMaterial::query()->count());

        $report = $this->import($file);
        $this->assertSame([1, 1, 2], [$report['imported'], $report['invalid'], count($report['review'])]);
        $material = CustomerMaterial::query()->sole();
        $this->assertSame(['2026.10', 'ZTEGC0000001'], [$material->customer_code, $material->serial_number]);
        $this->assertSame(1, CustomerMaterialLog::query()->count());

        $again = $this->import($file);
        $this->assertSame([0, 1], [$again['imported'], $again['already']]);
    }

    public function test_doubled_registrations_go_to_the_one_online_or_to_review(): void
    {
        $this->customer('C1', 'Andi Desa');
        $this->customer('C2', 'Siti Desa');
        $this->customer('C3', 'Joko Desa');
        $report = $this->import($this->workbook([
            ['Andi Desa', 'ZTEGC0000001', 'OffLine'],
            ['Siti Desa', 'ZTEGC0000001'],
            ['Joko Desa', 'ZTEGC0000002'],
            ['Joko Desa', 'ZTEGC0000003', 'LOS'],
            ['Andi Desa', 'ZTEGC0000004'],
            ['Orang Lain', 'ZTEGC0000004'],
        ]));

        $this->assertSame(['C2' => 'ZTEGC0000001', 'C3' => 'ZTEGC0000002'], CustomerMaterial::query()->orderBy('customer_code')->pluck('serial_number', 'customer_code')->all());
        $this->assertSame(1, $report['stale']);
        $this->assertCount(3, $report['review']);
    }

    public function test_the_checked_review_file_records_the_ids_filled_in(): void
    {
        $this->customer('2026.10', 'Shamsudin Karangcontoh');
        $this->customer('C2', 'Muniah Desa');
        $file = $this->workbook([['Samsudin Karangcontoh', 'ZTEGC0000001'], ['Warniah Desa', 'ZTEGC0000002']]);
        $review = sys_get_temp_dir().'/'.uniqid('cek').'.xlsx';

        $this->artisan('customers:import-onu', ['file' => $file, '--review' => $review])->assertSuccessful();
        $this->assertSame(0, CustomerMaterial::query()->count());
        $rows = IOFactory::load($review)->getActiveSheet()->toArray();
        // Close enough to suggest; the other is somebody else and is left for a person to decide.
        $this->assertSame(['2026.10', 'ZTEGC0000001'], [$rows[1][0], $rows[1][2]]);
        $this->assertEmpty($rows[2][0]);

        $this->artisan('customers:import-onu', ['file' => $review])->assertSuccessful();
        $this->assertSame(['2026.10' => 'ZTEGC0000001'], CustomerMaterial::query()->pluck('serial_number', 'customer_code')->all());
        $this->artisan('customers:import-onu', ['file' => $file, '--review' => $review])->assertFailed();
    }

    public function test_an_address_that_completes_the_name_is_suggested_only_when_it_points_at_one_customer(): void
    {
        foreach ([['C1', 'Jiman', 'Contohsari'], ['C2', 'Hasan Satu', 'Contohsari'], ['C3', 'Hasan Dua', 'Contohsari']] as [$code, $name, $address]) {
            Customer::query()->create(['code' => $code, 'name' => $name, 'phone' => '', 'address' => $address]);
        }
        $report = $this->import($this->workbook([['JimanContohsari', 'ZTEGC0000001'], ['Khasan Contohsari', 'ZTEGC0000002']]));

        $this->assertSame(0, $report['imported']);
        $this->assertSame(['ZTEGC0000001' => 'C1', 'ZTEGC0000002' => ''], array_column($report['review'], 'ID Pelanggan', 'SN'));
        $this->assertStringStartsWith('C1 | Jiman', $report['review'][0]['Kandidat 1']);
    }
}
