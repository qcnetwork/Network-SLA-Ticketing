<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every gamas a ticket has been part of. A ticket whose gamas ended can be hit by another outage later,
 * so it may join a new gamas while the old one keeps listing it. tickets.incident_id stays the latest one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incident_ticket', function (Blueprint $table) {
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['incident_id', 'ticket_id']);
            $table->index('ticket_id');
        });

        DB::table('tickets')->whereNotNull('incident_id')->orderBy('id')
            ->select(['id', 'incident_id', 'created_at', 'updated_at'])
            ->chunk(500, fn ($tickets) => DB::table('incident_ticket')->insert($tickets->map(fn ($ticket) => [
                'incident_id' => $ticket->incident_id,
                'ticket_id' => $ticket->id,
                'created_at' => $ticket->created_at,
                'updated_at' => $ticket->updated_at,
            ])->all()));
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_ticket');
    }
};
