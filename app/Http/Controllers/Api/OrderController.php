<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Enums\Station;
use App\Http\Resources\OrderResource;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStatusService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController
{
    public function store(
        Request $request,
        OutletContext $outletContext,
        OrderService $orders,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'dining_table_id' => ['required', 'integer', 'exists:dining_tables,id'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.menu_id' => ['required', 'integer', 'exists:menus,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        /** @var DiningTable|null $table */
        $table = DiningTable::query()->find($validated['dining_table_id']);

        if ($table === null || (int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        /** @var User $user */
        $user = $request->user();

        $order = $orders->create(
            table: $table,
            openedBy: $user,
            openedVia: 'staff',
            items: $validated['items'],
            notes: isset($validated['notes']) ? (string) $validated['notes'] : null,
        );

        return ApiResponse::created([
            'order' => new OrderResource($order),
        ], sprintf('Pesanan %s berhasil dibuat.', $order->code));
    }

    public function addItems(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        OrderService $orders,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.menu_id' => ['required', 'integer', 'exists:menus,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $updatedOrder = $orders->addItems($order, $validated['items']);

        return ApiResponse::success([
            'order' => new OrderResource($updatedOrder),
        ], 'Item pesanan berhasil ditambahkan.');
    }

    public function updateStatus(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        OrderStatusService $statuses,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'status' => ['required', Rule::in([
                OrderStatus::Preparing->value,
                OrderStatus::Ready->value,
                OrderStatus::Served->value,
            ])],
        ]);

        $target = OrderStatus::from((string) $validated['status']);

        if (! $this->canUpdateStatus($user, $order, $target)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk mengubah status pesanan ini.');
        }

        $updatedOrder = $statuses->transition($order, $target);

        return ApiResponse::success([
            'order' => new OrderResource($updatedOrder),
        ], 'Status pesanan berhasil diperbarui.');
    }

    public function cancel(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        OrderStatusService $statuses,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $result = $statuses->cancel($order, $user, (string) $validated['reason']);

        return ApiResponse::success([
            'order' => new OrderResource($result['order']),
            'audit_log_id' => $result['activity_id'],
        ], 'Pesanan berhasil dibatalkan.');
    }

    private function canUpdateStatus(User $user, Order $order, OrderStatus $target): bool
    {
        if ($user->can(Permission::OrdersEdit->value)) {
            return true;
        }

        $station = match (true) {
            $user->can(Permission::KdsKitchenUpdate->value)
                && $order->items()->where('station', Station::Kitchen->value)->exists() => Station::Kitchen,
            $user->can(Permission::KdsBarUpdate->value)
                && $order->items()->where('station', Station::Bar->value)->exists() => Station::Bar,
            default => null,
        };

        if ($station === null) {
            return false;
        }

        return in_array($target, [OrderStatus::Preparing, OrderStatus::Ready], true);
    }
}
