<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fiber cable bought by the roll. Whole rolls stay stacked, each with its own SN and length (a serial unit of the
 * roll item; rolls from before SNs are counted only); a roll the warehouse opens
 * becomes a cable_rolls row whose meters are the main warehouse's stock of the meter item, and every meter
 * that leaves or comes back is a piece on the roll it came from. Meters that belong to no roll (returned
 * leftovers, stock from before rolls were tracked) sit on one pool row per meter item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cable_rolls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('roll_item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignId('meter_item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignId('serial_unit_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('code', 60)->unique();
            $table->boolean('is_pool')->default(false);
            $table->unsignedInteger('length')->default(0);
            $table->integer('remaining')->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['meter_item_id', 'remaining']);
        });

        // How long one whole roll is, as received: rolls of one cable may differ.
        Schema::table('serial_units', function (Blueprint $table) {
            $table->unsignedInteger('length')->nullable()->after('mac');
        });

        Schema::create('cable_roll_pieces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cable_roll_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_movement_id')->nullable()->constrained()->nullOnDelete();
            $table->integer('quantity');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });

        // Meters already in the main warehouse came off rolls nobody tracked: they start on the pool.
        $main = DB::table('warehouses')->whereNull('user_id')->value('id');
        if (! $main) {
            return;
        }
        $rolls = DB::table('items')->whereNotNull('send_as_item_id')->where('tracks_serial', false)->where('send_ratio', '>', 0)
            ->orderBy('id')->get(['id', 'send_as_item_id']);
        foreach ($rolls->unique('send_as_item_id') as $roll) {
            $meters = (int) DB::table('stocks')->where('warehouse_id', $main)->where('item_id', $roll->send_as_item_id)->value('quantity');
            if ($meters === 0) {
                continue;
            }
            $code = DB::table('items')->where('id', $roll->send_as_item_id)->value('code');
            $now = now();
            $id = DB::table('cable_rolls')->insertGetId(['roll_item_id' => $roll->id, 'meter_item_id' => $roll->send_as_item_id,
                'code' => "{$code}-SISA", 'is_pool' => true, 'remaining' => $meters, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('cable_roll_pieces')->insert(['cable_roll_id' => $id, 'quantity' => $meters,
                'notes' => 'Stok bukaan awal (sebelum roll dicatat)', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cable_roll_pieces');
        Schema::dropIfExists('cable_rolls');
        Schema::table('serial_units', function (Blueprint $table) {
            $table->dropColumn('length');
        });
    }
};
