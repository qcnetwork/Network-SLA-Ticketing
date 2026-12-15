<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The PSB node first called Tanya-tanya is Lengkapi Data Calon Customer: orders already in it keep their place.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('PSB_TANYA', 'PSB_LENGKAPI_DATA');
    }

    public function down(): void
    {
        $this->rename('PSB_LENGKAPI_DATA', 'PSB_TANYA');
    }

    private function rename(string $from, string $to): void
    {
        DB::table('tickets')->where('status', $from)->update(['status' => $to]);
        DB::table('ticket_histories')->where('from_status', $from)->update(['from_status' => $to]);
        DB::table('ticket_histories')->where('to_status', $from)->update(['to_status' => $to]);
        DB::table('ticket_histories')->where('action', $from)->update(['action' => $to]);
    }
};
