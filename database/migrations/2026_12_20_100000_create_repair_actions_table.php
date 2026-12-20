<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a technician did on a repair visit (splice again, swap the modem), picked on the repair resume instead of
 * typed. Supervisors manage the list: under which complaint categories an action is offered first, the material
 * it usually takes, and whether it swaps a device that then comes back from the customer.
 * The resume keeps the names it was sent with on the ticket.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repair_actions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            // Complaint category names it is offered first for; none means it is only under "Tindakan lain".
            $table->json('ticket_categories')->nullable();
            // [{type: item|category, ref: item code or item category id, quantity}]
            $table->json('materials')->nullable();
            $table->boolean('replaces_device')->default(false);
            $table->timestamps();
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->json('repair_actions')->nullable()->after('technician_notes');
        });

        $this->seedDefaults();
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('repair_actions');
        });
        Schema::dropIfExists('repair_actions');
    }

    /**
     * A first list, matched to the categories and items this install already has; anything not found is left out.
     */
    private function seedDefaults(): void
    {
        $categories = DB::table('ticket_categories')->pluck('name');
        $only = fn (array $names) => array_values(array_filter($names, fn ($name) => $categories->contains($name)));
        $itemCategory = fn (string $name) => DB::table('item_categories')->where('name', $name)->value('id');
        $item = fn (string $like) => DB::table('items')->where('active', true)->where('name', 'like', $like)->orderBy('name')->value('code');
        // The one item if it is there, else its whole category so the technician picks the model.
        $material = function (?string $like, ?string $category, int $quantity = 1) use ($item, $itemCategory) {
            if ($like && ($code = $item($like))) {
                return ['type' => 'item', 'ref' => $code, 'quantity' => $quantity];
            }
            if ($category && ($id = $itemCategory($category))) {
                return ['type' => 'category', 'ref' => (string) $id, 'quantity' => $quantity];
            }

            return null;
        };

        // The app's first categories and the ones Supervisors added since; only those that exist are used.
        $fiber = ['LOS Merah / Kabel Putus', 'Redaman Bengkak', 'Jaringan tidak Stabil', 'Tidak ada koneksi Internet', 'Sinyal Lemot',
            'Internet Mati Total (LOS Hijau tapi RTO)', 'Internet Lambat / Ping Tinggi'];
        $modem = ['Router / Modem Rusak (Mati Total)', 'Pindah Modem', 'Tidak ada koneksi Internet', 'Jaringan tidak Stabil', 'Sinyal Lemot',
            'Internet Mati Total (LOS Hijau tapi RTO)', 'Internet Lambat / Ping Tinggi', 'WiFi Sering Putus / Jangkauan Sinyal'];
        $wifi = ['Jangkauan Sinyal pendek', 'Sinyal Lemot', 'Ganti Nama Wifi / Password', 'Wifi Tidak bisa terkoneksi ke salah satu Perangkat',
            'Batasi Perangkat yang Terhubung', 'Cek daftar perangkat terhubung', 'Tidak ada koneksi Internet', 'Jaringan tidak Stabil',
            'WiFi Sering Putus / Jangkauan Sinyal', 'Internet Lambat / Ping Tinggi'];

        $actions = [
            ['Splice ulang FO', $fiber, [], false],
            ['Ganti fast connector / barrel', $fiber, [$material('%CONNECTOR%', 'Fiber Optik & Pasif')], false],
            ['Ganti patch cord', $fiber, [$material('%PATCH%', 'Fiber Optik & Pasif')], false],
            ['Bersihkan konektor', ['LOS Merah / Kabel Putus', 'Redaman Bengkak', 'Sinyal Lemot'], [], false],
            ['Tarik ulang dropcore', [...$fiber, 'Kabel Nglamprah'], [$material(null, 'Kabel'), $material('%CLAMP%', null, 2)], false],
            ['Rapikan kabel / pasang clamp', ['Kabel Nglamprah', 'LOS Merah / Kabel Putus'], [$material('%CLAMP%', null, 2)], false],
            ['Ganti modem / ONT', $modem, [$material(null, 'Modem / ONT')], true],
            ['Ganti adaptor', ['Adaptor Rusak', 'Router / Modem Rusak (Mati Total)'], [$material('%ADAPTOR%', null)], true],
            ['Reset / konfigurasi ulang modem', [...$modem, ...$wifi], [], false],
            ['Pindah posisi modem', ['Pindah Modem', 'Jangkauan Sinyal pendek', 'WiFi Sering Putus / Jangkauan Sinyal'], [], false],
            ['Pasang router tambahan', ['Tambah Router ( Cabang )', 'Jangkauan Sinyal pendek', 'WiFi Sering Putus / Jangkauan Sinyal'], [$material(null, 'Router & Mikrotik')], false],
            ['Ganti router', ['Router / Modem Rusak (Mati Total)'], [$material(null, 'Router & Mikrotik')], true],
        ];

        $now = now();
        foreach ($actions as $index => [$name, $for, $materials, $replaces]) {
            DB::table('repair_actions')->insert([
                'name' => $name,
                'sort_order' => ($index + 1) * 10,
                'active' => true,
                'ticket_categories' => json_encode(array_values(array_unique($only($for)))),
                'materials' => json_encode(array_values(array_filter($materials))),
                'replaces_device' => $replaces,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
