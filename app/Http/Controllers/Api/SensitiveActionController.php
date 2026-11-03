<?php

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Services\Audit\SensitiveActionLogger;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

class SensitiveActionController
{
    /**
     * Aksi Sensitif: Void item / pesanan ([05.17]).
     * Hanya role dengan hak 'orders.void' (Admin) yang dapat mengakses.
     */
    public function void(
        Request $request,
        SensitiveActionLogger $logger,
        OutletContext $outletContext,
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! $user->can(Permission::OrdersVoid->value)) {
            return ApiResponse::forbidden('Hanya supervisor/admin yang memiliki wewenang untuk void item.');
        }

        $validated = $request->validate([
            'order_id' => ['required', 'integer'],
            'item_name' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $outletId = $outletContext->id($request);

        // Subject dummy/user jika tabel order riil belum dibuat pada sprint ini
        $activity = $logger->record(
            user: $user,
            action: 'void',
            subject: $user,
            description: sprintf('Void item "%s" pada order #%d. Alasan: %s', $validated['item_name'], $validated['order_id'], $validated['reason']),
            properties: [
                'order_id' => $validated['order_id'],
                'item_name' => $validated['item_name'],
                'reason' => $validated['reason'],
                'outlet_id' => $outletId,
                'action_type' => 'void',
            ],
        );

        return ApiResponse::success([
            'voided' => true,
            'order_id' => $validated['order_id'],
            'item_name' => $validated['item_name'],
            'audit_log_id' => $activity->getKey(),
        ], 'Item berhasil di-void dan dicatat ke audit log.');
    }

    /**
     * Aksi Sensitif: Beri diskon pesanan ([05.17]).
     * Hanya role dengan hak 'orders.discount' (Admin & Kasir) yang dapat mengakses.
     */
    public function discount(
        Request $request,
        SensitiveActionLogger $logger,
        OutletContext $outletContext,
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! $user->can(Permission::OrdersDiscount->value)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk memberikan diskon.');
        }

        $validated = $request->validate([
            'order_id' => ['required', 'integer'],
            'discount_amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $outletId = $outletContext->id($request);

        $activity = $logger->record(
            user: $user,
            action: 'discount',
            subject: $user,
            description: sprintf('Diskon sebesar Rp %s pada order #%d. Alasan: %s', number_format((float) $validated['discount_amount'], 0, ',', '.'), $validated['order_id'], $validated['reason']),
            properties: [
                'order_id' => $validated['order_id'],
                'discount_amount' => $validated['discount_amount'],
                'reason' => $validated['reason'],
                'outlet_id' => $outletId,
                'action_type' => 'discount',
            ],
        );

        return ApiResponse::success([
            'discount_applied' => true,
            'order_id' => $validated['order_id'],
            'discount_amount' => $validated['discount_amount'],
            'audit_log_id' => $activity->getKey(),
        ], 'Diskon berhasil diberikan dan dicatat ke audit log.');
    }

    /**
     * Lihat riwayat log aksi sensitif ([05.17]).
     * Hanya role dengan permission 'audit.view' (Admin) yang dapat mengakses.
     */
    public function auditLog(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! $user->can(Permission::AuditView->value)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk melihat audit log.');
        }

        $logs = Activity::query()
            ->where('log_name', 'sensitive_action')
            ->latest('id')
            ->take(50)
            ->get();

        return ApiResponse::success($logs, 'Daftar log aksi sensitif.');
    }
}
