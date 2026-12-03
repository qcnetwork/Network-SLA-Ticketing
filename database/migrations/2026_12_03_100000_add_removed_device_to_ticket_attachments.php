<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photos of a device taken off a customer, attached to that device so the warehouse sees them when it
 * receives and checks it (they also show in the ticket's repair resume).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_attachments', function (Blueprint $table) {
            $table->foreignId('removed_device_id')->nullable()->after('ticket_history_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ticket_attachments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('removed_device_id');
        });
    }
};
