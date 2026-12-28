<?php

namespace App\Console\Commands;

use App\Services\OnuImport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

#[Signature('customers:import-onu
    {file : Path file "SN ALL OLT ZTE.xlsx", atau file cek nama yang kolom ID Pelanggan-nya sudah diperiksa}
    {--dry-run : Hanya tampilkan hasilnya tanpa menyimpan}
    {--list-only : Hanya isi daftar SN Tanpa Pelanggan untuk dipasangkan manual, tanpa mencatat SN di pelanggan}
    {--review= : Tulis baris yang perlu dicek ke file .xlsx ini}
    {--date= : Tanggal data OLT diambil (YYYY-MM-DD), dicatat sebagai tanggal pasang; default hari ini}')]
#[Description('Import SN modem dari data OLT ke Gudang Pelanggan, dicocokkan lewat nama')]
class ImportOnuSerials extends Command
{
    public function handle(OnuImport $import): int
    {
        $file = $this->argument('file');
        if (! is_file($file)) {
            $this->error("File tidak ditemukan: {$file}");

            return self::FAILURE;
        }
        $output = $this->option('review');
        if ($output && file_exists($output)) {
            $this->error("File {$output} sudah ada, pakai nama lain supaya hasil cek tidak tertimpa.");

            return self::FAILURE;
        }
        ini_set('memory_limit', '1024M');

        $dryRun = (bool) $this->option('dry-run');
        $this->info(($dryRun ? '[DRY RUN] ' : '').'Membaca '.basename($file).'...');
        $report = $import->import($file, $dryRun, $this->option('date') ? Carbon::parse($this->option('date')) : null, (bool) $this->option('list-only'));

        $this->table(['Hasil', 'Jumlah'], [
            ['Baris di file', $report['rows']],
            ['SN tidak valid (dilewati)', $report['invalid']],
            ['Registrasi dobel dari SN yang sama (dilewati)', $report['stale']],
            ['SN sudah tercatat di pelanggan', $report['already']],
            ...($report['reviewed'] ? [['ID Pelanggan kosong (dilewati)', $report['empty']]] : []),
            [$dryRun ? 'SN akan diimport' : 'SN diimport', $report['imported']],
            ['Masuk daftar SN Tanpa Pelanggan', $report['listed']],
            ['Perlu dicek', count($report['review'])],
            ...collect($report['review'])->countBy(fn ($row) => preg_replace('/(SN|pelanggan|ID Pelanggan) \S*\d\S*/', '$1 ...', $row['Alasan']))
                ->sortDesc()->map(fn ($count, $reason) => ["  · {$reason}", $count])->values(),
            ['  → ID sudah diisikan sebagai saran', collect($report['review'])->where('ID Pelanggan', '!=', '')->count()],
        ]);
        if ($output && $report['review']) {
            $import->writeReview($report['review'], $output);
            $this->info("Daftar cek ditulis ke {$output}");
        }
        $this->info($dryRun ? 'Dry run selesai, tidak ada yang disimpan.' : 'Import selesai.');

        return self::SUCCESS;
    }
}
