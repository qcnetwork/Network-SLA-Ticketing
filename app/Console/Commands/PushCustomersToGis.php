<?php

namespace App\Console\Commands;

use App\Services\CustomerWebhook;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('customers:push-gis {--all : Kirim ulang semua pelanggan dari awal}')]
#[Description('Kirim pelanggan yang berubah ke aplikasi GIS (FTTH) lewat webhook')]
class PushCustomersToGis extends Command
{
    public function handle(CustomerWebhook $webhook): int
    {
        if (! $webhook->enabled()) {
            $this->warn('Webhook GIS belum diatur: isi CUSTOMER_WEBHOOK_URL dan CUSTOMER_WEBHOOK_SECRET di .env.');

            return self::SUCCESS;
        }

        $sent = $this->option('all') ? $webhook->resend() : $webhook->push();
        if ($sent === null) {
            $this->error('GIS tidak bisa dihubungi atau menolak kiriman. Detail ada di log; dicoba lagi otomatis.');

            return self::FAILURE;
        }
        $this->info("{$sent} pelanggan terkirim ke GIS.");

        return self::SUCCESS;
    }
}
