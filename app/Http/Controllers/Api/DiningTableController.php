<?php

namespace App\Http\Controllers\Api;

use App\Enums\DiningTableStatus;
use App\Enums\Permission;
use App\Models\DiningTable;
use App\Services\Audit\SensitiveActionLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DiningTableController
{
    /**
     * Aksi Sensitif: Tutup sesi meja ([05.17]).
     * Hanya role dengan permission 'tables.close' (Admin & Kasir) yang dapat mengakses.
     */
    public function close(
        Request $request,
        DiningTable $table,
        SensitiveActionLogger $logger,
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! $user->canAccessOutlet((int) $table->outlet_id)) {
            return ApiResponse::forbidden('Anda tidak memiliki akses ke meja di outlet ini.');
        }

        if (! $user->can(Permission::TablesClose->value)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk menutup meja.');
        }

        $reason = $request->filled('reason') ? (string) $request->input('reason') : 'Checkout kasir selesai';

        $table->update([
            'status' => DiningTableStatus::Available,
        ]);

        $activity = $logger->recordTableClose($user, $table, $reason);

        return ApiResponse::success([
            'table' => [
                'id' => $table->id,
                'code' => $table->code,
                'status' => $table->status->value,
            ],
            'audit_log_id' => $activity->getKey(),
        ], sprintf('Sesi meja %s berhasil ditutup.', $table->code));
    }
}
