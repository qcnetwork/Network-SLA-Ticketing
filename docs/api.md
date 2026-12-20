# Dokumentasi REST API Ticketing (v1)

API ini dipakai aplikasi lain untuk membaca data aplikasi Ticketing: pelanggan & SN perangkatnya, tiket gangguan & PSB, gangguan massal
(gamas), stok gudang, dan daftar referensi. Semua endpoint **hanya membaca**, kecuali dua endpoint jaringan pelanggan
yang butuh token tulis.

- **Base URL:** `https://ticketing.qcnetwork.net/api/v1`
- **Format:** JSON (UTF-8). Waktu dalam ISO 8601 dengan zona waktu, mis. `2026-12-03T08:10:00+07:00`.
- **Batas:** 120 request per menit per alamat IP.

---

## Daftar isi

1. [Token & autentikasi](#1-token--autentikasi)
2. [Format respons, halaman & error](#2-format-respons-halaman--error)
3. [Pelanggan](#3-pelanggan)
4. [Tiket](#4-tiket)
5. [Gangguan massal (gamas)](#5-gangguan-massal-gamas)
6. [Gudang / inventory](#6-gudang--inventory)
7. [Referensi](#7-referensi)
8. [Memasang di aplikasi lain](#8-memasang-di-aplikasi-lain)
9. [Sinkronisasi data](#9-sinkronisasi-data)
10. [Pemecahan masalah](#10-pemecahan-masalah)

---

## 1. Token & autentikasi

Setiap request wajib membawa dua header:

```
Authorization: Bearer <token>
Accept: application/json
```

### Membuat token (admin server Ticketing)

1. Buat token acak di server:
   ```bash
   php -r "echo bin2hex(random_bytes(24));"
   ```
2. Tambahkan ke `.env` server Ticketing. Beberapa token dipisah koma, satu token per aplikasi:
   ```
   CUSTOMER_API_TOKENS=tokenAplikasiA,tokenAplikasiB
   CUSTOMER_API_WRITE_TOKENS=tokenAplikasiGIS
   ```
3. Muat ulang konfigurasi: `php artisan config:clear` (atau `php artisan config:cache` bila server memakai cache).

| Variabel | Hak akses |
|---|---|
| `CUSTOMER_API_TOKENS` | Baca semua endpoint |
| `CUSTOMER_API_WRITE_TOKENS` | Baca semua endpoint **dan** mengubah OLT/ODC/ODP pelanggan |

Aturan token:

- Panjang minimal **32 karakter**. Token yang lebih pendek selalu ditolak.
- Token = kunci akses data pelanggan (nama, nomor WA, alamat). Jangan dibagikan lewat chat, jangan di-commit ke Git.
- Untuk mencabut akses satu aplikasi, hapus tokennya dari `.env` lalu muat ulang konfigurasi.

---

## 2. Format respons, halaman & error

### Daftar (list)

Semua endpoint daftar dibagi per halaman:

```json
{
  "data": [ { "...": "..." } ],
  "meta": { "page": 1, "per_page": 100, "total": 1234, "last_page": 13 },
  "links": {
    "next": "https://ticketing.qcnetwork.net/api/v1/tickets?page=2",
    "prev": null
  }
}
```

| Parameter | Keterangan |
|---|---|
| `page` | Nomor halaman, mulai 1 |
| `per_page` | Jumlah per halaman, 1–500 (default 100) |

Untuk mengambil semua data: ulangi request dengan `page` berikutnya sampai `page` = `meta.last_page`, atau ikuti
`links.next` sampai `null`.

### Satu data (detail)

```json
{ "data": { "...": "..." } }
```

### Error

```json
{ "message": "Token API tidak valid" }
```

Error validasi (422) juga menyertakan `errors` per parameter:

```json
{ "message": "The selected status is invalid.", "errors": { "status": ["The selected status is invalid."] } }
```

| Kode | Arti |
|---|---|
| 200 | Berhasil |
| 401 | Token tidak ada, salah, atau terlalu pendek |
| 403 | Token baca-saja dipakai untuk endpoint tulis |
| 404 | Data tidak ditemukan |
| 422 | Parameter/filter tidak valid |
| 429 | Melebihi 120 request per menit, tunggu lalu ulangi |

---

## 3. Pelanggan

### `GET /customers`

Daftar pelanggan.

| Filter | Contoh | Keterangan |
|---|---|---|
| `q` | `q=rika` | Cari di ID, nama, nomor WA |
| `updated_since` | `updated_since=2026-12-01T00:00:00` | Hanya yang berubah setelah waktu ini |
| `has_location` | `has_location=1` | `1` = punya titik lokasi, `0` = belum |
| `olt` | `olt=OLT-1` | Pelanggan di OLT tertentu |
| `odp` | `odp=ODP-12` | Pelanggan di ODP tertentu |

### `GET /customers/{id}`

Satu pelanggan berdasarkan ID pelanggan (huruf besar/kecil tidak dibedakan).

**Contoh data pelanggan:**

```json
{
  "id": "202501058",
  "name": "Rika Contoh",
  "phone": "6282220000001",
  "address": "Makam Dowo",
  "latitude": -7.0519816,
  "longitude": 109.7136385,
  "maps_url": "https://www.google.com/maps?q=-7.0519816,109.7136385",
  "network": { "olt": "OLT-1", "odc": "ODC-3", "odp": "ODP-12", "odp_port": 4, "updated_at": "2026-12-01T10:00:00+07:00" },
  "created_at": "2026-11-01T09:00:00+07:00",
  "updated_at": "2026-12-01T10:00:00+07:00"
}
```

`phone`, `latitude`, `longitude`, `maps_url` dan isi `network` bisa `null`.

### `PATCH /customers/{id}/network` (token tulis)

Mengatur posisi pelanggan di jaringan. Hanya field yang dikirim yang berubah; `null` mengosongkan.

```json
{ "olt": "OLT-1", "odc": "ODC-3", "odp": "ODP-12", "odp_port": 4 }
```

Balasan: data pelanggan terbaru.

### `PATCH /customers/network` (token tulis)

Banyak pelanggan sekaligus (maks. 500):

```json
{ "customers": [ { "id": "202501058", "odp": "ODP-12", "odp_port": 4 }, { "id": "CUST-100001", "odp": null } ] }
```

Balasan: `{ "updated": 1, "not_found": ["ID-YANG-TIDAK-ADA"] }`

### `GET /customers/{id}/devices`

Perangkat ber-SN (modem / ONT) yang terpasang di satu pelanggan, dari Gudang Pelanggan. Tambah
`include_removed=1` untuk ikut menampilkan perangkat yang sudah dilepas (yang masih terpasang selalu di atas).

```json
{
  "customer": { "id": "QC-0012", "name": "Rika Contoh" },
  "data": [
    {
      "serial_number": "ZTEGC8A1B2C3",
      "mac": "F4:2D:06:F5:75:7C",
      "item": { "code": "MDM001", "name": "MODEM ZTE F670L" },
      "customer": { "id": "QC-0012", "name": "Rika Contoh" },
      "is_installed": true,
      "installed_at": "2026-11-25",
      "technician": "Dian",
      "ticket_number": "TCK-20261125-0003",
      "removed_at": null,
      "removed_reason": null,
      "updated_at": "2026-11-25T14:02:00+07:00"
    }
  ]
}
```

`mac`, `item.code`, `technician`, `ticket_number` bisa `null`. Perangkat yang dilepas punya `is_installed: false`,
`removed_at` dan `removed_reason`.

### `GET /devices`

Semua perangkat ber-SN di pelanggan, per halaman, dengan bentuk data yang sama seperti di atas.

| Filter | Contoh | Keterangan |
|---|---|---|
| `q` | `q=ZTEGC8A1` | Cari SN, MAC (boleh pakai `:`), atau ID pelanggan persis |
| `customer_id` | `customer_id=QC-0012` | Perangkat satu pelanggan |
| `item` | `item=MDM001` | Kode barang tertentu |
| `status` | `status=all` | `installed` (bawaan) masih terpasang, `removed` sudah dilepas, `all` semua |
| `updated_since` | `updated_since=2026-12-01T00:00:00` | Hanya yang berubah setelah waktu ini (dipasang atau dilepas) |

Untuk menyalin data SN ke aplikasi lain, tarik dengan `status=all&updated_since=...` agar perangkat yang dilepas juga
ikut terbarui; data perangkat tidak pernah dihapus, hanya diberi `removed_at`.

### `GET /devices/{sn}`

Mencari pelanggan pemilik satu SN (huruf besar/kecil dan spasi tidak dibedakan). Jika SN masih terpasang, yang
dikembalikan pelanggan tempat terpasangnya; jika sudah dilepas, pelanggan terakhir (`is_installed: false`).
`404` bila SN tidak pernah tercatat di pelanggan mana pun.

---

## 4. Tiket

Tiket gangguan (nomor `TCK-YYYYMMDD-NNNN`) dan pemasangan baru / PSB (nomor `PSB-YYYYMMDD-NNNN`).

### `GET /tickets`

| Filter | Contoh | Keterangan |
|---|---|---|
| `kind` | `kind=PSB` | `GANGGUAN` atau `PSB` |
| `status` | `status=PERBAIKAN` | Satu status, lihat [daftar status](#get-referenceticket-statuses) |
| `open` | `open=1` | `1` = masih berjalan, `0` = sudah selesai/tutup/batal |
| `customer_id` | `customer_id=202501058` | Tiket milik satu pelanggan |
| `incident` | `incident=GMS-20261203-01` | Tiket yang masuk satu gamas |
| `q` | `q=rika` | Cari di nomor tiket, nama, nomor WA, ID pelanggan |
| `created_from` | `created_from=2026-12-01` | Dibuat sejak tanggal ini |
| `created_to` | `created_to=2026-12-31` | Dibuat sampai tanggal ini |
| `updated_since` | `updated_since=2026-12-03T08:00:00` | Hanya yang berubah setelah waktu ini |

Filter bisa digabung, mis. `/tickets?kind=GANGGUAN&open=1&customer_id=202501058`.

**Contoh data tiket (daftar):**

```json
{
  "number": "TCK-20261203-0001",
  "kind": "GANGGUAN",
  "status": "PERBAIKAN",
  "status_label": "Perbaikan (Teknisi)",
  "is_open": true,
  "priority": "TINGGI",
  "category": "LOS Merah / Kabel Putus",
  "complaint": "Internet mati sejak pagi",
  "customer": {
    "id": "202501058",
    "name": "Rika Contoh",
    "phone": "6282220000001",
    "address": "Makam Dowo",
    "latitude": -7.0519816,
    "longitude": 109.7136385,
    "maps_url": "https://www.google.com/maps?q=-7.0519816,109.7136385"
  },
  "installation": null,
  "incident": null,
  "visit_reason": "Redaman -31 dBm dari OLT, tidak bisa diperbaiki remote",
  "pending": null,
  "helpdesk": "Andi",
  "technicians": ["Budi", "Tim Baim"],
  "repair_started_at": "2026-12-03T09:30:00+07:00",
  "resolved_at": null,
  "closed_at": null,
  "created_at": "2026-12-03T08:10:00+07:00",
  "updated_at": "2026-12-03T09:30:00+07:00"
}
```

| Field | Keterangan |
|---|---|
| `kind` | `GANGGUAN` atau `PSB` |
| `status` / `status_label` | Kode status dan namanya di aplikasi |
| `is_open` | `false` bila status `TUTUP`, `PSB_SELESAI`, atau `PSB_BATAL` |
| `priority` | `TINGGI`, `SEDANG`, `RENDAH` |
| `installation` | Hanya untuk PSB: `package`, `sales`, `odp`, `odp_latitude`, `odp_longitude`, `odp_distance` (meter). `null` untuk gangguan |
| `incident` | Nomor gamas bila tiket masuk gangguan massal |
| `visit_reason` | Alasan Helpdesk mengirim teknisi ke lokasi (diisi saat Perlu Teknisi / Antrian Teknisi). `null` bila tiket belum pernah butuh kunjungan. Nilai terakhir tetap tersimpan setelah tiket selesai |
| `pending` | Hanya saat status `PENDING` atau `PSB_LENGKAPI_DATA`: `notes` (alasan / yang ditunggu / data yang masih kurang) dan `since`. Selain itu `null` |
| `helpdesk` | Helpdesk yang menangani |
| `technicians` | Nama teknisi yang ditugaskan |

### `GET /tickets/{nomor}`

Detail satu tiket: semua field di atas ditambah catatan dan riwayat.

```json
{
  "data": {
    "number": "TCK-20261203-0001",
    "...": "...",
    "created_by": "CS Rina",
    "notes": {
      "remote_resolution": null,
      "technician": "Ganti konektor di ODP",
      "survey": null,
      "confirmation": null
    },
    "history": [
      { "action": "TIKET_DIBUAT", "from_status": null, "to_status": "PROSES_CS", "by": "CS Rina", "notes": "Tiket dibuat ...", "at": "2026-12-03T08:10:00+07:00" },
      { "action": "PERLU_TEKNISI", "from_status": "HELPDESK_CEK", "to_status": "PERBAIKAN", "by": "Andi", "notes": "Cek redaman ODP", "at": "2026-12-03T08:40:00+07:00" }
    ]
  }
}
```

---

## 5. Gangguan massal (gamas)

Nomor gamas berformat `GMS-YYYYMMDD-NN`.

### `GET /incidents`

| Filter | Contoh | Keterangan |
|---|---|---|
| `status` | `status=AKTIF` | `AKTIF`, `PERBAIKAN`, `SELESAI` |
| `open` | `open=1` | `1` = belum selesai, `0` = selesai |
| `updated_since` | `updated_since=2026-12-03T08:00:00` | Hanya yang berubah setelah waktu ini |

**Contoh data gamas:**

```json
{
  "number": "GMS-20261203-01",
  "title": "FO putus jalur utama",
  "area": "Desa Makam Dowo",
  "cause": "Kabel tertabrak truk",
  "visit_reason": "Kabel feeder putus di tiang 21, perlu sambung ulang",
  "status": "PERBAIKAN",
  "status_label": "Perbaikan",
  "is_open": true,
  "ticket_count": 14,
  "technicians": ["Budi"],
  "estimated_resolved_at": "2026-12-03T15:00:00+07:00",
  "repair_started_at": "2026-12-03T10:00:00+07:00",
  "resolved_at": null,
  "created_at": "2026-12-03T09:00:00+07:00",
  "updated_at": "2026-12-03T10:00:00+07:00"
}
```

`visit_reason` berisi alasan Helpdesk mengirim teknisi ke lokasi gamas (diisi saat Tugaskan Teknisi). `null` bila belum ada teknisi yang ditugaskan.

### `GET /incidents/{nomor}`

Detail gamas ditambah `resolution_notes`, daftar `tickets` (`number`, `customer_id`, `customer_name`, `status`), dan
`updates` progres (`action`, `by`, `notes`, `at`).

---

## 6. Gudang / inventory

### `GET /inventory/categories`

Kategori barang: `name`, `code_prefix`, `kind`, `requires_serial`.

### `GET /inventory/items`

Daftar barang di Master Barang beserta stoknya.

| Filter | Contoh | Keterangan |
|---|---|---|
| `q` | `q=zte` | Cari di kode, nama, jenis, merek |
| `category` | `category=Modem / ONT` | Nama kategori persis |
| `active` | `active=1` | `1` = aktif, `0` = nonaktif |
| `low` | `low=1` | Hanya yang stok Gudang Utama ≤ stok minimum |
| `updated_since` | `updated_since=2026-12-01` | Hanya yang berubah setelah waktu ini |

**Contoh data barang:**

```json
{
  "code": "MDM001",
  "name": "ONT ZTE F609",
  "category": "Modem / ONT",
  "variant": "GPON",
  "brand": "ZTE",
  "kind": "PERANGKAT_AKTIF",
  "unit": "pcs",
  "identifier": "SN_MAC",
  "active": true,
  "min_stock": 5,
  "stock": { "main": 12, "technicians": 4, "is_low": false },
  "updated_at": "2026-12-01T10:00:00+07:00"
}
```

| Field | Keterangan |
|---|---|
| `kind` | `PERANGKAT_AKTIF`, `HABIS_PAKAI`, `KABEL`, `ASET` |
| `identifier` | `JUMLAH` (dihitung jumlah), `SN` (per serial number), `SN_MAC` (SN + MAC) |
| `stock.main` | Stok di Gudang Utama |
| `stock.technicians` | Total stok yang dibawa semua teknisi |
| `stock.is_low` | `true` bila stok Gudang Utama ≤ `min_stock` (dan `min_stock` > 0) |

### `GET /inventory/items/{kode}`

Detail satu barang ditambah `stocks` per gudang:

```json
"stocks": [
  { "warehouse": "Gudang Utama", "technician": null, "quantity": 12 },
  { "warehouse": "Gudang Budi", "technician": "Budi", "quantity": 3 }
]
```

### `GET /inventory/warehouses`

Semua gudang (Gudang Utama dulu, lalu gudang tiap teknisi) beserta isinya:

```json
{
  "id": 1,
  "name": "Gudang Utama",
  "is_main": true,
  "technician": null,
  "stocks": [ { "item_code": "MDM001", "item_name": "ONT ZTE F609", "unit": "pcs", "quantity": 12 } ]
}
```

> Bila gudang Ticketing sedang dalam mode dummy, endpoint inventory mengembalikan data dummy tersebut.

---

## 7. Referensi

### `GET /reference/ticket-statuses`

Semua status tiket: `value`, `label`, `kind` (`GANGGUAN`/`PSB`), `is_final`.

| Status gangguan | Nama | Status PSB | Nama |
|---|---|---|---|
| `PROSES_CS` | Proses CS | `PSB_CEK_LOKASI` | Cek Lokasi |
| `ANTRIAN_HELPDESK` | Antrian Helpdesk | `PSB_LENGKAPI_DATA` | Lengkapi Data Calon Customer (ditutup otomatis ke `PSB_BATAL` setelah 7 hari) |
| `HELPDESK_CEK` | Helpdesk Cek | `PSB_ANTRIAN_SURVEY` | Antrian Survey |
| `CEK_ULANG` | Cek Ulang | `PSB_SURVEY` | Survey (Teknisi) |
| `PENDING` | Pending | `PSB_ANTRIAN_PASANG` | Antrian Pasang |
| `ANTRIAN_TEKNISI` | Antrian Teknisi | `PSB_PEMASANGAN` | Pemasangan (Teknisi) |
| `PERBAIKAN` | Perbaikan (Teknisi) | `PSB_KONFIRMASI` | Konfirmasi Aktif |
| `GAMAS` | Gangguan Massal | `PSB_SELESAI` | Selesai / Aktif (final) |
| `MENUNGGU_KONFIRMASI` | Menunggu Konfirmasi | `PSB_BATAL` | Batal (final) |
| `TUTUP` | Tutup / Selesai (final) | | |

### `GET /reference/ticket-categories`

Kategori keluhan: `name`, `active`.

### `GET /reference/packages`

Paket internet: `name`, `active`.

---

## 8. Memasang di aplikasi lain

> **Panggil API dari backend (server) aplikasi lain, jangan dari JavaScript di browser.** Token di frontend bisa
> dilihat siapa saja lewat Inspect Element. Backend memanggil API, lalu meneruskan datanya ke tampilan.

### Konfigurasi

Simpan di `.env` aplikasi lain:

```
TICKETING_API_URL=https://ticketing.qcnetwork.net/api/v1
TICKETING_API_TOKEN=token_untuk_aplikasi_ini
```

### Laravel

`config/services.php`:

```php
'ticketing' => [
    'url' => env('TICKETING_API_URL'),
    'token' => env('TICKETING_API_TOKEN'),
],
```

`app/Services/TicketingApi.php`:

```php
<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class TicketingApi
{
    private function http(): PendingRequest
    {
        return Http::baseUrl(config('services.ticketing.url'))
            ->withToken(config('services.ticketing.token'))
            ->acceptJson()
            ->timeout(15)
            ->retry(2, 500)
            ->throw();
    }

    public function get(string $path, array $query = []): array
    {
        return $this->http()->get($path, $query)->json();
    }

    /** Semua halaman sebuah daftar. */
    public function all(string $path, array $query = []): array
    {
        $rows = [];
        $page = 1;
        do {
            $res = $this->http()->get($path, $query + ['page' => $page, 'per_page' => 500]);
            $rows = array_merge($rows, $res->json('data'));
            $page++;
        } while ($page <= $res->json('meta.last_page'));

        return $rows;
    }
}
```

Pemakaian:

```php
$api = app(\App\Services\TicketingApi::class);

$tiketAktif = $api->get('/tickets', ['open' => 1])['data'];
$detail     = $api->get('/tickets/TCK-20261203-0001')['data'];
$pelanggan  = $api->all('/customers');
$stokTipis  = $api->get('/inventory/items', ['low' => 1])['data'];
```

### PHP biasa (tanpa framework)

```php
function ticketing(string $path, array $query = []): array
{
    $url = getenv('TICKETING_API_URL') . $path . ($query ? '?' . http_build_query($query) : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . getenv('TICKETING_API_TOKEN'), 'Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) {
        throw new RuntimeException("Ticketing API {$code}: {$body}");
    }

    return json_decode($body, true);
}

$tiket = ticketing('/tickets', ['open' => 1])['data'];
```

### Node.js

```js
async function ticketing(path, params = {}) {
  const url = new URL(process.env.TICKETING_API_URL + path);
  Object.entries(params).forEach(([k, v]) => url.searchParams.set(k, v));
  const res = await fetch(url, {
    headers: { Authorization: `Bearer ${process.env.TICKETING_API_TOKEN}`, Accept: 'application/json' },
  });
  if (!res.ok) throw new Error(`Ticketing API ${res.status}: ${await res.text()}`);
  return res.json();
}

// Express: frontend memanggil /gangguan, bukan API Ticketing langsung
app.get('/gangguan', async (req, res) => {
  const { data } = await ticketing('/tickets', { open: 1 });
  res.json(data);
});
```

### Python

```python
import os, requests

def ticketing(path, **params):
    r = requests.get(
        os.environ["TICKETING_API_URL"] + path,
        params=params,
        headers={"Authorization": f"Bearer {os.environ['TICKETING_API_TOKEN']}", "Accept": "application/json"},
        timeout=15,
    )
    r.raise_for_status()
    return r.json()

tiket = ticketing("/tickets", open=1)["data"]
```

### Postman

1. Method `GET`, URL mis. `https://ticketing.qcnetwork.net/api/v1/tickets?open=1`
2. Tab **Authorization** → Type **Bearer Token** → tempel token
3. Tab **Headers** → `Accept: application/json`
4. **Send**

---

## 9. Sinkronisasi data

Ada dua pola:

| Pola | Cocok untuk |
|---|---|
| **Panggil langsung** tiap dibutuhkan | Data sedikit yang harus selalu terbaru: status satu tiket, gamas aktif |
| **Salin berkala** ke database aplikasi lain | Data besar: ribuan pelanggan, laporan tiket |

Untuk salin berkala, pakai `updated_since` agar hanya mengambil yang berubah:

1. Pertama kali: ambil semua data (tanpa `updated_since`), simpan waktu mulai tarikan.
2. Berikutnya (mis. tiap 5 menit): ambil dengan `updated_since=<waktu mulai tarikan sebelumnya>`, simpan/perbarui
   berdasarkan `id` (pelanggan), `number` (tiket/gamas) atau `code` (barang), lalu simpan waktu mulai tarikan ini.

Contoh Laravel (`routes/console.php`):

```php
use App\Models\Pelanggan;
use App\Services\TicketingApi;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function (TicketingApi $api) {
    $since = cache('ticketing_last_sync');
    $start = now()->toIso8601String();

    foreach ($api->all('/customers', array_filter(['updated_since' => $since])) as $c) {
        Pelanggan::updateOrCreate(['kode' => $c['id']], [
            'nama' => $c['name'],
            'alamat' => $c['address'],
            'lat' => $c['latitude'],
            'lng' => $c['longitude'],
        ]);
    }

    cache()->forever('ticketing_last_sync', $start);
})->everyFiveMinutes();
```

Simpan waktu **mulai** tarikan (bukan selesai), supaya data yang berubah selama tarikan berjalan tetap terambil di
tarikan berikutnya. Ingat batas 120 request per menit: pakai `per_page=500` dan jangan menarik setiap detik.

---

## 10. Pemecahan masalah

| Gejala | Penyebab & solusi |
|---|---|
| `401 Token API tidak valid` | Token salah ketik / masih tulisan contoh `TOKEN`; token belum ada di `.env` Ticketing; kurang dari 32 karakter; konfigurasi belum dimuat ulang (`php artisan config:clear`) |
| `403 Token ini hanya boleh membaca` | Endpoint `PATCH` butuh token dari `CUSTOMER_API_WRITE_TOKENS` |
| `404` | Nomor/ID salah ketik, atau URL kurang `/api/v1` |
| `422` | Nilai filter tidak dikenal, mis. `status=SELESAI` untuk tiket (yang benar `TUTUP`) |
| `429` | Terlalu sering; beri jeda, kurangi frekuensi sinkron |
| Berhasil dari laptop, gagal dari server aplikasi lain | Firewall / DNS di server itu; uji dengan `curl` dari server tersebut |
| Respons berupa HTML, bukan JSON | Header `Accept: application/json` belum dikirim |

Cek token terbaca di server Ticketing:

```bash
php artisan tinker --execute="echo count(config('services.customer_api.tokens'));"
```

Hasil `0` berarti `CUSTOMER_API_TOKENS` belum terbaca.

Uji cepat koneksi:

```bash
curl -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" https://ticketing.qcnetwork.net/api/v1/reference/ticket-statuses
```
