<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\Station;
use App\Http\Resources\OrderResource;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\SupervisorStepUp;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStatusService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController
{
    public function index(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        /** @var User $user */
        $user = $request->user();

        if (! $this->canViewOrders($user)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk melihat pesanan.');
        }

        $validated = $request->validate([
            'status' => ['sometimes', Rule::enum(OrderStatus::class)],
            'payment_status' => ['sometimes', Rule::enum(PaymentStatus::class)],
            'station' => ['sometimes', Rule::enum(Station::class)],
            'dining_table_id' => ['sometimes', 'integer', 'min:1'],
            'source' => ['sometimes', Rule::in(['qr', 'cashier', 'waiter'])],
            'active' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $kdsOnly = ! $user->can(Permission::OrdersView->value);
        $station = $this->resolveStation($validated['station'] ?? null, $user, $kdsOnly);
        $itemStation = $kdsOnly ? $station : null;

        $orders = Order::query()
            ->where('outlet_id', $outletId)
            ->with(['diningTable', 'openedBy', 'payments'])
            ->with(['items' => function ($query) use ($itemStation): void {
                $query->when(
                    $itemStation !== null,
                    fn ($itemQuery) => $itemQuery->where('station', $itemStation->value)->whereNull('voided_at'),
                )->orderBy('id');
            }])
            ->when(
                isset($validated['status']),
                fn ($query) => $query->where('status', $validated['status']),
            )
            ->when(
                isset($validated['payment_status']),
                fn ($query) => $query->where('payment_status', $validated['payment_status']),
            )
            ->when(
                $request->boolean('active')
                    || ($kdsOnly && ! isset($validated['status']) && ! $request->has('active')),
                fn ($query) => $query->whereIn('status', OrderStatus::activeValues()),
            )
            ->when(
                $station !== null,
                fn ($query) => $query->whereHas(
                    'items',
                    fn ($itemQuery) => $itemQuery
                        ->where('station', $station->value)
                        ->whereNull('voided_at'),
                ),
            )
            ->when(
                isset($validated['dining_table_id']),
                fn ($query) => $query->where('dining_table_id', (int) $validated['dining_table_id']),
            )
            ->when(
                isset($validated['source']),
                fn ($query) => $query->where('source', $validated['source']),
            )
            ->when(
                isset($validated['search']),
                function ($query) use ($validated): void {
                    $search = '%'.$validated['search'].'%';

                    $query->where(function ($query) use ($search): void {
                        $query->whereLike('code', $search, caseSensitive: false)
                            ->orWhereHas('diningTable', function ($tableQuery) use ($search): void {
                                $tableQuery->whereLike('code', $search, caseSensitive: false)
                                    ->orWhereLike('name', $search, caseSensitive: false);
                            });
                    });
                },
            )
            ->latest('id')
            ->paginate((int) ($validated['per_page'] ?? 25));

        return ApiResponse::success(
            OrderResource::collection($orders->getCollection()),
            'Daftar pesanan.',
            200,
            $this->paginationMeta($orders),
        );
    }

    public function show(
        Request $request,
        Order $order,
        OutletContext $outletContext,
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

        if (! $this->canViewOrders($user)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk melihat pesanan.');
        }

        $validated = $request->validate([
            'station' => ['sometimes', Rule::enum(Station::class)],
        ]);

        $kdsOnly = ! $user->can(Permission::OrdersView->value);
        $station = $this->resolveStation($validated['station'] ?? null, $user, $kdsOnly);
        $visibleStations = $kdsOnly
            ? ($station !== null ? [$station] : $this->kdsStations($user))
            : [];

        if ($kdsOnly) {
            $stationValues = array_map(fn (Station $item): string => $item->value, $visibleStations);

            $hasVisibleItems = $order->items()
                ->whereIn('station', $stationValues)
                ->whereNull('voided_at')
                ->exists();

            if (! $hasVisibleItems) {
                return ApiResponse::forbidden('Pesanan ini tidak memiliki item untuk station Anda.');
            }
        }

        $this->loadVisibleOrderRelations($order, $kdsOnly ? $visibleStations : null);

        return ApiResponse::success(
            new OrderResource($order),
            'Detail pesanan.',
        );
    }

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

        $stations = $this->statusUpdateStations($user, $order, $target);

        if ($stations === false) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk mengubah status pesanan ini.');
        }

        $updatedOrder = $statuses->transition($order, $target, $stations);
        $this->loadVisibleOrderRelations($updatedOrder, $stations);

        return ApiResponse::success([
            'order' => new OrderResource($updatedOrder),
        ], 'Status pesanan berhasil diperbarui.');
    }

    public function cancel(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        OrderStatusService $statuses,
        SupervisorStepUp $stepUp,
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
            'step_up_token' => ['nullable', 'string', 'max:128'],
        ]);

        $authorization = $stepUp->authorize(
            $request,
            $user,
            $outletId,
            Permission::OrdersCancel->value,
            isset($validated['step_up_token']) ? (string) $validated['step_up_token'] : null,
        );

        if (isset($authorization['error'])) {
            return $authorization['error'];
        }

        $result = $statuses->cancel(
            $order,
            $user,
            (string) $validated['reason'],
            $authorization['approval'] ?? null,
        );

        return ApiResponse::success([
            'order' => new OrderResource($result['order']),
            'audit_log_id' => $result['activity_id'],
        ], 'Pesanan berhasil dibatalkan.');
    }

    private function canViewOrders(User $user): bool
    {
        return $user->can(Permission::OrdersView->value) || $this->kdsStations($user) !== [];
    }

    /**
     * @return array<int, Station>
     */
    private function kdsStations(User $user): array
    {
        $stations = [];

        if ($user->can(Permission::KdsKitchenView->value)) {
            $stations[] = Station::Kitchen;
        }

        if ($user->can(Permission::KdsBarView->value)) {
            $stations[] = Station::Bar;
        }

        return $stations;
    }

    private function resolveStation(?string $station, User $user, bool $kdsOnly): ?Station
    {
        $requested = $station !== null ? Station::from($station) : null;

        if (! $kdsOnly) {
            return $requested;
        }

        $allowed = $this->kdsStations($user);

        if ($requested !== null) {
            if (! in_array($requested, $allowed, true)) {
                abort(403, 'Anda tidak memiliki akses ke station ini.');
            }

            return $requested;
        }

        if (count($allowed) === 1) {
            return $allowed[0];
        }

        throw ValidationException::withMessages([
            'station' => 'Pilih station yang ingin ditampilkan.',
        ]);
    }

    /**
     * @param  LengthAwarePaginator<int, Order>  $paginator
     * @return array<string, int>
     */
    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * @return array<int, Station>|false|null Null berarti seluruh station (staff dengan orders.edit).
     */
    private function statusUpdateStations(User $user, Order $order, OrderStatus $target): array|false|null
    {
        if ($user->can(Permission::OrdersEdit->value)) {
            return null;
        }

        if (! in_array($target, [OrderStatus::Preparing, OrderStatus::Ready], true)) {
            return false;
        }

        $stations = [];

        if (
            $user->can(Permission::KdsKitchenUpdate->value)
            && $order->items()->whereNull('voided_at')->where('station', Station::Kitchen->value)->exists()
        ) {
            $stations[] = Station::Kitchen;
        }

        if (
            $user->can(Permission::KdsBarUpdate->value)
            && $order->items()->whereNull('voided_at')->where('station', Station::Bar->value)->exists()
        ) {
            $stations[] = Station::Bar;
        }

        return $stations === [] ? false : $stations;
    }

    /**
     * @param  array<int, Station>|null  $visibleStations
     */
    private function loadVisibleOrderRelations(Order $order, ?array $visibleStations): void
    {
        $order->load([
            'diningTable',
            'openedBy',
            'closedBy',
            'items' => function ($query) use ($visibleStations): void {
                $query->when(
                    $visibleStations !== null,
                    fn ($itemQuery) => $itemQuery
                        ->whereIn('station', array_map(fn (Station $item): string => $item->value, $visibleStations))
                        ->whereNull('voided_at'),
                )->orderBy('id');
            },
        ]);
    }
}
