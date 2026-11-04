<?php

namespace App\Http\Controllers\Api;

use App\Enums\DiningTableStatus;
use App\Http\Resources\DiningTableResource;
use App\Http\Resources\OrderResource;
use App\Models\DiningTable;
use App\Services\Tables\TableSessionService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class QrSessionController
{
    public function store(string $token, TableSessionService $sessions): JsonResponse
    {
        $table = DiningTable::query()
            ->where('qr_token', $token)
            ->with('area')
            ->first();

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $activeSession = $table->activeOrder()->with('openedBy')->first();

        if ($activeSession !== null) {
            return ApiResponse::success([
                'table' => new DiningTableResource($table),
                'session' => new OrderResource($activeSession),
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
        $table->refresh()->load('area');

        return ApiResponse::created([
            'table' => new DiningTableResource($table),
            'session' => new OrderResource($order),
            'created' => true,
        ], sprintf('Sesi meja %s berhasil dibuka lewat QR.', $table->code));
    }
}
