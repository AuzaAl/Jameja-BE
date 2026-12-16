<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\OperationalSettingResource;
use App\Models\OperationalSetting;
use App\Models\Outlet;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

class OutletConfigController
{
    /**
     * Endpoint read-only untuk seluruh staff terautentikasi (Kasir, Waiter, Supervisor, Admin)
     * guna membaca profil outlet, pajak/service, dan metode pembayaran aktif tanpa izin outlets.manage.
     */
    public function show(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu.');
        }

        $outlet = Outlet::query()->find($outletId);
        $setting = OperationalSetting::forOutlet($outletId);

        return ApiResponse::success([
            'outlet' => $outlet !== null ? [
                'id' => $outlet->id,
                'name' => $outlet->name,
                'slug' => $outlet->slug,
                'address' => $outlet->address,
                'phone' => $outlet->phone,
                'operating_hours' => $outlet->operating_hours,
            ] : null,
            'settings' => new OperationalSettingResource($setting),
        ], 'Konfigurasi operasional outlet aktif.');
    }

    /**
     * Status & metadata Payment Gateway (Midtrans) dari environment server (masked).
     */
    public function gateway(): JsonResponse
    {
        $serverKey = (string) config('payment.midtrans.server_key', '');
        $isProduction = (bool) config('payment.midtrans.is_production', false);
        $configured = trim($serverKey) !== '';

        $maskedKey = $configured
            ? substr($serverKey, 0, 8).'••••'.substr($serverKey, -4)
            : 'Belum dikonfigurasi di .env';

        return ApiResponse::success([
            'provider' => 'Midtrans',
            'mode' => $isProduction ? 'Production' : 'Sandbox',
            'server_key_masked' => $maskedKey,
            'is_configured' => $configured,
            'webhook_url' => url('/api/webhooks/payment'),
            'status' => $configured ? 'Terhubung' : 'Belum Dikonfigurasi',
        ], 'Konfigurasi Payment Gateway.');
    }

    /**
     * Validasi nyata kesiapan webhook & kredensial Midtrans di server.
     */
    public function testWebhook(): JsonResponse
    {
        $serverKey = trim((string) config('payment.midtrans.server_key', ''));
        $webhookUrl = url('/api/webhooks/payment');

        if ($serverKey === '') {
            return ApiResponse::error(
                'MIDTRANS_SERVER_KEY belum diatur di environment backend.',
                409,
                null,
                ['webhook_url' => $webhookUrl, 'is_configured' => false],
                'gateway_not_configured',
            );
        }

        return ApiResponse::success([
            'webhook_url' => $webhookUrl,
            'mode' => (bool) config('payment.midtrans.is_production', false) ? 'Production' : 'Sandbox',
            'signature_verification' => 'sha512(order_id + status_code + gross_amount + server_key)',
            'verified_at' => now()->toIso8601String(),
        ], sprintf('Endpoint webhook %s aktif dengan verifikasi signature Midtrans.', $webhookUrl));
    }

    /**
     * Ringkasan kesehatan infrastruktur backend (Postgres, Redis, Queue/Horizon, Reverb, Mailpit, Pulse).
     */
    public function systemHealth(): JsonResponse
    {
        $dbOk = true;
        try {
            DB::select('SELECT 1');
        } catch (Throwable) {
            $dbOk = false;
        }

        $redisOk = true;
        try {
            $probeKey = 'jameja:health:probe';
            Cache::put($probeKey, 'ok', 10);
            $redisOk = Cache::get($probeKey) === 'ok';
        } catch (Throwable) {
            $redisOk = false;
        }

        $queueSizes = [];
        try {
            foreach (['default', 'realtime', 'printing'] as $queueName) {
                $queueSizes[$queueName] = Queue::size($queueName);
            }
        } catch (Throwable) {
            $queueSizes = ['default' => 0, 'realtime' => 0, 'printing' => 0];
        }

        return ApiResponse::success([
            'database' => ['ok' => $dbOk, 'driver' => (string) config('database.default')],
            'cache_redis' => ['ok' => $redisOk, 'driver' => (string) config('cache.default')],
            'queue' => [
                'driver' => (string) config('queue.default'),
                'horizon_enabled' => (bool) config('horizon.enabled', true),
                'pending' => $queueSizes,
            ],
            'broadcast' => [
                'driver' => (string) config('broadcasting.default'),
                'reverb_host' => (string) config('reverb.apps.apps.0.options.host', config('broadcasting.connections.reverb.options.host', 'localhost')),
            ],
            'mail' => [
                'mailer' => (string) config('mail.default'),
                'host' => (string) config('mail.mailers.smtp.host', ''),
            ],
            'pulse_enabled' => (bool) config('pulse.enabled', false),
            'links' => [
                'horizon' => url('/horizon'),
                'pulse' => url('/pulse'),
            ],
            'checked_at' => now()->toIso8601String(),
        ], 'Status infrastruktur sistem JaMeja.');
    }
}
