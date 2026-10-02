# JaMeja-BE — Backend (Laravel 13 + PHP 8.4)

Backend API untuk **JaMeja** (POS restoran dine-in + QR table ordering).
Pasangan repo: `Jameja-Fe` (Next.js). Dokumen stack: `STACK.md` di repo induk.

## Tech (ringkas)

| Lapisan | Pilihan |
|---|---|
| Framework | Laravel 13 (PHP 8.3–8.5; dev memakai 8.4) |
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
  `throttle:login` (10/mnt, anti brute-force login).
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
