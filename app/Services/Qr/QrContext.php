<?php

namespace App\Services\Qr;

use App\Enums\OrderStatus;
use App\Models\DiningTable;
use App\Models\Order;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class QrContext
{
    public const SESSION_HEADER = 'X-Qr-Session';

    public function findTable(string $token): ?DiningTable
    {
        /** @var DiningTable|null $table */
        $table = DiningTable::query()
            ->where('qr_token', $token)
            ->with(['area', 'tableGroup', 'outlet'])
            ->first();

        return $table;
    }

    public function activeOrder(DiningTable $table): ?Order
    {
        /** @var Order|null $direct */
        $direct = $table->activeOrder()->first();

        if ($direct !== null || $table->table_group_id === null) {
            return $direct;
        }

        /** @var Order|null $groupOrder */
        $groupOrder = Order::query()
            ->where('table_group_id', $table->table_group_id)
            ->whereIn('status', OrderStatus::activeValues())
            ->latest('id')
            ->first();

        return $groupOrder;
    }

    /**
     * Validasi header `X-Qr-Session` agar tab sesi lama tidak dapat mengakses atau
     * mengubah sesi baru pada meja dengan token QR statis yang sama.
     */
    public function resolveSessionHeader(
        Request $request,
        ?Order $activeOrder,
        bool $requireWhenActive = false,
    ): ?JsonResponse {
        $provided = trim((string) $request->header(self::SESSION_HEADER, ''));

        if ($activeOrder === null) {
            if ($provided !== '') {
                return ApiResponse::error(
                    'Sesi QR meja ini sudah berakhir. Silakan pindai ulang QR di meja.',
                    409,
                    null,
                    null,
                    'qr_session_mismatch',
                );
            }

            return null;
        }

        if ($provided === '') {
            if ($requireWhenActive) {
                return ApiResponse::error(
                    'Token sesi QR aktif diperlukan untuk melanjutkan.',
                    409,
                    null,
                    null,
                    'qr_session_required',
                );
            }

            return null;
        }

        $expected = (string) ($activeOrder->qr_session_token ?? '');

        if ($expected === '' || ! hash_equals($expected, $provided)) {
            return ApiResponse::error(
                'Sesi QR meja ini sudah berakhir atau tidak sesuai. Silakan pindai ulang QR di meja.',
                409,
                null,
                null,
                'qr_session_mismatch',
            );
        }

        return null;
    }
}
