# Panduan Integrasi API FE

Dokumen ini adalah acuan integrasi frontend (Next.js) ke JaMeJa BE. Spesifikasi
OpenAPI lengkap dan selalu diperbarui tersedia di:

- UI interaktif (Swagger UI): `http://localhost:8000/docs/api`
- OpenAPI JSON: `http://localhost:8000/docs/api.json`
- Export statis: `.\\scripts\\docker-dev.ps1 artisan scramble:export --path=storage/app/openapi.json`

Dokumentasi selalu tersedia saat `APP_ENV=local`. Di environment lain, akses hanya
dibuka bila `SCRAMBLE_ENABLED=true` (lihat `config/scramble.php`). Spesifikasi OpenAPI
dihasilkan Scramble dan dirender dengan Swagger UI.

## Base URL

Semua endpoint berada di prefix `/api`:

```text
http://localhost:8000/api
```

Frontend lokal memakai `FRONTEND_URL` (default `http://localhost:3000`). Origin
tambahan dapat didaftarkan lewat `CORS_ALLOWED_ORIGINS` (dipisah koma).

## Autentikasi

### Bearer token

```http
Authorization: Bearer <plain-text-token>
Accept: application/json
```

Token diterbitkan oleh `POST /api/auth/login` atau `POST /api/auth/login-pin`.
Simpan token di memory/secure storage FE dan kirim pada setiap request.

### Cookie SPA

Untuk frontend first-party, gunakan cookie Sanctum + CSRF:

1. `GET /sanctum/csrf-cookie`
2. `POST /api/auth/login` dengan cookie + header `X-XSRF-TOKEN`
3. Kirim cookie pada request berikutnya.

CORS mengizinkan credentials, header `Authorization`, `Idempotency-Key`,
`X-Request-ID`, dan `X-CSRF-TOKEN`/`X-XSRF-TOKEN`.

### Swagger UI

Buka `/docs/api`, lalu klik **Authorize**:

- Device token: tempel plain-text token dari login pada skema bearer.
- Cookie SPA: panggil `GET /sanctum/csrf-cookie` lebih dulu, lalu login dari UI.
  Cookie dan header `X-XSRF-TOKEN` akan dikirim otomatis.
- Operasi yang memakai idempotency menampilkan header wajib `Idempotency-Key`
  berisi UUID unik per operasi.

### Login

```http
POST /api/auth/login
Content-Type: application/json

{
  "email": "kasir.pusat@jameja.test",
  "password": "password",
  "device_name": "pos-tablet-1"
}
```

Respons sukses:

```json
{
  "success": true,
  "message": "Login berhasil.",
  "data": {
    "token": "1|plain-text-token",
    "token_type": "Bearer",
    "user": { "id": 2, "name": "Kasir Pusat", "roles": ["kasir"], "permissions": ["orders.view"] },
    "current_outlet": { "id": 1, "name": "JaMeja Demo Pusat" },
    "requires_outlet_selection": false,
    "must_change_password": false
  }
}
```

- Staff otomatis memakai outlet yang ditugaskan.
- Admin pusat mendapat `requires_outlet_selection=true`; pilih outlet lewat
  `PUT /api/auth/outlet` dengan body `{ "outlet_id": 1 }`.
- Jika `must_change_password=true`, panggil `POST /api/auth/change-password`
  sebelum mengakses endpoint bisnis.
- Sesi terkunci setelah tidak ada aktivitas; endpoint bisnis membalas `423`
  dengan `code: session_locked`. Buka dengan `POST /api/auth/unlock`.

## Envelope respons

Sukses:

```json
{
  "success": true,
  "message": "Daftar pesanan.",
  "data": [],
  "meta": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 25,
    "total": 0
  }
}
```

Error:

```json
{
  "success": false,
  "message": "Validasi gagal.",
  "data": null,
  "errors": { "email": ["Email wajib diisi."] },
  "code": "invalid_credentials"
}
```

- `errors` hanya ada pada validasi (`422`).
- `code` hanya ada pada error tertentu (`invalid_credentials`, `session_locked`, dll).
- Semua error API adalah JSON, bukan HTML.
- Sertakan `Accept: application/json` agar error tetap terbaca konsisten.

### Status HTTP umum

| Status | Arti |
|---|---|
| `200` | Sukses |
| `201` | Dibuat |
| `401` | Token tidak valid / belum login |
| `403` | Role/permission/outlet tidak sesuai |
| `404` | Resource tidak ditemukan pada outlet aktif |
| `409` | Konflik state bisnis (mis. meja sudah terisi, transisi tidak sah) |
| `422` | Validasi payload gagal |
| `423` | Sesi terkunci |
| `429` | Rate limit |
| `502` | Gateway pembayaran gagal |

## Idempotensi

Kirim header `Idempotency-Key` (string unik, disarankan UUID) pada:

- `POST /api/orders`
- `POST /api/orders/{order}/items`
- `POST /api/qr/{token}/orders`
- `POST /api/qr/{token}/orders/items`
- `POST /api/orders/{order}/payments/qris`
- `POST /api/orders/{order}/payments/manual`
- `POST /api/orders/{order}/payments/refund`
- `POST /api/orders/{order}/bill-splits`
- `DELETE /api/orders/{order}/bill-splits`

Key yang sama mengembalikan respons pertama tanpa membuat data ganda. Respons replay
memiliki header `Idempotent-Replayed: true`.

## Endpoint utama

Tabel berikut merangkum kontrak yang dipakai FE. Detail request/response ada di
Swagger UI (`/docs/api`) dan OpenAPI JSON (`/docs/api.json`).

### Auth & outlet

| Method | Endpoint | Keterangan |
|---|---|---|
| POST | `/api/auth/login` | Email + password |
| POST | `/api/auth/login-pin` | Email + PIN (kasir/waiter) |
| POST | `/api/auth/forgot-password` | Kirim link reset |
| POST | `/api/auth/reset-password` | Reset dengan token email |
| GET | `/api/auth/me` | Profil, role, permission, outlet |
| POST | `/api/auth/logout` | Cabut token perangkat |
| POST | `/api/auth/unlock` | Buka sesi terkunci |
| POST | `/api/auth/change-password` | Ganti password |
| PUT | `/api/auth/outlet` | Pilih outlet aktif (admin) |
| GET | `/api/outlets` | Daftar outlet yang dapat dipilih |

### Menu & station

| Method | Endpoint | Permission |
|---|---|---|
| GET/POST | `/api/menu-categories` | `menu.view` / `menu.manage` |
| GET/PUT/PATCH/DELETE | `/api/menu-categories/{category}` | `menu.view` / `menu.manage` |
| GET/POST | `/api/menus` | `menu.view` / `menu.manage` |
| GET/PUT/PATCH/DELETE | `/api/menus/{menu}` | `menu.view` / `menu.manage` |
| POST/DELETE | `/api/menus/{menu}/photo` | `menu.manage` |
| GET | `/api/stations`, `/api/stations/{station}` | `menu.view` |
| PUT | `/api/stations/{station}` | `menu.manage` |

Filter menu: `category_id`, `station`, `is_available`, `search`.

### Area, meja, dan QR

| Method | Endpoint | Permission |
|---|---|---|
| GET/POST | `/api/areas` | `tables.view` / `tables.manage` |
| GET/PUT/PATCH/DELETE | `/api/areas/{area}` | `tables.view` / `tables.manage` |
| GET/POST | `/api/tables` | `tables.view` / `tables.manage` |
| GET/PUT/PATCH/DELETE | `/api/tables/{table}` | `tables.view` / `tables.manage` |
| GET | `/api/tables/{table}/qr`, `/api/tables/{table}/qr.svg` | `tables.manage` |
| GET | `/api/tables/{table}/summary` | `tables.view` |

Filter meja: `area_id`, `status`, `is_active`, `search`.

### Sesi meja

| Method | Endpoint | Permission |
|---|---|---|
| POST | `/api/tables/{table}/open` | `orders.create` |
| POST | `/api/tables/{table}/move` | `orders.edit` |
| PUT | `/api/tables/{table}/status` | `orders.edit` (+ `payments.process` untuk `payment`) |
| POST | `/api/tables/{table}/close` | `tables.close` |
| POST | `/api/tables/{table}/force-close` | `tables.close` |

Status meja: `available`, `occupied`, `ordering`, `processing`, `ready`, `payment`,
`paid`, `reserved`, `inactive`. Transisi lompat/mundur ditolak `409`.

### Pesanan & KDS

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/api/orders` | `orders.view` atau KDS view | Daftar/snapshot pesanan |
| GET | `/api/orders/{order}` | `orders.view` atau KDS view | Detail pesanan |
| POST | `/api/orders` | `orders.create` | Buat order + item |
| POST | `/api/orders/{order}/items` | `orders.edit` | Tambah item |
| PATCH | `/api/orders/{order}/status` | `orders.edit` / KDS station | Ubah status |
| POST | `/api/orders/{order}/cancel` | `orders.cancel` | Batalkan order |

Query `GET /api/orders`:

| Parameter | Nilai | Catatan |
|---|---|---|
| `status` | `new`, `preparing`, `ready`, `served`, `paid`, `cancelled` | Filter status order |
| `payment_status` | `unpaid`, `pending`, `partially_paid`, `paid`, `failed`, `refunded` | Filter pembayaran |
| `source` | `cashier`, `waiter`, `qr` | Filter sumber pemesanan |
| `station` | `kitchen`, `bar` | Hanya order yang punya item station tersebut |
| `dining_table_id` | integer | Filter meja |
| `active` | boolean | `true` hanya status aktif |
| `search` | string | Kode order / kode / nama meja |
| `per_page` | 1-100 (default 25) | Pagination |
| `page` | integer | Halaman |

Perilaku KDS:

- Kitchen hanya melihat order dengan item `kitchen`; bar hanya item `bar`.
- Default KDS hanya menampilkan order aktif. Kirim `status` eksplisit untuk riwayat.
- User KDS yang memiliki akses lebih dari satu station wajib mengirim `station`.
- User KDS yang meminta station yang bukan haknya mendapat `403`.
- `items` pada respons KDS hanya berisi item station tersebut.

Contoh:

```http
GET /api/orders?status=new&station=kitchen&per_page=25
Authorization: Bearer <token>
```

```json
{
  "success": true,
  "message": "Daftar pesanan.",
  "data": [
    {
      "id": 42,
      "code": "ORD-20261111-0001",
      "status": "new",
      "status_label": "Pesanan Baru",
      "payment_status": "unpaid",
      "payment_status_label": "Belum Dibayar",
      "dining_table_id": 7,
      "dining_table": { "id": 7, "code": "T007", "name": "Meja 7", "status": "ordering", "status_label": "Memesan" },
      "subtotal": 58000,
      "discount_amount": 0,
      "service_charge_amount": 0,
      "tax_amount": 0,
      "rounding_amount": 0,
      "total_amount": 58000,
      "paid_amount": 0,
      "remaining_amount": 58000,
      "items": []
    }
  ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 25, "total": 1 }
}
```

Order status: `new -> preparing -> ready -> served -> paid`; `cancelled` adalah
terminal alternatif. KDS hanya boleh mengubah ke `preparing`/`ready` sesuai station.

### Pembayaran, split bill, dan shift

| Method | Endpoint | Permission |
|---|---|---|
| GET | `/api/orders/{order}/payments` | `orders.view` |
| POST | `/api/orders/{order}/payments/qris` | `payments.process` |
| POST | `/api/orders/{order}/payments/manual` | `payments.process` |
| POST | `/api/orders/{order}/payments/refund` | `payments.refund` |
| GET/POST/DELETE | `/api/orders/{order}/bill-splits` | `orders.view` / `payments.process` |
| GET | `/api/shifts/active` | `payments.process` |
| POST | `/api/shifts/open`, `/api/shifts/{shift}/close` | `payments.process` |
| GET | `/api/shifts`, `/api/shifts/{shift}`, `/api/shifts/{shift}/report` | `reports.view` |

Detail QRIS, signature webhook, dan rekonsiliasi ada di
[payments.md](payments.md).

### Laporan, setting, staff, audit

| Method | Endpoint | Permission |
|---|---|---|
| GET | `/api/reports/sales`, `/api/reports/menus`, `/api/reports/categories`, `/api/reports/payment-methods` | `reports.view` |
| GET/PUT | `/api/settings/operational` | `outlets.manage` |
| GET | `/api/users`, `/api/users/roles`, `/api/users/{user}` | `users.manage` |
| POST | `/api/users` | `users.manage` |
| PUT/PATCH | `/api/users/{user}`, `/api/users/{user}/role` | `users.manage` |
| DELETE | `/api/users/{user}` | `users.manage` |
| POST | `/api/actions/void` | `orders.void` |
| POST | `/api/actions/discount` | `orders.discount` |
| GET | `/api/audit/sensitive-actions` | `audit.view` |

`GET /api/audit/sensitive-actions` menerima `action_type` (`void`, `discount`,
`close_table`, `force_close_table`, `cancel_order`, `refund`), `per_page` (1-100),
dan `page`. Log selalu dibatasi ke outlet aktif.

### Layanan meja & grup meja

| Method | Endpoint | Permission |
|---|---|---|
| GET/PATCH | `/api/service-requests`, `/api/service-requests/{serviceRequest}` | `tables.view` |
| GET | `/api/cashier/inbox` | `payments.process` |
| GET | `/api/table-groups`, `/api/table-groups/{tableGroup}` | `tables.view` |
| POST | `/api/table-groups`, `/api/table-groups/{tableGroup}/tables`, `/api/table-groups/{tableGroup}/dissolve` | `orders.create` |
| DELETE | `/api/table-groups/{tableGroup}/tables/{table}` | `orders.create` |

### Endpoint Publik QR Pelanggan (Tanpa Auth Staff)

Diakses oleh pelanggan via scan QR meja (tanpa login staff, dilindungi rate limit `throttle:qr`). Token QR meja (`{token}`) otomatis mengenali grup meja jika meja tergabung dalam grup.

| Method | Endpoint | Keterangan |
|---|---|---|
| GET | `/api/qr/{token}/session` | Ambil detail meja, sesi aktif, dan order aktif (resource publik aman, tanpa data staff/catatan internal) |
| POST | `/api/qr/{token}/session` | Buka sesi meja dari QR publik |
| GET | `/api/qr/{token}/menu` | Lihat daftar menu publik outlet untuk meja tersebut |
| POST | `/api/qr/{token}/orders` | Buat order baru dari QR (hanya jika belum ada sesi aktif; `auto_open_session_on_qr` harus aktif) |
| POST | `/api/qr/{token}/orders/items` | Tambah item ke order aktif meja (`source: qr`) |
| POST | `/api/qr/{token}/payments/qris` | Buat/dapatkan QRIS dinamis untuk meja (`Idempotency-Key` opsional) |
| GET | `/api/qr/{token}/payments/{payment}` | Cek status pembayaran QRIS meja |
| POST | `/api/qr/{token}/call-waiter` | Panggil waiter dari QR |
| POST | `/api/qr/{token}/request-bill` | Minta bill dari QR |

## Role dan permission

| Role | Ringkasan akses |
|---|---|
| `admin` | Semua permission dan semua outlet (super admin) |
| `kasir` | Order, meja, pembayaran, diskon, tutup meja, laporan |
| `waiter` | Order, meja, menu (lihat) |
| `kitchen` | KDS kitchen (lihat/update), menu (lihat) |
| `bar` | KDS bar (lihat/update), menu (lihat) |

Permission granular dikembalikan pada `user.permissions` saat login / `me`.
Gunakan nilai tersebut untuk menampilkan menu dan tombol FE.

## Realtime

Channel, role, dan payload event ada di [realtime.md](realtime.md). Ringkasnya:

- Auth channel: `POST /api/broadcasting/auth`.
- Channel frontend memakai prefix `private-`.
- Event utama: `order.submitted`, `order.ticket.created`, `order.status.changed`,
  `payment.status.changed`, `cashier.payment.received`, `waiter.order.ready`,
  `service.requested`, `service.request.updated`, `table.status.changed`.
- Setelah reload, ambil snapshot awal lewat `GET /api/orders?active=true` (POS/KDS)
  lalu lanjutkan dengan event realtime.

## Rate limit

| Limiter | Batas | Endpoint |
|---|---|---|
| `throttle:api` | 120/menit per user/IP | Semua endpoint `/api` (dasar) |
| `throttle:qr` | 30/menit/IP | Endpoint QR publik |
| `throttle:login` | 10/menit + 30/jam per email+IP | Login |
| `throttle:pin-login` | 5/menit per email+IP | Login PIN |
| `throttle:password-reset` | 5/menit + 10/menit per IP | Forgot/reset password |
| `throttle:unlock` | 10/menit | Unlock |

Respons `429` menyertakan header `Retry-After`.

## Checklist FE

- Kirim `Accept: application/json` dan `Authorization` pada semua request terautentikasi.
- Tangani `401` (login ulang), `423` (unlock), `403` (sembunyikan aksi), `409` (refresh state).
- Kirim `Idempotency-Key` unik untuk create order/item/payment.
- Simpan `current_outlet`; kirim ulang `PUT /api/auth/outlet` setelah login admin.
- Setelah reload KDS/POS, panggil `GET /api/orders` sebelum berlangganan event.
- Gunakan `request_id` dari header `X-Request-ID` saat melaporkan bug ke backend.
