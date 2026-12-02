<?php

namespace App\Http\Controllers\Api;

use App\Enums\DiningTableStatus;
use App\Http\Resources\QrOrderResource;
use App\Http\Resources\QrPaymentResource;
use App\Http\Resources\QrTableResource;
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

        return ApiResponse::success([
            'table' => new QrTableResource($table),
            'session' => $session !== null ? new QrOrderResource($session) : null,
            'latest_payment' => $latestPayment !== null ? new QrPaymentResource($latestPayment) : null,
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

        if (! (bool) config('tables.auto_open_session_on_qr', false)) {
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
