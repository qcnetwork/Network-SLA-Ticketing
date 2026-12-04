# Webhook NETA (Bot Telegram Grup)

Aplikasi ticketing mengirim **POST JSON** ke NETA setiap kali:

- tiket masuk node **Antrian Teknisi** (`ANTRIAN_TEKNISI`),
- tiket masuk node **Perbaikan (Teknisi)** (`PERBAIKAN`), yaitu saat teknisi ditetapkan,
- teknisi pada tiket yang sedang Perbaikan **diganti/ditambah** (Ubah Teknisi). Node tidak berubah, jadi `to_status` tetap `PERBAIKAN`.

Satu request berisi satu kejadian. Data lain (pelanggan, teknisi, dll.) diambil NETA sendiri lewat API.

## Pengaturan (`.env` server ticketing)

```
NETA_WEBHOOK_URL=https://ai.qcnetwork.net/webhooks/tiket-app
NETA_WEBHOOK_SECRET=<kunci rahasia dari NETA, jangan disimpan di git>
```

Kosongkan salah satu untuk mematikan pengiriman. Setelah mengisi, jalankan `php artisan migrate` (tabel `neta_deliveries`)
dan pastikan scheduler (`php artisan schedule:run` tiap menit) berjalan, karena kiriman ulang dikerjakan oleh `neta:deliver`.
Jam server harus akurat (NTP), karena NETA menolak cap waktu yang basi.

## Isi JSON

```json
{"event_type":"ticket.status_changed","number":"TCK-20261204-0007","to_status":"PERBAIKAN","at":"2026-12-04T18:30:00+07:00","event_id":"6f1c2a1e-0b7d-4c55-9a51-3f0d1e2b8c47"}
```

- `event_type`: selalu `ticket.status_changed`.
- `number`: nomor tiket.
- `to_status`: `ANTRIAN_TEKNISI` atau `PERBAIKAN`.
- `at`: waktu kejadian (ISO 8601, WIB).
- `event_id`: UUID, unik per kejadian, sama pada setiap kiriman ulang.

## Header

| Header                  | Isi                                                                       |
|-------------------------|---------------------------------------------------------------------------|
| `Content-Type`          | `application/json`                                                        |
| `X-Request-ID`          | sama dengan `event_id`                                                    |
| `X-Webhook-Timestamp`   | detik Unix saat kiriman ini dibuat (baru di setiap percobaan)             |
| `X-Webhook-Signature-V2`| HMAC-SHA256 dari `"{timestamp}.{body mentah}"` dengan kunci rahasia, hex huruf kecil tanpa awalan |

Body yang ditandatangani persis sama byte demi byte dengan yang dikirim, dan tidak berubah di kiriman ulang.
Hanya timestamp dan tanda tangannya yang baru.

## Kiriman ulang

Setiap kejadian disimpan di tabel `neta_deliveries` dalam transaksi yang sama dengan langkah tiketnya, lalu langsung
dikirim setelah respons ke pengguna. Jawaban selain 2xx (termasuk 401) atau koneksi gagal akan dicoba ulang oleh
`neta:deliver` setelah 1, 2, 5, 10, 30, 60, 120, lalu 240 menit. Total ada 9 percobaan, kemudian kejadian ditandai
gagal (`failed_at`) dan dicatat di log. Kejadian dikirim berurutan: bila satu gagal, yang lebih baru menunggu di belakangnya.

Cek antrian: `SELECT event_id, attempts, last_error, next_attempt_at FROM neta_deliveries WHERE delivered_at IS NULL;`
