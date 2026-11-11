# JaMeja-BE — Backend (Laravel 13 + PHP 8.5)

Backend API untuk **JaMeja** (POS restoran dine-in + QR table ordering).
Pasangan repo: `Jameja-Fe` (Next.js). Dokumen stack: `STACK.md` di repo induk.

## Tech (ringkas)

| Lapisan | Pilihan |
|---|---|
| Framework | Laravel 13 (PHP 8.5; minimal 8.5) |
| Auth | Sanctum 4 (SPA cookie + device token) |
| DB | SQLite (lokal tanpa Docker) / PostgreSQL 18 (Docker & prod) |
| Cache/Queue | Database (lokal tanpa Docker) / Redis 8 (Docker & prod) |
| Realtime | Reverb (WebSocket) |
| Queue UI | Horizon (Linux/Docker saja — butuh `pcntl`/`posix`) |
| RBAC + audit | Spatie Permission 8 + Activitylog 5 |
| API docs | Swagger UI + Scramble OpenAPI (`/docs/api`, JSON di `/docs/api.json`) + panduan FE di [docs/api.md](docs/api.md) |
| Observability | Pulse (`/pulse`), JSON logs + `X-Request-ID`, Telescope (`/telescope`, dev saja) |
| Quality | Pest 4 + Pint + Larastan (PHPStan level 6) |

## Cara jalan (Docker — environment utama)

Semua command Laravel/Composer dijalankan di container PHP 8.5, bukan PHP lokal 8.4.
Gunakan wrapper PowerShell berikut dari root repo:

```powershell
.\scripts\docker-dev.ps1 up
.\scripts\docker-dev.ps1 ps
.\scripts\docker-dev.ps1 artisan migrate:status
.\scripts\docker-dev.ps1 test
.\scripts\docker-dev.ps1 analyse
.\scripts\docker-dev.ps1 format
```

Detail service, port, reset volume, dan command lain ada di
[Cara jalan (Docker — full stack)](#cara-jalan-docker--full-stack).

## Cara jalan (Windows / Laragon — opsional)

Hanya untuk eksperimen yang tidak membutuhkan PHP 8.5 atau Horizon. Jalankan dengan
PHP 8.5 lokal; Horizon tetap tidak bisa berjalan native di Windows.

```powershell
composer install
Copy-Item .env.example .env   # atau: copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve              # http://127.0.0.1:8000
php artisan reverb:start       # terminal ke-2 (realtime)
```

Cek API: `GET http://127.0.0.1:8000/api/health` → `{success:true,...}`.

Env auth yang relevan (sudah ada di `.env.example`):

```env
FRONTEND_URL=http://localhost:3000
CORS_ALLOWED_ORIGINS=
CORS_ALLOW_CREDENTIALS=true
CORS_EXPOSED_HEADERS=Idempotent-Replayed,X-Request-ID,Retry-After
AUTH_PIN_MAX_ATTEMPTS=5
AUTH_PIN_LOCK_MINUTES=5
AUTH_SESSION_LOCK_MINUTES=15
API_VERSION=1.0.0
SCRAMBLE_ENABLED=false
```

`CORS_ALLOWED_ORIGINS` menerima origin tambahan dipisah koma (FRONTEND_URL selalu
diizinkan). `SCRAMBLE_ENABLED=false` adalah default aman; ubah ke `true` hanya jika
`/docs/api` boleh diakses di luar local.

Dokumentasi API (Swagger UI) selalu terbuka saat `APP_ENV=local`. Di staging/produksi,
`/docs/api` hanya terbuka bila `SCRAMBLE_ENABLED=true`; defaultnya tertutup.
Spesifikasi OpenAPI tetap dihasilkan Scramble dan dapat diunduh lewat `/docs/api.json`.

## Data contoh (development & testing)

```powershell
php artisan migrate:fresh --seed
```

Seeder membuat 2 outlet, 6 area, 16 meja, 3 kategori menu, 12 menu, dan 10 akun demo.
Semua password akun: `password` (domain email `@jameja.test`, khusus lokal).
Kasir/waiter memakai PIN demo: `1234`.

| Email | Role | Outlet | Catatan |
|---|---|---|---|
| `admin@jameja.test` | admin | semua (super admin) | wajib pilih outlet |
| `kasir.pusat@jameja.test` | kasir | JaMeja Demo Pusat | PIN `1234` |
| `waiter.pusat@jameja.test` | waiter | JaMeja Demo Pusat | PIN `1234` |
| `kitchen.pusat@jameja.test` | kitchen | JaMeja Demo Pusat | |
| `bar.pusat@jameja.test` | bar | JaMeja Demo Pusat | |
| `kasir.cabang@jameja.test` | kasir | JaMeja Demo Cabang | PIN `1234` |
| `waiter.cabang@jameja.test` | waiter | JaMeja Demo Cabang | PIN `1234` |
| `kitchen.cabang@jameja.test` | kitchen | JaMeja Demo Cabang | |
| `bar.cabang@jameja.test` | bar | JaMeja Demo Cabang | |
| `baru.pusat@jameja.test` | kasir | JaMeja Demo Pusat | wajib ganti password |

`php artisan db:seed` aman dijalankan berulang (idempotent).

## Panduan Integrasi Frontend (Jameja-Fe)

Bagian ini dirancang agar developer frontend (`Jameja-Fe` / Next.js) dapat langsung menghubungkan aplikasi ke backend dengan cepat dan tanpa kebingungan. Panduan teknis lengkap per-endpoint dapat dibaca di **[docs/api.md](docs/api.md)**.

### 1. Ringkasan Koneksi & URL
* **Base API URL:** `http://localhost:8000/api`
* **Health Check:** `GET http://localhost:8000/api/health`
* **Dokumentasi Interaktif (Swagger UI):** `http://localhost:8000/docs/api` (aktif saat `APP_ENV=local`)
* **OpenAPI Schema (JSON):** `http://localhost:8000/docs/api.json`
* **WebSocket / Realtime (Reverb):** `ws://localhost:8080` (App Key: `jameja-local-key-0123456789abcdef`)

### 2. Konfigurasi Environment di Frontend (`.env.local`)
Tambahkan variabel berikut pada project frontend Next.js:
```env
NEXT_PUBLIC_API_URL=http://localhost:8000/api
NEXT_PUBLIC_REVERB_APP_KEY=jameja-local-key-0123456789abcdef
NEXT_PUBLIC_REVERB_HOST=localhost
NEXT_PUBLIC_REVERB_PORT=8080
NEXT_PUBLIC_REVERB_SCHEME=ws
```
> **Catatan CORS:** Backend secara default mengizinkan origin `http://localhost:3000`. Jika frontend berjalan di port/host lain, tambahkan origin tersebut pada file `.env` backend di `FRONTEND_URL` atau `CORS_ALLOWED_ORIGINS` (contoh: `CORS_ALLOWED_ORIGINS=http://localhost:3001,http://127.0.0.1:3000`).

### 3. Autentikasi (Laravel Sanctum Bearer Token)
Backend menggunakan **Laravel Sanctum** (bukan Laravel Passport).

1. **Login Staff:** Panggil endpoint `POST /api/auth/login` (email + password) atau `POST /api/auth/login-pin` (email + PIN demo `1234`).
2. **Simpan Token:** Token plain-text dikembalikan pada property `data.token`. Simpan token ini di frontend (mis. cookies atau client storage).
3. **Kirim Header pada Request Terautentikasi:**
   ```http
   Authorization: Bearer <token>
   Accept: application/json
   ```

### 4. Format Respons JSON Seragam
Frontend tidak akan pernah menerima respon berupa halaman HTML saat terjadi error. Semua respons API mengikuti amplop standar:

* **Respons Sukses (HTTP 200/201):**
  ```json
  {
    "success": true,
    "message": "Operasi berhasil.",
    "data": { ... },
    "meta": { "current_page": 1, "last_page": 1, "per_page": 25, "total": 10 }
  }
  ```
* **Respons Error (HTTP 4xx / 5xx):**
  ```json
  {
    "success": false,
    "message": "Pesan error untuk user.",
    "data": null,
    "errors": { "field_name": ["Detail pesan validasi."] },
    "code": "error_code_spesifik"
  }
  ```

### 5. Header & Aturan Wajib untuk Frontend
* **`Accept: application/json`:** Wajib dikirim di seluruh request agar Laravel selalu merespons JSON envelope.
* **`Idempotency-Key: <UUID>`:** Wajib dikirim berupa UUID acak unik pada transaksi penting agar tidak terjadi eksekusi dobel bila user menekan tombol submit berkali-kali:
  * `POST /api/orders` (buat order baru)
  * `POST /api/orders/{order}/items` (tambah item)
  * `POST /api/qr/{token}/orders` & `/items` (QR customer)
  * `POST /api/orders/{order}/payments/*` (pembayaran QRIS & manual)
  * `POST/DELETE /api/orders/{order}/bill-splits`
* **Handling Status HTTP Penting di FE:**
  * `401 Unauthorized`: Token habis / tidak valid → Arahkan ke halaman login.
  * `423 Locked (`code: session_locked`)`: Sesi kasir/waiter terkunci setelah 15 menit tanpa aktivitas → Tampilkan popup/modal PIN unlock untuk memanggil `POST /api/auth/unlock`.
  * `422 Unprocessable Content`: Validasi form gagal → Tampilkan pesan dari properti `errors` ke form UI.
  * `403 Forbidden`: Role/permission/outlet tidak sesuai.
  * `409 Conflict`: Konflik state bisnis (contoh: meja sudah terisi atau kategori menu masih memiliki item).

### 6. Alur Khusus Setelah Login (Multi-Outlet & Password)
* **Staff Outlet (Kasir, Waiter, Kitchen, Bar):** Langsung otomatis terikat ke outlet penugasannya (`current_outlet`).
* **Admin Pusat (`admin@jameja.test`):** Menerima `requires_outlet_selection: true`. Frontend harus memunculkan pemilih outlet dan mengirim `PUT /api/auth/outlet` dengan body `{ "outlet_id": <id> }` sebelum mengakses endpoint bisnis.
* **Wajib Ganti Password:** Jika login mengembalikan `must_change_password: true`, arahkan user ke form ganti password (`POST /api/auth/change-password`).

### 7. Akun Demo Cepat untuk Uji Coba FE
Jalankan `php artisan migrate:fresh --seed` (atau `.\scripts\docker-dev.ps1 fresh`), lalu login dengan:
* **Admin (Super Admin):** `admin@jameja.test` | Password: `password` (wajib pilih outlet setelah login)
* **Kasir:** `kasir.pusat@jameja.test` | Password: `password` | PIN: `1234`
* **Waiter:** `waiter.pusat@jameja.test` | Password: `password` | PIN: `1234`
* **Kitchen (KDS Dapur):** `kitchen.pusat@jameja.test` | Password: `password`
* **Bar (KDS Bar):** `bar.pusat@jameja.test` | Password: `password`

## Auth & security

Endpoint publik:

| Method | Endpoint | Keterangan |
|---|---|---|
| POST | `/api/auth/login` | email + password, rate limit `login` |
| POST | `/api/auth/login-pin` | email + PIN (kasir/waiter), lock 5x salah |
| POST | `/api/auth/forgot-password` | kirim link reset ke `FRONTEND_URL` |
| POST | `/api/auth/reset-password` | reset token dari email |

Endpoint terautentikasi (`Authorization: Bearer <token>` atau cookie SPA):

| Method | Endpoint | Middleware tambahan |
|---|---|---|
| GET | `/api/auth/me` | — |
| POST | `/api/auth/logout` | — |
| POST | `/api/auth/unlock` | `throttle:unlock` |
| POST | `/api/auth/change-password` | `session.unlocked` |
| GET | `/api/outlets` | `session.unlocked`, `password.changed` |
| PUT | `/api/auth/outlet` | `session.unlocked`, `password.changed` |

- Login mengembalikan `token`, `user` (dengan `roles`), `current_outlet`,
  `requires_outlet_selection`, dan `must_change_password`.
- Staff otomatis memakai outlet yang ditugaskan; admin wajib memilih lewat
  `PUT /api/auth/outlet`. Konteks disimpan per device (token/session).
- Sesi terkunci otomatis setelah `AUTH_SESSION_LOCK_MINUTES` (default 15) tanpa
  aktivitas. Endpoint bisnis membalas `423` dengan `code: session_locked`.
- Akun dengan `must_change_password` hanya boleh mengakses `me`, `logout`,
  `unlock`, dan `change-password` sampai password diganti.
- Error penting memakai `code`: `invalid_credentials`, `account_inactive`,
  `invalid_pin`, `pin_locked`, `password_change_required`, `session_locked`,
  `outlet_required`, `outlet_forbidden`, `password_reset_failed`.

Channel realtime private (Reverb) — semua juga mengecek akses outlet:

| Channel | Role |
|---|---|
| `outlet.{id}.kds.kitchen` | admin, kitchen |
| `outlet.{id}.kds.bar` | admin, bar |
| `outlet.{id}.tables` | admin, kasir, waiter |
| `outlet.{id}.orders` | admin, kasir, waiter |
| `outlet.{id}.cashier` | admin, kasir |
| `outlet.{id}.waiter` | admin, waiter |

`/broadcasting/auth` memakai `web` + `auth:sanctum` + lock/password middleware.
Token Echo dikirim lewat header `Authorization: Bearer ...`; SPA memakai cookie
+ CSRF seperti biasa.

Kontrak lengkap channel, daftar event, dan contoh payload ada di
[docs/realtime.md](docs/realtime.md). Broadcast diproses worker pada queue `realtime`
dengan supervisor Horizon terpisah dari `printing` dan `default`.

## Observability (Pulse & log terstruktur)

Pulse aktif secara default (`PULSE_ENABLED=true`) dan tersedia di `/pulse`. Dashboard
hanya dapat diakses admin; pada `APP_ENV=local` semua pengguna diizinkan agar mudah
dipakai saat development. Worker `pulse:check` berjalan sebagai service Docker `pulse`
untuk merekam metrik server. Tanpa Docker jalankan `php artisan pulse:check` di
terminal terpisah. Konfigurasi recorder ada di `config/pulse.php`. Pada Windows native,
metrik server Pulse terbatas karena `wmic` tidak tersedia; gunakan service Docker
`pulse` untuk hasil lengkap.

Log aplikasi memakai channel JSON harian (`LOG_STACK=json`) di
`storage/logs/laravel.json.log`. Setiap request mendapat `X-Request-ID` (dipakai ulang
jika header masuk valid, atau dibuat UUID baru), header yang sama dikembalikan pada
respons sukses maupun error. Nilai tersebut masuk ke `Context` sehingga otomatis
muncul di log lain dan ikut terbawa ke queued job. Log penyelesaian request berisi
`request_id`, method, path, status, durasi, user, dan outlet; path `/api/health`,
`/up`, dan `/pulse*` tidak dicatat agar tidak membanjiri log.

```env
LOG_STACK=json
LOG_JSON_STACKTRACES=true
LOG_HTTP_REQUESTS=true
PULSE_ENABLED=true
```

Gunakan `request_id` sebagai kata kunci pertama saat menelusuri masalah. Request body,
token, dan data pembayaran tidak dicatat. Set `LOG_HTTP_REQUESTS=false` bila log akses
per request tidak diperlukan. Saat deploy, pastikan `storage/logs` dapat ditulis dan
lakukan rotasi/retensi file JSON sesuai kebijakan operasional.

## Menu & foto cloud

Katalog menu bersifat global (tidak terikat outlet). Semua endpoint memerlukan
`auth:sanctum`, `session.unlocked`, dan `password.changed`; endpoint baca memakai
permission `menu.view`, endpoint ubah memakai `menu.manage`.

| Method | Endpoint | Keterangan |
|---|---|---|
| GET/POST | `/api/menu-categories` | daftar / buat kategori |
| GET/PUT/PATCH/DELETE | `/api/menu-categories/{category}` | detail / ubah / hapus kategori |
| GET/POST | `/api/menus` | daftar / buat menu |
| GET/PUT/PATCH/DELETE | `/api/menus/{menu}` | detail / ubah / hapus menu |
| POST/DELETE | `/api/menus/{menu}/photo` | unggah / hapus foto menu |

Filter daftar menu: `category_id`, `station` (`kitchen`/`bar`), `is_available`,
dan `search`. Kategori yang masih memiliki menu tidak bisa dihapus (`409`).

Station tujuan tidak lagi dipilih manual per menu. Setiap kategori memiliki
`station` (`kitchen`/`bar`), dan station menu mengikuti kategorinya secara otomatis.
Mengubah station kategori akan menyinkronkan semua menu di kategori tersebut.

| Method | Endpoint | Keterangan |
|---|---|---|
| GET | `/api/stations` | daftar station + kategori & jumlah menu |
| GET | `/api/stations/{station}` | detail station |
| PUT | `/api/stations/{station}` | pindahkan kategori (`menu_category_ids`) ke station |

Endpoint baca station memakai `menu.view`; endpoint ubah memakai `menu.manage`.

Foto menu selalu disimpan ke disk cloud `MENU_PHOTO_DISK` (default `s3`), bukan ke
server aplikasi. Path objek: `menus/{menu_id}/{uuid}.{ext}`. Konfigurasi S3/R2 ada
di `.env.example` (`AWS_*`); untuk R2 isi `AWS_ENDPOINT`, `AWS_DEFAULT_REGION=auto`,
dan `AWS_USE_PATH_STYLE_ENDPOINT=true`. Bucket harus dapat dibaca publik atau
memakai `AWS_URL`/custom domain agar `photo_url` dapat diakses frontend.

## Staff & role

Akun staff selalu dikelola pada outlet aktif (`outlet.selected`) dan memerlukan
permission `users.manage` (admin). Akun admin pusat tidak dikelola lewat endpoint
ini. Role staff yang dapat diberikan: `kasir`, `waiter`, `kitchen`, dan `bar`.

| Method | Endpoint | Keterangan |
|---|---|---|
| GET | `/api/users` | daftar akun staff outlet aktif |
| GET | `/api/users/roles` | pilihan role staff |
| POST | `/api/users` | buat akun staff |
| GET | `/api/users/{user}` | detail akun staff |
| PUT/PATCH | `/api/users/{user}` | ubah profil / reset password / status aktif |
| PUT | `/api/users/{user}/role` | beri atau ubah role staff |
| DELETE | `/api/users/{user}` | nonaktifkan akun staff |

Filter daftar staff: `role`, `is_active`, dan `search` (nama/email/telepon).
Password baru wajib diganti saat login berikutnya. Menonaktifkan akun mencabut
seluruh token perangkat dan akun tidak bisa login lagi.

## Area, meja & QR

Area dan meja selalu terikat ke outlet aktif (`outlet.selected`). Semua endpoint
memerlukan `auth:sanctum`, `session.unlocked`, dan `password.changed`; endpoint
baca memakai permission `tables.view`, endpoint ubah dan QR memakai `tables.manage`.

| Method | Endpoint | Keterangan |
|---|---|---|
| GET/POST | `/api/areas` | daftar / buat area |
| GET/PUT/PATCH/DELETE | `/api/areas/{area}` | detail / ubah / hapus area |
| GET/POST | `/api/tables` | daftar / buat meja |
| GET/PUT/PATCH/DELETE | `/api/tables/{table}` | detail / ubah / hapus meja |
| GET | `/api/tables/{table}/qr` | metadata QR + payload + SVG |
| GET | `/api/tables/{table}/qr.svg` | unduh SVG (`?inline=1` untuk cetak) |

Filter daftar meja: `area_id`, `status`, `is_active`, dan `search` (kode/nama).
Kode meja unik per outlet dan area harus berasal dari outlet yang sama. Area yang
masih memiliki meja tidak bisa dihapus (`409`). Meja yang punya pesanan aktif atau
riwayat pesanan juga tidak bisa dihapus (`409`); nonaktifkan lewat `is_active`.
`qr_token` hanya dikembalikan ke pengguna dengan `tables.manage`.

QR berisi URL `QR_BASE_URL?table={code}&token={qr_token}` (token dibuat otomatis
jika belum ada). Ukuran, margin (dalam modul QR), dan error correction diatur lewat
`QR_CODE_SIZE`, `QR_CODE_MARGIN`, dan `QR_CODE_ERROR_CORRECT_LEVEL`.

## Sesi meja, status & QR otomatis

Sesi meja direpresentasikan oleh satu `Order` aktif per meja. Endpoint sesi berada
di outlet aktif; endpoint QR publik memakai `throttle:qr`.

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| POST | `/api/tables/{table}/open` | `orders.create` | Buka sesi baru dan ubah meja jadi terisi |
| POST | `/api/tables/{table}/move` | `orders.edit` | Pindahkan sesi aktif ke meja lain yang tersedia |
| POST | `/api/tables/{table}/close` | `tables.close` | Tutup sesi (wajib lunas) dan ubah meja jadi tersedia |
| POST | `/api/tables/{table}/force-close` | `tables.close` | Tutup paksa sesi nyangkut dengan alasan wajib + audit |
| GET | `/api/tables/{table}/summary` | `tables.view` | Ringkasan status, sesi aktif, daftar pesanan, total tagihan |
| PUT | `/api/tables/{table}/status` | `orders.edit` | Ubah status meja sesuai alur yang sah |
| POST | `/api/qr/{token}/session` | publik | Resolve QR; buat sesi otomatis jika opsi aktif |

Alur status meja: `available -> occupied -> ordering -> processing -> ready -> payment -> paid -> available`.
Status `paid` berarti pembayaran sudah lunas tetapi sesi belum ditutup. Status ini hanya
dibuat oleh service pembayaran setelah settlement/refund; endpoint ubah status manual
menolak target `paid`. Endpoint status hanya menerima perpindahan tengah; `occupied`
dibuat lewat endpoint buka meja, `paid` lewat pembayaran, dan `available` lewat endpoint
tutup meja. Perpindahan yang melompat atau mundur ditolak (`409`). Transisi ke `payment`
memerlukan permission `payments.process`.

Pindah meja memindahkan order aktif beserta seluruh item/tagihannya ke meja tujuan
(`target_table_id`) tanpa membuat order baru. Meja asal kembali `available`, meja tujuan
mengikuti status meja asal, dan kedua perubahan disiarkan lewat `table.status.changed`.
Meja tujuan wajib berada di outlet yang sama, aktif, `available`, tidak memiliki sesi
aktif, dan tidak tergabung dalam grup meja. Sesi yang sudah menjadi bagian grup meja
harus dibubarkan terlebih dahulu sebelum dipindahkan.

Tutup meja menolak sesi yang belum berstatus pembayaran `paid` (`409`). Setelah
lunas, order aktif ditandai `paid`, `closed_at`/`closed_by` diisi, lalu meja
kembali `available` ([10.12]). Order yang direfund tidak dapat ditutup sebagai
lunas; batalkan order tersebut agar meja kembali tersedia.

Tutup paksa ([11.20]) menerima `reason` wajib (3-500 karakter). Jika sesi sudah lunas,
sesi ditutup normal. Jika belum lunas, order menjadi `cancelled`, payment `pending`
ditandai `failed` dengan `failure_reason=force_closed`, record pembayaran lain tetap
disimpan, permintaan layanan yang masih pending dibatalkan, dan meja/grup dikembalikan
ke `available`. Aksi ini memerlukan `tables.close` dan dicatat di Activitylog dengan
`action_type=force_close_table`.

Set `TABLE_AUTO_OPEN_SESSION_ON_QR=true` agar `POST /api/qr/{token}/session` membuat
sesi otomatis saat QR pertama dipakai (tanpa staff). Jika opsi nonaktif, endpoint
mengembalikan `409` dengan code `auto_session_disabled`. Pemanggilan berulang saat
sesi sudah aktif bersifat idempotent dan tidak membuat order baru.

Setiap perubahan status meja disiarkan ke channel privat
`outlet.{id}.tables` sebagai event `table.status.changed` berisi status baru,
status sebelumnya, dan `session_id` (Reverb).

## Permintaan layanan meja

Pelanggan dapat memanggil pelayan atau meminta bill dari halaman QR tanpa login
([11.15], [11.16]). Endpoint publik memakai `throttle:qr`; request bill wajib memiliki
sesi aktif, sedangkan panggilan pelayan boleh dilakukan saat meja belum memiliki sesi.

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| POST | `/api/qr/{token}/call-waiter` | publik | Panggil pelayan; body opsional `notes` |
| POST | `/api/qr/{token}/request-bill` | publik | Minta bill; wajib ada sesi aktif |
| GET | `/api/service-requests` | `tables.view` | Kotak masuk semua request (filter `type`, `status`, `dining_table_id`, `per_page`) |
| PATCH | `/api/service-requests/{serviceRequest}` | `tables.view` | Tandai `completed`/`cancelled` + `resolution_notes` |
| GET | `/api/cashier/inbox` | `payments.process` | Request bill `pending` untuk kasir |

Status request: `pending`, `completed`, `cancelled`. Satu meja hanya boleh memiliki
satu request `pending` per tipe; pengiriman ulang menaikkan `request_count` dan tidak
membuat event baru. Request baru disiarkan sebagai `service.requested`, perubahan
status sebagai `service.request.updated`. Request bill tidak mengubah status meja
secara otomatis.

## Gabung meja (Table Groups)

Kasir dan waiter dapat menggabungkan dua atau lebih meja (`table_ids`) menjadi satu
grup meja untuk rombongan tamu. Satu grup meja berbagi satu sesi pesanan aktif yang
sama (`table_group_id`).

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/api/table-groups` | `tables.view` | Daftar grup meja outlet (filter: `status`) |
| GET | `/api/table-groups/{tableGroup}` | `tables.view` | Detail grup meja, daftar meja, dan sesi aktif |
| POST | `/api/table-groups` | `orders.create` | Gabungkan 2+ meja menjadi satu grup baru |
| POST | `/api/table-groups/{tableGroup}/tables` | `orders.create` | Tambah meja tersedia ke grup meja aktif |
| DELETE | `/api/table-groups/{tableGroup}/tables/{table}` | `orders.create` | Lepaskan satu meja dari grup meja |
| POST | `/api/table-groups/{tableGroup}/dissolve` | `orders.create` | Bubarkan grup meja secara manual |

Aturan penggabungan meja:
- Minimal 2 meja dalam satu outlet yang sama.
- Meja dapat digabungkan saat semua meja masih tersedia (`available`), atau saat
  maksimal **satu** meja sudah memiliki sesi aktif. Meja lainnya yang digabungkan wajib
  berstatus `available`.
- Jika salah satu meja sudah memiliki sesi aktif, sesi tersebut otomatis menjadi sesi
  bersama grup, dan status meja-meja anggota diselaraskan (misal `occupied`).
- Menambahkan meja baru ke grup aktif menyelaraskan status meja baru dengan grup.
- Melepaskan meja dari grup mengembalikan meja tersebut ke status `available`. Jika
  meja yang tersisa di grup kurang dari 2 meja, grup meja otomatis ditutup.
- Menutup sesi meja lunas (`POST /api/tables/{table}/close`) atau membatalkan pesanan
  pada meja grup otomatis menutup grup meja dan mengembalikan seluruh meja anggota
  ke status `available`.
- Setiap sinkronisasi status meja pada grup disiarkan secara realtime melalui event
  `table.status.changed`.

## Pesanan & KDS

Order tetap menjadi satu bill/sesi per meja. Item pesanan disimpan di `order_items`
dengan snapshot nama, harga, dan station menu agar riwayat tidak berubah saat menu
diedit atau dihapus. POST pembuatan order dan tambah item wajib mengirim header
`Idempotency-Key`; key yang sama akan memutar ulang respons tanpa membuat data ganda.

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/api/orders` | `orders.view` / KDS view | Snapshot daftar order (filter status, pembayaran, station, meja, pencarian) |
| GET | `/api/orders/{order}` | `orders.view` / KDS view | Detail order beserta item |
| POST | `/api/orders` | `orders.create` | Buat order staff (kasir/waiter) beserta item |
| POST | `/api/orders/{order}/items` | `orders.edit` | Tambah item ke bill yang sama |
| PATCH | `/api/orders/{order}/status` | `orders.edit` / KDS station | Ubah status operasional order |
| POST | `/api/orders/{order}/cancel` | `orders.cancel` | Batalkan order disertai alasan |
| POST | `/api/qr/{token}/orders` | publik | Buat order QR; mengikuti `TABLE_AUTO_OPEN_SESSION_ON_QR` |
| POST | `/api/qr/{token}/orders/items` | publik | Tambah item QR ke sesi meja aktif |

Alur status order: `new -> preparing -> ready -> served`. Status order `paid` hanya
dibuat lewat penutupan meja, sedangkan status pembayaran `paid` hanya lewat callback
gateway yang tervalidasi. `cancelled` dibuat lewat endpoint pembatalan.
Perpindahan yang melompat/mundur ditolak (`409`). KDS dapur/bar hanya dapat mengubah
order yang memiliki item untuk station-nya, dan hanya sampai `preparing`/`ready`.
Menambah item ke order `served` akan mengembalikan order ke `new` agar masuk KDS lagi.

`GET /api/orders` menyediakan snapshot awal untuk POS/KDS (mis. `?active=true` atau
`?station=kitchen`), lalu perubahan lanjutan diterima lewat event realtime. User KDS
hanya melihat order yang memiliki item station-nya dan item yang dikembalikan juga
difilter ke station tersebut. Detail query dan contoh respons ada di
[docs/api.md](docs/api.md).

Menu dengan `is_available=false` ditolak (`422`) saat create/tambah item. Status meja
ikut disinkronkan: `ordering` saat order dibuat, `processing` saat preparing, `ready`
saat ready, `payment` saat served, `paid` saat lunas, dan `available` saat dibatalkan
atau ditutup. Pembatalan menyimpan pelaku, alasan, dan waktu di Activitylog
(`sensitive_action`, `action_type=cancel_order`).

Event realtime: `order.submitted` ke `outlet.{id}.orders`, `order.ticket.created` ke
`outlet.{id}.kds.kitchen` / `outlet.{id}.kds.bar`, `order.status.changed` ke POS
serta KDS station terkait, `payment.status.changed` ke POS serta layar meja,
`cashier.payment.received` ke channel kasir saat QRIS lunas,
`service.requested`/`service.request.updated` ke channel meja serta waiter/kasir,
dan `waiter.order.ready` ke channel waiter saat pesanan siap diantar. Semuanya dikirim
lewat queue `realtime` melalui Horizon.

## Pajak, service charge & pembulatan

Pengaturan operasional disimpan per outlet dan hanya dapat diubah admin dengan
permission `outlets.manage`. Tarif disalin sebagai snapshot ke setiap order baru,
sehingga perubahan pengaturan tidak mengubah total sesi yang sedang berjalan
([10.11]).

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/api/settings/operational` | `outlets.manage` | Baca tarif outlet aktif |
| PUT | `/api/settings/operational` | `outlets.manage` | Ubah pajak, service charge, pembulatan, mode bayar |

Payload: `tax_percent`, `service_charge_percent` (0–100), dan `rounding_increment`
(0–10000 rupiah; `0` berarti tanpa pembulatan). Field `pay_at_end` (boolean, default `true`) menentukan
mode pembayaran: `true` berarti bayar di akhir setelah makan, `false` berarti bayar di
awal. Field ini opsional saat update agar klien lama tetap kompatibel; bila dihilangkan,
nilai sebelumnya dipertahankan. Rumus perhitungan:

```text
dasar      = max(0, subtotal - diskon)
service    = bulatkan(dasar * service_charge_percent / 100)
pajak      = bulatkan((dasar + service) * tax_percent / 100)
sebelum    = dasar + service + pajak
total      = pembulatan terdekat dari sebelum ke kelipatan rounding_increment
rounding   = total - sebelum
```

Respons order menyertakan `service_charge_percent`, `service_charge_amount`,
`tax_percent`, `tax_amount`, `rounding_increment`, dan `rounding_amount`
(`rounding_amount` bisa negatif bila dibulatkan ke bawah). Pajak dihitung setelah
service charge, dan seluruh nominal disimpan sebagai integer rupiah.

## Pembayaran QRIS, Split Bill, dan Pembayaran Sebagian

Pembayaran memakai Midtrans Core API QRIS dinamis melalui kontrak
`PaymentGateway`. Kasir membuat QR dari endpoint order; status `paid` hanya dapat
dibuat oleh callback Midtrans yang signature-nya valid. Callback duplikat aman
diproses berkali-kali dan pembayaran gagal tidak menutup sesi meja. QR lama
direkonsiliasi dan dibatalkan di gateway sebelum QR pengganti dibuat. Pembatalan
order juga menolak (`502`/`409`) bila QRIS pending belum dapat dipastikan batal.

Tagihan dapat dibagi per item atau per orang sebelum ada pembayaran, dan kasir dapat
mencatat pembayaran manual sebagian. Nominal split dihitung server-side dan selalu
berjumlah sama dengan total order. `orders.paid_amount` menyimpan akumulasi
pembayaran, sedangkan status order dapat menjadi `partially_paid` sampai lunas.

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/api/orders/{order}/payments` | `orders.view` | Riwayat/status pembayaran |
| POST | `/api/orders/{order}/payments/qris` | `payments.process` | Buat/pakai ulang QRIS |
| POST | `/api/orders/{order}/payments/manual` | `payments.process` | Catat pembayaran cash/card |
| POST | `/api/orders/{order}/payments/refund` | `payments.refund` | Refund penuh pembayaran lunas |
| GET | `/api/orders/{order}/bill-splits` | `orders.view` | Daftar split bill |
| POST | `/api/orders/{order}/bill-splits` | `payments.process` | Bagi tagihan per item/orang |
| DELETE | `/api/orders/{order}/bill-splits` | `payments.process` | Hapus split bill |
| POST | `/api/webhooks/payment` | publik + signature | Callback Midtrans |

Refund penuh otomatis hanya tersedia untuk admin (`payments.refund`) pada order
dengan satu pembayaran gateway. Status baru menjadi `refunded` setelah Midtrans
mengonfirmasi refund; kegagalan gateway membalas `502` dan pembayaran tetap `paid`.
Refund dicatat di Activitylog, dan order yang sudah direfund boleh dibatalkan.
Pembayaran manual, sebagian, atau majemuk harus direfund manual.

Perubahan status pembayaran dikirim realtime sebagai `payment.status.changed` ke
channel `outlet.{id}.orders` dan `outlet.{id}.tables`. Saat pelanggan menyelesaikan
QRIS, kasir juga menerima `cashier.payment.received` di channel
`outlet.{id}.cashier` ([10.14]). Settlement yang membuat order lunas juga mengubah
meja (dan seluruh meja dalam grup aktif) menjadi `paid` tanpa menutup sesi; refund
penuh mengembalikan meja aktif dari `paid` ke `payment` ([11.19]).

Konfigurasi ada di `config/payment.php` dan `.env.example` (`MIDTRANS_*`). Detail
alur status, signature, dan idempotensi ada di [docs/payments.md](docs/payments.md).

## Shift kasir & rekonsiliasi kas

Shift menjadi pembatas periode kasir dan rekonsiliasi uang fisik. Satu outlet hanya
boleh memiliki satu shift terbuka pada satu waktu. Saat membuka shift, kasir mengisi
modal awal (`opening_cash`); saat menutup shift, kasir mengisi uang fisik yang dihitung
(`counted_cash`) dan opsional rincian pecahan (`cash_breakdown`).

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/api/shifts/active` | `payments.process` | Shift yang sedang terbuka di outlet aktif |
| POST | `/api/shifts/open` | `payments.process` | Buka shift baru (`opening_cash`, `opening_notes`) |
| POST | `/api/shifts/{shift}/close` | `payments.process` | Tutup shift dan rekonsiliasi kas |
| GET | `/api/shifts` | `reports.view` | Riwayat shift (filter `status`, `from`, `to`, `per_page`) |
| GET | `/api/shifts/{shift}` | `reports.view` | Detail shift |
| GET | `/api/shifts/{shift}/report` | `reports.view` | Ringkasan laporan per shift |
| GET | `/api/reports/shifts/{shift}` | `reports.view` | Alias laporan per shift |

Payload tutup shift: `counted_cash` (wajib), `cash_breakdown` (opsional), dan
`closing_notes` (opsional). Format `cash_breakdown` adalah objek nominal ke jumlah
lembar/koin, misalnya `{"100000": 5, "50000": 1}`. Bila `cash_breakdown` dikirim,
totalnya wajib sama dengan `counted_cash`; selisih menghasilkan `422`.

Rumus rekonsiliasi:

```text
total_sales      = pembayaran dengan paid_at di dalam periode shift
cash_sales       = pembayaran metode cash pada periode tersebut
total_refunds    = refund dengan refunded_at di dalam periode shift
cash_refunds     = refund metode cash pada periode tersebut
non_cash_sales   = total_sales - cash_sales
net_sales        = total_sales - total_refunds
expected_cash    = opening_cash + cash_sales - cash_refunds
cash_difference  = counted_cash - expected_cash
```

`total_orders` menghitung order unik yang memiliki pembayaran pada periode shift.
Pembayaran pending/gagal tidak dihitung. Laporan shift terbuka dihitung real-time,
sedangkan shift tertutup memakai snapshot saat closing. `cash_difference` positif
berarti kas lebih (`over`), negatif berarti kas kurang (`short`), dan nol berarti
seimbang (`balanced`).

## Laporan penjualan & ekspor

Laporan menggunakan pembayaran dengan `paid_at` pada periode sebagai pendapatan dan
refund dengan `refunded_at` sebagai pengurang. Pembayaran pending/gagal tidak dihitung.
Order dihitung unik berdasarkan pembayaran pada periode, dan menu/kategori dihitung
dari item order yang sudah memiliki pembayaran (order batal dikecualikan).

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/api/reports/sales` | `reports.view` | Penjualan harian/bulanan (`period=daily\|monthly`, `from`, `to`) |
| GET | `/api/reports/menus` | `reports.view` | Menu terlaris (`from`, `to`, `limit` 1-100, default 10) |
| GET | `/api/reports/categories` | `reports.view` | Penjualan per kategori (`from`, `to`) |
| GET | `/api/reports/payment-methods` | `reports.view` | Total bruto, refund, dan neto per metode |

Periode default adalah awal bulan berjalan sampai hari ini. Rentang maksimal 366 hari.
Laporan penjualan mengembalikan `summary` dan `series` (satu baris per hari/bulan),
termasuk penjualan bruto, refund, neto, jumlah order, rata-rata order, tunai, dan
non-tunai. Ringkasan juga menyertakan total pajak, service charge, dan diskon dari
order yang terbayar pada periode tersebut.

Semua endpoint menerima `format=csv` atau `format=xlsx` untuk mengunduh laporan.
Export CSV memakai UTF-8 dengan BOM agar terbuka benar di Excel; XLSX dibuat tanpa
dependency tambahan dan berisi satu sheet data.

## Cetak tiket

Jika `PRINT_AGENT_ENABLED=true`, tiket dapur/bar dimasukkan ke queue `printing` dan
dikirim worker ke print agent secara HTTP. Request order tidak menunggu printer.
Agent dapat dilindungi `PRINT_AGENT_TOKEN`; dari Docker gunakan URL
`host.docker.internal`.

Kerangka struk pembayaran (`PrintReceipt` dan `ReceiptPrinter`) sudah disiapkan,
tetapi belum di-dispatch oleh alur pembayaran dan masih dimatikan lewat
`PRINT_RECEIPT_ENABLED=false` ([10.13]). Kontrak agent, payload, retry, dan
konfigurasi ada di [docs/printing.md](docs/printing.md).

## Cara jalan (Docker — full stack)

Docker Compose menjalankan seluruh stack: Laravel, Horizon, Pulse worker, Reverb,
PostgreSQL 18, Redis 8, dan Mailpit. Service `init` otomatis menjalankan
`composer install`, migrasi, dan seeder sebelum aplikasi start.

```powershell
.\scripts\docker-dev.ps1 up
.\scripts\docker-dev.ps1 ps
.\scripts\docker-dev.ps1 logs init app horizon pulse reverb
```

| Service | URL / Port | Keterangan |
|---|---|---|
| API | http://localhost:8000 | health: `/api/health`, docs: `/docs/api`, Pulse: `/pulse` |
| Reverb | `ws://localhost:8080` | key: `jameja-local-key-0123456789abcdef` |
| Mailpit | http://localhost:8025 | SMTP: `localhost:1025` |
| PostgreSQL | `localhost:5432` | DB/user: `jameja`, password: `secret` |
| Redis | `localhost:6379` | cache, session, queue, Horizon |
| Pulse worker | — | `php artisan pulse:check` untuk metrik server |

`docker-compose.yml` meng-override env koneksi DB/Redis/Reverb/Mailpit, jadi tidak
perlu mengubah `.env` untuk mode Docker. Untuk reset total (DB, Redis, vendor):

```powershell
.\scripts\docker-dev.ps1 down -v
.\scripts\docker-dev.ps1 up
```

Command wrapper yang tersedia: `up`, `down`, `restart`, `ps`, `logs`, `shell`,
`artisan`, `composer`, `test`, `analyse`, `format`, `fresh`, `migrate`, dan `seed`.

```powershell
.\scripts\docker-dev.ps1 artisan migrate:status
.\scripts\docker-dev.ps1 composer require vendor/package
.\scripts\docker-dev.ps1 test
.\scripts\docker-dev.ps1 fresh
```

Jika PowerShell memblokir eksekusi script:

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\docker-dev.ps1 ps
```

## Quality gates (wajib hijau sebelum merge)

```powershell
.\scripts\docker-dev.ps1 format    # Pint
.\scripts\docker-dev.ps1 analyse   # Larastan / PHPStan level 6
.\scripts\docker-dev.ps1 test      # Pest
```

CI: `.github/workflows/backend-ci.yml` (Pint → Larastan → Pest).

## Konvensi API

- Envelope seragam via `App\Support\ApiResponse`:
  `{success, message, data, errors?, meta?}`. Error API selalu JSON, tidak pernah HTML.
- Rate limit: `throttle:api` (120/mnt per user/IP), `throttle:qr` (30/mnt/IP, endpoint QR publik),
  `throttle:login` (10/mnt + 30/jam), `throttle:pin-login` (5/mnt per email+IP),
  `throttle:password-reset` (5/mnt), `throttle:unlock` (10/mnt).
- Idempotency: header `Idempotency-Key` wajib pada POST pembuatan order/tambah item;
  pembuatan QRIS memakai key opsional. Respons yang sama diputar ulang bila key
  dipakai ulang (middleware `idempotency`). Callback payment dilindungi idempotensi
  database, bukan header.

## Branch & commit

- Branch: `main` (proteksi, via PR) · `develop` · `feature/<nomor-task>-<slug>` (cth `feature/01-8-sanctum`).
- Commit (Conventional): `feat:`, `fix:`, `chore:`, `docs:`, `test:`, `refactor:`.
- Definition of Done: di-review, CI hijau, ada test untuk fitur baru, tanpa error baru di Sentry.

## Catatan Windows

- Environment utama adalah Docker (PHP 8.5). PHP lokal saat ini 8.4 dan **tidak boleh**
  dipakai untuk `composer install`, test, atau quality gates proyek ini.
- `laravel/horizon` ter-install tapi **tidak bisa jalan di Windows** (butuh ekstensi
  `pcntl`/`posix`). Horizon hanya berjalan lewat Docker service `horizon` atau Linux/CI.
- Gunakan `.\scripts\docker-dev.ps1` untuk seluruh command aplikasi dan dependency.
- Jangan memakai `--ignore-platform-reqs` sebagai solusi permanen; itu menyembunyikan
  ketidakcocokan PHP dan extension.
