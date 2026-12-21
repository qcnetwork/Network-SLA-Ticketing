<?php

namespace App\Console\Commands;

use App\Services\ModemSheetSync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('inventory:sync-modem-sheet {--full : Kirim ulang semua modem, bukan hanya yang berubah}')]
#[Description('Kirim data SN modem yang berubah ke Spreadsheet Modem (satu tab per toko asal)')]
class SyncModemSheet extends Command
{
    public function handle(ModemSheetSync $sync): int
    {
        if (! $sync->enabled()) {
            $this->warn('Spreadsheet Modem belum diatur (Pengaturan → Spreadsheet Modem).');

            return self::SUCCESS;
        }
        if ($this->option('full')) {
            $sync->resendAll();
        }

        $sent = $sync->push();
        $left = $sync->pendingCount();
        $this->info("{$sent} modem terkirim".($left ? ", {$left} belum (dicoba lagi nanti, lihat log)" : '').'.');

        return $left ? self::FAILURE : self::SUCCESS;
    }
}
