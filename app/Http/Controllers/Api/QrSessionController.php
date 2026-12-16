<?php

namespace App\Http\Controllers\Api;

use App\Enums\DiningTableStatus;
use App\Enums\ServiceRequestStatus;
use App\Http\Resources\QrOrderResource;
use App\Http\Resources\QrPaymentResource;
use App\Http\Resources\QrTableResource;
use App\Http\Resources\ServiceRequestResource;
use App\Models\OperationalSetting;
use App\Models\ServiceRequest;
use App\Services\Qr\QrContext;
use App\Services\Tables\TableSessionService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QrSessionController
{
    public function show(string $token, Request $request, QrContext $context): JsonResponse
    {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $session = $context->activeOrder($table);

        if ($mismatch = $context->resolveSessionHeader($request, $session)) {
            return $mismatch;
        }

        if ($session !== null) {
            $session->load([
                'items' => fn ($query) => $query->whereNull('voided_at')->orderBy('id'),
            ]);
        }

        $latestPayment = $session?->payments()->latest('id')->first();
        $setting = OperationalSetting::forOutlet((int) $table->outlet_id);
        $pendingRequests = ServiceRequest::query()
            ->where('dining_table_id', $table->id)
            ->where('status', ServiceRequestStatus::Pending->value)
            ->latest('id')
            ->get();

        return ApiResponse::success([
            'table' => new QrTableResource($table),
            'outlet' => $table->outlet !== null ? [
                'id' => $table->outlet->id,
                'name' => $table->outlet->name,
                'slug' => $table->outlet->slug,
                'address' => $table->outlet->address,
                'phone' => $table->outlet->phone,
                'operating_hours' => $table->outlet->operating_hours,
            ] : null,
            'settings' => [
                'tax_percent' => (float) $setting->tax_percent,
                'service_charge_percent' => (float) $setting->service_charge_percent,
                'rounding_increment' => (int) $setting->rounding_increment,
                'pay_at_end' => (bool) $setting->pay_at_end,
                'enabled_payment_methods' => $setting->enabledCustomerMethods(),
                'wifi_info' => $setting->wifi_info,
            ],
            'session' => $session !== null ? new QrOrderResource($session) : null,
            'latest_payment' => $latestPayment !== null ? new QrPaymentResource($latestPayment) : null,
            'pending_service_requests' => ServiceRequestResource::collection($pendingRequests),
        ], 'Status sesi meja.');
    }

    public function store(
        string $token,
        Request $request,
        QrContext $context,
        TableSessionService $sessions,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $activeSession = $context->activeOrder($table);

        if ($mismatch = $context->resolveSessionHeader($request, $activeSession)) {
            return $mismatch;
        }

        if ($activeSession !== null) {
            $activeSession->load([
                'items' => fn ($query) => $query->whereNull('voided_at')->orderBy('id'),
            ]);

            return ApiResponse::success([
                'table' => new QrTableResource($table),
                'session' => new QrOrderResource($activeSession),
                'created' => false,
            ], 'Sesi meja sudah aktif.');
        }

        $setting = OperationalSetting::forOutlet((int) $table->outlet_id);
        $autoOpenEnabled = (bool) $setting->auto_open_session_on_qr
            || (bool) config('tables.auto_open_session_on_qr', false);

        if (! $autoOpenEnabled) {
            return ApiResponse::error(
                'Pembuatan sesi otomatis lewat QR sedang dinonaktifkan.',
                409,
                null,
                ['auto_session_enabled' => false],
                'auto_session_disabled',
            );
        }

        if ($table->status !== DiningTableStatus::Available) {
            return ApiResponse::conflict(sprintf(
                'Meja tidak dapat dibuka karena berstatus %s.',
                $table->status->label(),
            ));
        }

        $order = $sessions->open($table, null, 'qr');
        $order->load(['items' => fn ($query) => $query->whereNull('voided_at')->orderBy('id')]);
        $table->refresh()->load('area');

        return ApiResponse::created([
            'table' => new QrTableResource($table),
            'session' => new QrOrderResource($order),
            'created' => true,
        ], sprintf('Sesi meja %s berhasil dibuka lewat QR.', $table->code));
    }
}
