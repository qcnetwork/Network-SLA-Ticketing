<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A broken SN unit can also come out of stock (a new modem dead before it was installed), not only off a customer:
 * it joins the same parked-broken list, marked with where it was taken from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('removed_devices', function (Blueprint $table) {
            $table->string('source', 10)->default('CABUTAN')->after('id')->index();
            $table->foreignId('warehouse_id')->nullable()->after('source')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('removed_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('warehouse_id');
            $table->dropIndex(['source']);
            $table->dropColumn('source');
        });
    }
};
