<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SNs in use on the OLTs whose customer could not be told from the OLT's typed name. They are paired by hand,
 * bit by bit; an SN leaves the list by itself once it is recorded at a customer (gudang_pelanggan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unassigned_onus', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number', 100)->unique();
            $table->string('name', 191);
            $table->string('olt', 50)->nullable()->index();
            $table->string('pon', 20)->nullable();
            $table->string('onu_number', 10)->nullable();
            $table->string('status', 30)->nullable();
            $table->boolean('online')->default(false);
            $table->string('brand', 50)->nullable();
            // The customer the matching pointed at, and why it was not sure.
            $table->string('suggested_code', 50)->nullable();
            $table->string('reason', 191)->nullable();
            $table->timestamp('ignored_at')->nullable();
            $table->foreignId('ignored_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unassigned_onus');
    }
};
