<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each customer keeps the modem / ONT last recorded on their tickets, so the next ticket starts with it.
 * Existing customers take it from their latest ticket that has one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('modem', 100)->nullable()->after('address');
        });

        $latest = [];
        DB::table('tickets')->whereNotNull('modem')->where('modem', '!=', '')->whereNotNull('customer_id')
            ->orderBy('id')->select(['id', 'customer_id', 'modem'])
            ->chunk(1000, function ($tickets) use (&$latest) {
                foreach ($tickets as $ticket) {
                    $latest[mb_strtolower(trim($ticket->customer_id))] = $ticket->modem;
                }
            });

        DB::table('customers')->select(['id', 'code'])->orderBy('id')->chunk(1000, function ($customers) use ($latest) {
            foreach ($customers as $customer) {
                if ($modem = $latest[mb_strtolower(trim($customer->code))] ?? null) {
                    DB::table('customers')->where('id', $customer->id)->update(['modem' => $modem]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('modem');
        });
    }
};
