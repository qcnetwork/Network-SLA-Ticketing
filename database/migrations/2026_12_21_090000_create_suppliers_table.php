<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where SN-tracked stock was bought (Toko asal). Each unit keeps its shop and the batch note it came in with,
 * even after it is installed at a customer, so a faulty one can be taken back to the right shop.
 * The modem sheet (a separate Google Spreadsheet, one tab per shop) keeps one row per modem SN; a unit whose
 * row is out of date has modem_sheet_synced_at null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('phone', 30)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('notes', 255)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::table('serial_units', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->after('item_id')->constrained()->nullOnDelete();
            $table->string('purchase_note', 255)->nullable()->after('supplier_id');
            $table->timestamp('modem_sheet_synced_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('serial_units', function (Blueprint $table) {
            $table->dropIndex(['modem_sheet_synced_at']);
            $table->dropColumn(['purchase_note', 'modem_sheet_synced_at']);
            $table->dropConstrainedForeignId('supplier_id');
        });
        Schema::dropIfExists('suppliers');
    }
};
