<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Services\TelegramService;
use App\Services\TicketWorkflowService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tickets:auto-close')]
#[Description('Tutup otomatis tiket yang tidak ada respon pelanggan 2 hari setelah diselesaikan, dan PSB yang 7 hari masih tanya-tanya')]
class AutoCloseUnconfirmedTickets extends Command
{
    public function handle(TicketWorkflowService $workflow, TelegramService $telegram): int
    {
        $closed = $workflow->autoCloseUnconfirmed();

        if ($closed->isNotEmpty()) {
            $telegram->send($telegram->autoClosedMessage($closed), ['action' => 'TUTUP_OTOMATIS']);
        }

        $inquiries = $workflow->autoCloseInquiries();
        if ($inquiries->isNotEmpty()) {
            $telegram->send(
                $telegram->autoClosedMessage($inquiries, 'calon pelanggan hanya tanya-tanya, '.Ticket::INQUIRY_TIMEOUT_DAYS.' hari tanpa kejelasan'),
                ['action' => 'PSB_TUTUP_OTOMATIS'],
            );
        }

        $this->info("{$closed->count()} tiket ditutup otomatis.");
        $this->info("{$inquiries->count()} PSB tanya-tanya ditutup otomatis.");

        return self::SUCCESS;
    }
}
