# Panduan Frontend (FE) - JaMeJa BE

Dokumen ini merangkum kontrak API yang paling sering dipakai FE, termasuk
perubahan terbaru: `source`, status item per station, dan endpoint publik QR.
Spesifikasi lengkap tetap ada di [api.md](api.md) dan Swagger UI `/docs/api`.

## Status Integrasi

Backend siap dihubungkan ke FE:

- Seluruh test suite lulus: 202 test, 1638 assertion.
- PHPStan (Larastan) lulus tanpa error, Pint lulus.
- OpenAPI tersedia via Scramble: `GET /docs/api.json`.
- CORS, Sanctum SPA, Bearer token, Reverb, dan rate limit sudah dikonfigurasi.

Yang perlu disiapkan saat deploy:

```dotenv
APP_URL=https://api.domain-anda.com
FRONTEND_URL=https://pos.domain-anda.com
CORS_ALLOWED_ORIGINS=https://pos.domain-anda.com,https://qr.domain-anda.com
CORS_ALLOW_CREDENTIALS=true
SANCTUM_STATEFUL_DOMAINS=pos.domain-anda.com

BROADCAST_CONNECTION=reverb
REVERB_HOST=reverb.domain-anda.com
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_ALLOWED_ORIGINS=https://pos.domain-anda.com

MIDTRANS_IS_PRODUCTION=false
MIDTRANS_SERVER_KEY=...
PAYMENT_WEBHOOK_URL=https://api.domain-anda.com/api/webhooks/payment
```

Jalankan migrasi (`php artisan migrate --force`) dan pastikan webhook Midtrans
dapat menjangkau `PAYMENT_WEBHOOK_URL`.

## Base URL dan Autentikasi

- Base URL API: `https://api.domain-anda.com/api`
- Endpoint staff: wajib `Authorization: Bearer <token>` dari
  `POST /api/auth/login` atau `POST /api/auth/login-pin`.
- Endpoint publik QR: tanpa Bearer token, memakai token QR meja di path.
- Kirim `Accept: application/json` pada semua request.
- SPA first-party boleh memakai cookie Sanctum + `GET /sanctum/csrf-cookie`.

## Perubahan Kontrak Penting

### 1. `source` pada order

Setiap order memiliki `source`:

| Nilai | Arti |
|---|---|
| `cashier` | Dibuat kasir dari POS |
| `waiter` | Dibuat waiter dari POS |
| `qr` | Dibuat pelanggan lewat scan QR meja |

Gunakan query berikut untuk memisahkan daftar pesanan:

```http
GET /api/orders?source=qr&active=true
```

Field `source` juga tersedia di `OrderResource` dan `QrOrderResource`.

### 2. Status item per station

Setiap item pada `order.items[]` memiliki:

```json
{
  "id": 91,
  "menu_name": "Nasi Goreng",
  "station": "kitchen",
  "station_label": "Dapur",
  "status": "preparing",
  "status_label": "Sedang Dibuat"
}
```

Nilai status item: `new`, `preparing`, `ready`, `served`.

Update status tetap memakai endpoint yang sama:

```http
PATCH /api/orders/{order}/status
Content-Type: application/json

{ "status": "preparing" }
```

Body hanya menerima `preparing`, `ready`, atau `served`. FE tidak perlu
mengirim station untuk update:

- KDS kitchen/bar: backend hanya mengubah item station milik user.
- Kasir/waiter dengan `orders.edit`: backend mengubah semua item aktif.
- `order.status` dihitung otomatis dari status seluruh item.
- Event `waiter.order.ready` hanya dikirim saat order benar-benar menjadi `ready`.

Untuk daftar KDS, station tetap dikirim sebagai query:

```http
GET /api/orders?active=true&station=kitchen
```

KDS yang punya akses lebih dari satu station wajib mengirim `station`.

### 3. Penambahan item ke order yang sudah siap

Saat item ditambahkan ke order `ready` atau `served`:

- Status order kembali ke `new`.
- Item baru masuk KDS dengan status `new`.
- Status meja kembali ke `ordering`.

FE tidak perlu melakukan reset manual; cukup reload order dari respons
`POST /api/orders/{order}/items`.

## Alur Staff (POS/KDS/Waiter)

### Login dan outlet

1. `POST /api/auth/login` atau `POST /api/auth/login-pin`.
2. Jika `requires_outlet_selection=true`, pilih outlet:
   `PUT /api/auth/outlet` dengan `{ "outlet_id": 1 }`.
3. Jika `must_change_password=true`, panggil `POST /api/auth/change-password`.
4. Sesi idle terkunci: API membalas `423` dengan `code: session_locked`.
   Buka lewat `POST /api/auth/unlock`.

### Meja dan pesanan

| Aksi | Endpoint |
|---|---|
| Ringkasan sesi meja | `GET /api/tables/{table}/summary` |
| Buka sesi meja | `POST /api/tables/{table}/open` |
| Tutup meja | `POST /api/tables/{table}/close` |
| Force close | `POST /api/tables/{table}/force-close` |
| Pindah meja | `POST /api/tables/{table}/move` |
| Buat order | `POST /api/orders` |
| Tambah item | `POST /api/orders/{order}/items` |
| Ubah status | `PATCH /api/orders/{order}/status` |
| Batalkan order | `POST /api/orders/{order}/cancel` |

`POST /api/orders` dan `POST /api/orders/{order}/items` wajib mengirim
header `Idempotency-Key` berisi UUID unik per operasi.

### Pembayaran

| Aksi | Endpoint |
|---|---|
| Riwayat pembayaran | `GET /api/orders/{order}/payments` |
| Buat QRIS | `POST /api/orders/{order}/payments/qris` |
| Pembayaran manual | `POST /api/orders/{order}/payments/manual` |
| Refund | `POST /api/orders/{order}/payments/refund` |
| Split bill | `GET/POST/DELETE /api/orders/{order}/bill-splits` |

Buat QRIS dan pembayaran manual mendukung `Idempotency-Key`. Status `paid`
hanya boleh berasal dari webhook gateway yang tervalidasi, bukan dari FE.

## Alur Pelanggan QR

Semua endpoint di bawah publik, tanpa Bearer token, dan dibatasi
`throttle:qr` (30 request/menit/IP). `{token}` adalah token QR meja.

### Endpoint

| Aksi | Endpoint | Body |
|---|---|---|
| Lihat menu | `GET /api/qr/{token}/menu` | - |
| Lihat sesi dan bill | `GET /api/qr/{token}/session` | - |
| Buka sesi | `POST /api/qr/{token}/session` | - |
| Buat order baru | `POST /api/qr/{token}/orders` | `items[]`, `notes?` |
| Tambah item | `POST /api/qr/{token}/orders/items` | `items[]` |
| Buat QRIS | `POST /api/qr/{token}/payments/qris` | - |
| Cek QRIS | `GET /api/qr/{token}/payments/{payment}` | - |
| Panggil waiter | `POST /api/qr/{token}/call-waiter` | - |
| Minta bill | `POST /api/qr/{token}/request-bill` | - |

Body item:

```json
{
  "items": [
    { "menu_id": 12, "quantity": 2, "notes": "Tidak pedas" }
  ]
}
```

`POST /orders` dan `POST /orders/items` wajib `Idempotency-Key`.
Endpoint QRIS memakai `Idempotency-Key` opsional (disarankan tetap dikirim).

### Urutan pemakaian

1. `GET /menu` untuk menampilkan katalog.
2. `GET /session` untuk cek meja dan sesi aktif. Respons berisi `table`,
   `session`, dan `latest_payment`.
3. Jika `session` null, panggil `POST /session`. Endpoint ini bergantung pada
   konfigurasi `tables.auto_open_session_on_qr`. Jika nonaktif, backend
   membalas `409` dengan `code: auto_session_disabled`.
4. Jika sesi sudah aktif, jangan buat order baru. Tambahkan item lewat
   `POST /orders/items`. `POST /orders` akan membalas `409` dengan
   `code: active_session_exists` beserta `order_id` dan `order_code`.
5. Untuk pembayaran, panggil `POST /payments/qris`, tampilkan `qr_url` atau
   `qr_string`, lalu polling `GET /payments/{payment}`.
6. Setelah order lunas, tampilkan status dari respons polling dan event
   realtime. Jangan menganggap lunas hanya dari QR yang sudah dipindai.

### Resource publik QR

Data yang dikembalikan sudah dibersihkan dari informasi internal:

- `QrTableResource`: meja tanpa `qr_token`.
- `QrOrderResource`: order tanpa `opened_by`, `closed_by`, dan catatan staff.
- `QrOrderItemResource`: item tanpa `station`.
- `QrPaymentResource`: pembayaran tanpa referensi gateway dan respons mentah.
- `QrMenuResource`: menu tanpa `station`.

Jangan mengharapkan field internal staff pada endpoint publik QR.

## Idempotency

Kirim header:

```http
Idempotency-Key: <uuid-v4>
```

Perilaku:

- Key yang sama dengan request identik mengembalikan respons tersimpan
  (`Idempotent-Replayed: true`).
- Key yang sama dengan payload berbeda dibalas `409`.
- Request gagal tidak disimpan, sehingga aman untuk retry.
- Gunakan key baru setiap operasi bisnis baru; gunakan key yang sama hanya
  untuk retry request yang sama.

## Realtime

Auth channel: `POST /api/broadcasting/auth` dengan Bearer token.

Channel dan event utama:

| Channel | Event |
|---|---|
| `private-outlet.{outletId}.orders` | `order.submitted`, `order.status.changed`, `cashier.payment.received` |
| `private-outlet.{outletId}.tables` | `table.status.changed` |
| `private-outlet.{outletId}.kitchen` | `order.ticket.created` |
| `private-outlet.{outletId}.bar` | `order.ticket.created` |
| `private-outlet.{outletId}.waiter` | `waiter.order.ready` |
| `private-outlet.{outletId}.service-requests` | `service.requested`, `service.request.updated` |

Setelah reload, ambil snapshot awal (`GET /api/orders?active=true` atau
`GET /api/tables/{table}/summary`) lalu lanjutkan lewat event realtime.

## Error yang Perlu Ditangani FE

| Status | Arti |
|---|---|
| `401` | Token tidak valid/kedaluwarsa; login ulang |
| `403` | Role/permission tidak cukup; sembunyikan aksi |
| `409` | Konflik state; reload data dan tampilkan pesan |
| `422` | Validasi payload; tampilkan error per field |
| `423` | Sesi terkunci; arahkan ke unlock |
| `429` | Rate limit; baca header `Retry-After` |
| `502` | Gateway pembayaran gagal; minta user mencoba lagi |

Kode konflik penting pada QR:

- `active_session_exists`: sesi sudah aktif, gunakan endpoint tambah item.
- `auto_session_disabled`: sesi otomatis QR dimatikan, hubungi kasir/waiter.

## Catatan dan Batasan

- Modifier menu dan takeaway belum tersedia.
- Status `paid` tidak bisa diubah dari FE; menunggu webhook gateway.
- Manager dashboard dan role manager terpisah belum tersedia.
- Debit/kredit dipetakan ke metode `card`.
- Endpoint publik QR tidak menerima token staff dan tidak mengembalikan data
  internal staff.
