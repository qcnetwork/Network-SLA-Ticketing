<?php

namespace App\Console\Commands;

use App\Services\NetaWebhook;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('neta:deliver')]
#[Description('Kirim (ulang) kejadian tiket yang belum diterima bot NETA')]
class DeliverNetaEvents extends Command
{
    public function handle(NetaWebhook $neta): int
    {
        if (! $neta->enabled()) {
            $this->warn('NETA_WEBHOOK_URL / NETA_WEBHOOK_SECRET belum diisi, tidak ada yang dikirim.');

            return self::SUCCESS;
        }
        $this->info("{$neta->deliverDue()} kejadian terkirim ke NETA.");

        return self::SUCCESS;
    }
}
