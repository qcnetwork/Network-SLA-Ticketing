# Dokumentasi API Ticketing

API untuk mengambil data aplikasi Ticketing dari aplikasi lain: pelanggan & SN perangkatnya, tiket gangguan & PSB, gangguan massal
(gamas), stok gudang, dan daftar referensi.

- **Base URL:** `https://ticketing.qcnetwork.net/api/v1`
- **Metode:** `GET`, respons JSON
- **Batas:** 120 request per menit

---

## Daftar isi

1. [Token](#1-token)
2. [Cara memanggil](#2-cara-memanggil)
3. [Data yang bisa diambil](#3-data-yang-bisa-diambil)
4. [Pelanggan](#4-pelanggan)
5. [Tiket](#5-tiket)
6. [Gamas](#6-gamas)
7. [Gudang](#7-gudang)
8. [Referensi](#8-referensi)
9. [Halaman & sinkronisasi](#9-halaman--sinkronisasi)
10. [Contoh di aplikasi](#10-contoh-di-aplikasi)
11. [Kode error](#11-kode-error)

---

## 1. Token

Akses API memakai **token pribadi** untuk tiap aplikasi. Minta token ke admin Ticketing.

> Token bersifat rahasia, sama seperti password: jangan dibagikan, jangan ditulis di chat, jangan di-commit ke Git, dan
> jangan dipakai di JavaScript yang berjalan di browser. Simpan di konfigurasi server aplikasi Anda (mis. `.env`) dan
> panggil API dari backend.

## 2. Cara memanggil

Setiap request membawa dua header:

```
Authorization: Bearer <token>
Accept: application/json
```

Contoh dengan curl:

```bash
curl -H "Authorization: Bearer <token>" -H "Accept: application/json" \
  "https://ticketing.qcnetwork.net/api/v1/tickets?open=1"
```

Contoh dengan Postman: method `GET`, isi URL, tab **Authorization** → **Bearer Token** → tempel token, lalu **Send**.

---

## 3. Data yang bisa diambil

| Data | Endpoint |
|---|---|
| Daftar pelanggan | `GET /customers` |
| Satu pelanggan | `GET /customers/{id}` |
| SN perangkat di satu pelanggan | `GET /customers/{id}/devices` |
| Semua SN perangkat di pelanggan | `GET /devices` |
| Pelanggan pemilik satu SN | `GET /devices/{sn}` |
| Daftar tiket (gangguan & PSB) | `GET /tickets` |
| Detail tiket + catatan & riwayat | `GET /tickets/{nomor}` |
| Daftar gamas | `GET /incidents` |
| Detail gamas + tiket & progres | `GET /incidents/{nomor}` |
| Barang & stok | `GET /inventory/items` |
| Detail barang + stok per gudang | `GET /inventory/items/{kode}` |
| Isi tiap gudang | `GET /inventory/warehouses` |
| Kategori barang | `GET /inventory/categories` |
| Status tiket | `GET /reference/ticket-statuses` |
| Kategori keluhan | `GET /reference/ticket-categories` |
| Paket internet | `GET /reference/packages` |

---

## 4. Pelanggan

### `GET /customers`

| Filter | Contoh | Keterangan |
|---|---|---|
| `q` | `q=rika` | Cari ID, nama, nomor WA |
| `has_location` | `has_location=1` | `1` punya titik lokasi, `0` belum |
| `olt` / `odp` | `odp=ODP-12` | Pelanggan di OLT / ODP tertentu |
| `updated_since` | `updated_since=2026-12-01T00:00:00` | Hanya yang berubah setelah waktu ini |

### `GET /customers/{id}`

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

## 5. Tiket

Nomor tiket gangguan `TCK-YYYYMMDD-NNNN`, pemasangan baru `PSB-YYYYMMDD-NNNN`.

### `GET /tickets`

| Filter | Contoh | Keterangan |
|---|---|---|
| `kind` | `kind=PSB` | `GANGGUAN` atau `PSB` |
| `status` | `status=PERBAIKAN` | Lihat [status tiket](#8-referensi) |
| `open` | `open=1` | `1` masih berjalan, `0` sudah selesai |
| `customer_id` | `customer_id=202501058` | Tiket satu pelanggan |
| `incident` | `incident=GMS-20261203-01` | Tiket dalam satu gamas |
| `q` | `q=rika` | Cari nomor tiket, nama, nomor WA, ID pelanggan |
| `created_from` / `created_to` | `created_from=2026-12-01` | Rentang tanggal dibuat |
| `updated_since` | `updated_since=2026-12-03T08:00:00` | Hanya yang berubah setelah waktu ini |

Filter bisa digabung: `/tickets?kind=GANGGUAN&open=1&customer_id=202501058`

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
  "customer": { "id": "202501058", "name": "Rika Contoh", "phone": "6282220000001", "address": "Makam Dowo", "latitude": -7.0519816, "longitude": 109.7136385, "maps_url": "..." },
  "installation": null,
  "incident": null,
  "visit_reason": "Redaman -31 dBm dari OLT, tidak bisa diperbaiki remote",
  "pending": null,
  "helpdesk": "Andi",
  "technicians": ["Budi"],
  "repair_started_at": "2026-12-03T09:30:00+07:00",
  "resolved_at": null,
  "closed_at": null,
  "created_at": "2026-12-03T08:10:00+07:00",
  "updated_at": "2026-12-03T09:30:00+07:00"
}
```

- `installation` hanya terisi untuk PSB: `package`, `sales`, `odp`, `odp_latitude`, `odp_longitude`, `odp_distance` (meter).
- `incident` berisi nomor gamas bila tiket masuk gangguan massal.
- `visit_reason` berisi alasan Helpdesk mengirim teknisi ke lokasi (diisi saat Perlu Teknisi / Antrian Teknisi). `null` bila tiket belum pernah butuh kunjungan. Nilai terakhir tetap tersimpan setelah tiket selesai.
- `pending` hanya terisi saat status `PENDING` atau `PSB_LENGKAPI_DATA`: `notes` (alasan / yang ditunggu / data yang masih kurang) dan `since`. Selain itu `null`.

### `GET /tickets/{nomor}`

Semua field di atas, ditambah:

```json
"created_by": "CS Rina",
"notes": { "remote_resolution": null, "technician": "Ganti konektor di ODP", "survey": null, "confirmation": null },
"history": [
  { "action": "TIKET_DIBUAT", "from_status": null, "to_status": "PROSES_CS", "by": "CS Rina", "notes": "...", "at": "2026-12-03T08:10:00+07:00" }
]
```

---

## 6. Gamas

Nomor gamas `GMS-YYYYMMDD-NN`.

### `GET /incidents`

| Filter | Contoh | Keterangan |
|---|---|---|
| `status` | `status=AKTIF` | `AKTIF`, `PERBAIKAN`, `SELESAI` |
| `open` | `open=1` | `1` belum selesai, `0` selesai |
| `updated_since` | `updated_since=2026-12-03T08:00:00` | Hanya yang berubah setelah waktu ini |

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

Ditambah `resolution_notes`, `tickets` (`number`, `customer_id`, `customer_name`, `status`) dan `updates`
(`action`, `by`, `notes`, `at`).

---

## 7. Gudang

### `GET /inventory/items`

| Filter | Contoh | Keterangan |
|---|---|---|
| `q` | `q=zte` | Cari kode, nama, jenis, merek |
| `category` | `category=Modem / ONT` | Nama kategori |
| `active` | `active=1` | `1` aktif, `0` nonaktif |
| `low` | `low=1` | Stok Gudang Utama ≤ stok minimum |
| `updated_since` | `updated_since=2026-12-01` | Hanya yang berubah setelah waktu ini |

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

- `kind`: `PERANGKAT_AKTIF`, `HABIS_PAKAI`, `KABEL`, `ASET`
- `identifier`: `JUMLAH` (dihitung jumlah), `SN`, `SN_MAC`
- `stock.main` = Gudang Utama, `stock.technicians` = total dibawa teknisi

### `GET /inventory/items/{kode}`

Ditambah stok per gudang:

```json
"stocks": [
  { "warehouse": "Gudang Utama", "technician": null, "quantity": 12 },
  { "warehouse": "Gudang Budi", "technician": "Budi", "quantity": 3 }
]
```

### `GET /inventory/warehouses`

```json
{ "id": 1, "name": "Gudang Utama", "is_main": true, "technician": null,
  "stocks": [ { "item_code": "MDM001", "item_name": "ONT ZTE F609", "unit": "pcs", "quantity": 12 } ] }
```

### `GET /inventory/categories`

`name`, `code_prefix`, `kind`, `requires_serial`.

---

## 8. Referensi

### `GET /reference/ticket-statuses`

`value`, `label`, `kind`, `is_final`.

| Gangguan | Nama | PSB | Nama |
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

### `GET /reference/ticket-categories` · `GET /reference/packages`

`name`, `active`.

---

## 9. Halaman & sinkronisasi

Daftar dibagi per halaman:

```json
{
  "data": [ ],
  "meta": { "page": 1, "per_page": 100, "total": 1234, "last_page": 13 },
  "links": { "next": "https://ticketing.qcnetwork.net/api/v1/tickets?page=2", "prev": null }
}
```

- `page` = nomor halaman, `per_page` = 1–500 (default 100).
- Ambil semua: ulangi sampai `page` = `meta.last_page`, atau ikuti `links.next` sampai `null`.

Untuk menyimpan salinan data di aplikasi Anda, tarik berkala dengan `updated_since=<waktu mulai tarikan sebelumnya>`
agar hanya data yang berubah yang diambil. Jangan menarik terlalu sering (batas 120 request per menit).

---

## 10. Contoh di aplikasi

Simpan di konfigurasi aplikasi Anda:

```
TICKETING_API_URL=https://ticketing.qcnetwork.net/api/v1
TICKETING_API_TOKEN=<token dari admin>
```

### Laravel

```php
use Illuminate\Support\Facades\Http;

$api = Http::baseUrl(env('TICKETING_API_URL'))
    ->withToken(env('TICKETING_API_TOKEN'))
    ->acceptJson();

$tiketAktif = $api->get('/tickets', ['open' => 1])->json('data');
$detail     = $api->get('/tickets/TCK-20261203-0001')->json('data');
$stokTipis  = $api->get('/inventory/items', ['low' => 1])->json('data');
```

### PHP

```php
$ch = curl_init(getenv('TICKETING_API_URL') . '/tickets?open=1');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . getenv('TICKETING_API_TOKEN'), 'Accept: application/json'],
]);
$tiket = json_decode(curl_exec($ch), true)['data'];
```

### Node.js

```js
const res = await fetch(`${process.env.TICKETING_API_URL}/tickets?open=1`, {
  headers: { Authorization: `Bearer ${process.env.TICKETING_API_TOKEN}`, Accept: 'application/json' },
});
const { data } = await res.json();
```

### Python

```python
import os, requests

r = requests.get(
    os.environ["TICKETING_API_URL"] + "/tickets",
    params={"open": 1},
    headers={"Authorization": f"Bearer {os.environ['TICKETING_API_TOKEN']}", "Accept": "application/json"},
)
tiket = r.json()["data"]
```

---

## 11. Kode error

| Kode | Arti |
|---|---|
| 401 | Token tidak ada atau tidak valid |
| 404 | Data tidak ditemukan |
| 422 | Filter tidak valid (mis. status yang tidak ada) |
| 429 | Terlalu banyak request, tunggu sebentar |

Error berbentuk `{ "message": "..." }`.
