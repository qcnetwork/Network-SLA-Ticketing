<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The warehouse may correct what a technician reported about a removed device (which item it is, its SN):
 * who did so last, and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('removed_devices', function (Blueprint $table) {
            $table->foreignId('revised_by')->nullable()->after('checked_by')->constrained('users')->nullOnDelete();
            $table->timestamp('revised_at')->nullable()->after('revised_by');
        });
    }

    public function down(): void
    {
        Schema::table('removed_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('revised_by');
            $table->dropColumn('revised_at');
        });
    }
};
