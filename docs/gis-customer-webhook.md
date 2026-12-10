# Sinkron Data Pelanggan: Ticketing → GIS

Ticketing adalah **pusat data pelanggan**. Nama, WA, alamat, dan titik koordinat hanya diubah di Ticketing.
GIS menyimpan salinannya dan hanya mengisi posisi jaringan (OLT, ODC, ODP, port) lewat API Ticketing.

```
           (1) pelanggan dibuat/diubah            (2) webhook langsung
 CS/HD ──▶ Ticketing ─────────────────────────────▶ GIS  (upsert ke tabel pelanggan GIS)
              ▲                                      │
              └──── PATCH /api/v1/customers/{id}/network (OLT/ODC/ODP/port) ◀──┘
```

- Setiap perubahan dikirim setelah halaman Ticketing selesai dimuat. Kalau GIS sedang mati, Ticketing
  mengirim ulang otomatis tiap menit sampai berhasil (perlu `schedule:run` tiap menit di server).
- Pelanggan yang sama bisa terkirim lebih dari sekali. Karena itu GIS **wajib upsert berdasarkan ID pelanggan**.
- Isian OLT/ODC/ODP dari GIS juga ikut terkirim balik lewat webhook. GIS cukup menyimpannya, **jangan**
  memanggil API Ticketing lagi saat menerima webhook (supaya tidak saling memantul).

## 1. Pengaturan di Ticketing (`.env`)

```
CUSTOMER_WEBHOOK_URL=http://gis.local/api/ticketing/customers   # alamat GIS di VM yang sama
CUSTOMER_WEBHOOK_SECRET=<openssl rand -hex 32>
CUSTOMER_API_WRITE_TOKENS=<token untuk GIS mengisi OLT/ODP>
```

Lalu `php artisan config:clear` dan kirim semua pelanggan sekali: `php artisan customers:push-gis --all`.

## 2. Isi kiriman

`POST` dengan header:

| Header | Isi |
|---|---|
| `X-Ticketing-Timestamp` | detik Unix saat dikirim |
| `X-Ticketing-Signature` | `sha256=` + HMAC-SHA256 dari `"{timestamp}.{body}"` dengan `CUSTOMER_WEBHOOK_SECRET` |

Body (maksimal 500 pelanggan per kiriman):

```json
{
  "event": "customers.upserted",
  "customers": [
    {
      "id": "QC-00123", "name": "Budi", "phone": "6281234567890", "address": "Jl. Mawar 1",
      "latitude": -6.9, "longitude": 109.6, "maps_url": "https://maps.google.com/?q=-6.9,109.6",
      "network": { "olt": "OLT-1", "odc": "ODC-3", "odp": "ODP-12", "odp_port": 4, "updated_at": "..." },
      "created_at": "...", "updated_at": "..."
    }
  ]
}
```

GIS membalas status 2xx kalau sudah tersimpan. Status lain atau timeout (30 detik) dianggap gagal dan dikirim ulang.

## 3. Kode penerima di GIS (Laravel)

`.env` GIS:

```
TICKETING_WEBHOOK_SECRET=<sama dengan CUSTOMER_WEBHOOK_SECRET>
```

`config/services.php` GIS:

```php
'ticketing' => ['webhook_secret' => env('TICKETING_WEBHOOK_SECRET')],
```

`routes/api.php` GIS:

```php
Route::post('/ticketing/customers', \App\Http\Controllers\TicketingCustomerWebhook::class)
    ->middleware('throttle:60,1');
```

`app/Http/Controllers/TicketingCustomerWebhook.php` GIS. Sesuaikan nama tabel/kolom dengan tabel pelanggan GIS:

```php
<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TicketingCustomerWebhook extends Controller
{
    public function __invoke(Request $request)
    {
        $timestamp = (string) $request->header('X-Ticketing-Timestamp');
        $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->getContent(), (string) config('services.ticketing.webhook_secret'));
        abort_unless(
            filled(config('services.ticketing.webhook_secret'))
                && hash_equals($expected, (string) $request->header('X-Ticketing-Signature'))
                && abs(time() - (int) $timestamp) < 300,
            401
        );

        $now = now();
        $rows = collect($request->input('customers', []))->map(fn (array $c) => [
            'code' => $c['id'],
            'name' => $c['name'],
            'phone' => $c['phone'],
            'address' => $c['address'],
            'latitude' => $c['latitude'],
            'longitude' => $c['longitude'],
            'olt' => $c['network']['olt'] ?? null,
            'odc' => $c['network']['odc'] ?? null,
            'odp' => $c['network']['odp'] ?? null,
            'odp_port' => $c['network']['odp_port'] ?? null,
            'ticketing_updated_at' => $c['updated_at'] ? \Illuminate\Support\Carbon::parse($c['updated_at']) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Upsert by customer ID: the same customer may arrive more than once.
        foreach ($rows->chunk(500) as $chunk) {
            DB::table('customers')->upsert($chunk->all(), ['code'], [
                'name', 'phone', 'address', 'latitude', 'longitude', 'olt', 'odc', 'odp', 'odp_port', 'ticketing_updated_at', 'updated_at',
            ]);
        }

        return response()->json(['ok' => true, 'received' => $rows->count()]);
    }
}
```

Tabel `customers` GIS minimal butuh kolom `code` (unique), `name`, `phone`, `address`, `latitude`, `longitude`,
`olt`, `odc`, `odp`, `odp_port`, `ticketing_updated_at`, `created_at`, `updated_at`.

## 4. Cek

- Di Ticketing: `php artisan customers:push-gis` menampilkan jumlah pelanggan yang terkirim.
- Kalau gagal, alasannya tercatat di `storage/logs/laravel.log` Ticketing ("Kirim data pelanggan ke GIS gagal").
