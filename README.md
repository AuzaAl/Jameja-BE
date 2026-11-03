# JaMeja-BE — Backend (Laravel 13 + PHP 8.5)

Backend API untuk **JaMeja** (POS restoran dine-in + QR table ordering).
Pasangan repo: `Jameja-Fe` (Next.js). Dokumen stack: `STACK.md` di repo induk.

## Tech (ringkas)

| Lapisan | Pilihan |
|---|---|
| Framework | Laravel 13 (PHP 8.5; minimal 8.5) |
| Auth | Sanctum 4 (SPA cookie + device token) |
| DB | SQLite (lokal) → PostgreSQL 18 (prod) |
| Cache/Queue | Database (lokal) → Redis 8 (prod) |
| Realtime | Reverb (WebSocket) |
| Queue UI | Horizon (Linux/Docker saja — butuh `pcntl`/`posix`) |
| RBAC + audit | Spatie Permission 8 + Activitylog 5 |
| API docs | Scramble (`/docs/api`, JSON di `/docs/api.json`) |
| Observability | Pulse (`/pulse`), Telescope (`/telescope`, dev saja) |
| Quality | Pest 4 + Pint + Larastan (PHPStan level 6) |

## Cara jalan (Windows / Laragon)

```powershell
cd C:\AuzaCode\JaMeja\Jameja-BE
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
AUTH_PIN_MAX_ATTEMPTS=5
AUTH_PIN_LOCK_MINUTES=5
AUTH_SESSION_LOCK_MINUTES=15
```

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

`/broadcasting/auth` memakai `web` + `auth:sanctum` + lock/password middleware.
Token Echo dikirim lewat header `Authorization: Bearer ...`; SPA memakai cookie
+ CSRF seperti biasa.

## Cara jalan (Docker — Postgres + Redis + Mailpit)

```powershell
docker compose up -d postgres redis mailpit
# .env: DB_CONNECTION=pgsql, DB_HOST=127.0.0.1, DB_PORT=5432,
#       DB_DATABASE=jameja, DB_USERNAME=jameja, DB_PASSWORD=secret,
#       CACHE_STORE=redis, QUEUE_CONNECTION=redis, REDIS_HOST=127.0.0.1
php artisan migrate
docker compose up reverb horizon   # realtime + queue worker (Linux container)
```

Mailpit UI: http://localhost:8025 · Reverb WS: `ws://localhost:8080`.

## Quality gates (wajib hijau sebelum merge)

```powershell
composer format    # Pint
composer analyse   # Larastan / PHPStan level 6
composer test      # Pest
```

CI: `.github/workflows/backend-ci.yml` (Pint → Larastan → Pest).

## Konvensi API

- Envelope seragam via `App\Support\ApiResponse`:
  `{success, message, data, errors?, meta?}`. Error API selalu JSON, tidak pernah HTML.
- Rate limit: `throttle:api` (default), `throttle:qr` (30/mnt/IP, endpoint QR publik),
  `throttle:login` (10/mnt + 30/jam), `throttle:pin-login` (5/mnt per email+IP),
  `throttle:password-reset` (5/mnt), `throttle:unlock` (10/mnt).
- Idempotency: kirim header `Idempotency-Key` pada POST order / callback payment;
  respons yang sama diputar ulang bila key dipakai ulang (middleware `idempotency`).

## Branch & commit

- Branch: `main` (proteksi, via PR) · `develop` · `feature/<nomor-task>-<slug>` (cth `feature/01-8-sanctum`).
- Commit (Conventional): `feat:`, `fix:`, `chore:`, `docs:`, `test:`, `refactor:`.
- Definition of Done: di-review, CI hijau, ada test untuk fitur baru, tanpa error baru di Sentry.

## Catatan Windows

- `laravel/horizon` ter-install tapi **tidak bisa jalan di Windows** (butuh ekstensi
  `pcntl`/`posix`). Jalankan Horizon lewat Docker service `horizon` atau di Linux/CI.
- `composer install` di Windows memakai `--ignore-platform-reqs` bila perlu.
