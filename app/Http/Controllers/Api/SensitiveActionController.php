<?php

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Http\Resources\OrderItemResource;
use App\Http\Resources\OrderResource;
use App\Http\Resources\SensitiveActionResource;
use App\Models\Order;
use App\Services\Auth\SupervisorStepUp;
use App\Services\Orders\SensitiveOrderActionService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

class SensitiveActionController
{
    /**
     * Aksi Sensitif: Void item pesanan ([05.17]).
     * Hanya role dengan hak 'orders.void' (Admin) yang dapat mengakses.
     */
    public function void(
        Request $request,
        SensitiveOrderActionService $actionService,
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
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'item_id' => ['nullable', 'integer', 'exists:order_items,id'],
            'item_name' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $outletId = $outletContext->id($request);

        /** @var Order $order */
        $order = Order::query()
            ->where('outlet_id', $outletId)
            ->whereKey($validated['order_id'])
            ->firstOrFail();

        $result = $actionService->voidItem(
            order: $order,
            user: $user,
            itemId: $validated['item_id'] ?? null,
            itemName: $validated['item_name'] ?? null,
            reason: $validated['reason'],
        );

        return ApiResponse::success([
            'voided' => true,
            'order' => new OrderResource($result['order']),
            'voided_item' => new OrderItemResource($result['item']),
            'audit_log_id' => $result['activity']->getKey(),
        ], 'Item berhasil di-void dan dicatat ke audit log.');
    }

    /**
     * Aksi Sensitif: Beri diskon pesanan ([05.17]).
     * Hanya role dengan hak 'orders.discount' (Admin & Kasir) yang dapat mengakses.
     */
    public function discount(
        Request $request,
        SensitiveOrderActionService $actionService,
        OutletContext $outletContext,
        SupervisorStepUp $stepUp,
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! $user->can(Permission::OrdersDiscount->value)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk memberikan diskon.');
        }

        $validated = $request->validate([
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'discount_amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'step_up_token' => ['nullable', 'string', 'max:128'],
        ]);

        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        /** @var Order $order */
        $order = Order::query()
            ->where('outlet_id', $outletId)
            ->whereKey($validated['order_id'])
            ->firstOrFail();

        $discountAmount = (int) $validated['discount_amount'];
        $activeSubtotal = (int) $order->items()->whereNull('voided_at')->sum('line_total');
        $effectiveSubtotal = $activeSubtotal > 0 ? $activeSubtotal : (int) $order->subtotal;
        $thresholdPercent = max(0, (int) config('auth.step_up.discount_percent_threshold', 15));
        $requiresStepUp = $effectiveSubtotal > 0
            && $discountAmount <= $effectiveSubtotal
            && ($discountAmount * 100) > ($effectiveSubtotal * $thresholdPercent);

        $authorizer = null;
        $rawStepUpToken = isset($validated['step_up_token']) ? (string) $validated['step_up_token'] : null;

        if ($requiresStepUp || ($rawStepUpToken !== null && trim($rawStepUpToken) !== '')) {
            $authorization = $stepUp->authorize(
                $request,
                $user,
                $outletId,
                Permission::OrdersDiscount->value,
                $rawStepUpToken,
            );

            if (isset($authorization['error'])) {
                return $authorization['error'];
            }

            $authorizer = $authorization['approval'] ?? null;
        }

        $result = $actionService->applyDiscount(
            order: $order,
            user: $user,
            discountAmount: $discountAmount,
            reason: $validated['reason'],
            authorizer: $authorizer,
        );

        return ApiResponse::success([
            'discount_applied' => true,
            'order' => new OrderResource($result['order']),
            'discount_amount' => $validated['discount_amount'],
            'audit_log_id' => $result['activity']->getKey(),
        ], 'Diskon berhasil diberikan dan dicatat ke audit log.');
    }

    /**
     * Lihat riwayat log aksi sensitif ([05.17]).
     * Hanya role dengan permission 'audit.view' (Admin) yang dapat mengakses.
     */
    public function auditLog(Request $request, OutletContext $outletContext): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! $user->can(Permission::AuditView->value)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk melihat audit log.');
        }

        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'action_type' => ['sometimes', 'string', 'max:50'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $logs = Activity::query()
            ->where('log_name', 'sensitive_action')
            ->whereJsonContains('properties', ['outlet_id' => $outletId])
            ->when(
                isset($validated['action_type']),
                fn ($query) => $query->whereJsonContains('properties', ['action_type' => $validated['action_type']]),
            )
            ->with('causer')
            ->latest('id')
            ->paginate((int) ($validated['per_page'] ?? 50));

        return ApiResponse::success(
            SensitiveActionResource::collection($logs->getCollection()),
            'Daftar log aksi sensitif.',
            200,
            [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
        );
    }
}
