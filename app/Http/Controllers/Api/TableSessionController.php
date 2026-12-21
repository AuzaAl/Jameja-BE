<?php

namespace App\Http\Controllers\Api;

use App\Enums\DiningTableStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Http\Resources\DiningTableResource;
use App\Http\Resources\OrderResource;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\User;
use App\Services\Audit\SensitiveActionLogger;
use App\Services\Auth\SupervisorStepUp;
use App\Services\Tables\TableSessionService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TableSessionController
{
    public function open(
        Request $request,
        DiningTable $table,
        OutletContext $outletContext,
        TableSessionService $sessions,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $order = $sessions->open(
            table: $table,
            openedBy: $request->user(),
            openedVia: 'staff',
            notes: isset($validated['notes']) ? (string) $validated['notes'] : null,
        );

        $table->load('area');

        return ApiResponse::created([
            'table' => new DiningTableResource($table),
            'session' => new OrderResource($order),
        ], sprintf('Sesi meja %s berhasil dibuka.', $table->code));
    }

    public function move(
        Request $request,
        DiningTable $table,
        OutletContext $outletContext,
        TableSessionService $sessions,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'target_table_id' => ['required', 'integer', 'min:1'],
        ]);

        /** @var DiningTable|null $targetTable */
        $targetTable = DiningTable::query()->find($validated['target_table_id']);

        if ($targetTable === null || (int) $targetTable->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tujuan tidak ditemukan pada outlet aktif.');
        }

        $session = $sessions->move($table, $targetTable);

        $table->refresh()->load('area');
        $targetTable->refresh()->load('area');

        return ApiResponse::success([
            'table' => new DiningTableResource($table),
            'target_table' => new DiningTableResource($targetTable),
            'session' => new OrderResource($session),
        ], sprintf('Sesi meja %s berhasil dipindahkan ke meja %s.', $table->code, $targetTable->code));
    }

    public function close(
        Request $request,
        DiningTable $table,
        OutletContext $outletContext,
        SensitiveActionLogger $logger,
        TableSessionService $sessions,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        $hasFullClosePermission = $user->can(Permission::TablesClose->value);
        $canWaiterClearPaid = $user->hasRole(Role::Waiter->value)
            && $table->status === DiningTableStatus::Paid;

        if (! $hasFullClosePermission && ! $canWaiterClearPaid) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk menutup meja.');
        }

        $reason = $request->filled('reason') ? (string) $request->input('reason') : 'Checkout kasir selesai';

        $session = $sessions->close($table, $user, requirePaidTable: ! $hasFullClosePermission);
        $table->refresh();

        $activity = $logger->recordTableClose($user, $table, $reason);

        return ApiResponse::success([
            'table' => [
                'id' => $table->id,
                'code' => $table->code,
                'status' => $table->status->value,
            ],
            'session' => $session !== null ? new OrderResource($session) : null,
            'audit_log_id' => $activity->getKey(),
        ], sprintf('Sesi meja %s berhasil ditutup.', $table->code));
    }

    /**
     * Tutup paksa sesi meja yang nyangkut dengan alasan wajib dan audit ([11.20]).
     */
    public function forceClose(
        Request $request,
        DiningTable $table,
        OutletContext $outletContext,
        TableSessionService $sessions,
        SensitiveActionLogger $logger,
        SupervisorStepUp $stepUp,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! $user->can(Permission::TablesClose->value)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk menutup paksa meja.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'step_up_token' => ['nullable', 'string', 'max:128'],
        ]);

        $authorization = $stepUp->authorize(
            $request,
            $user,
            $outletId,
            Permission::TablesClose->value,
            isset($validated['step_up_token']) ? (string) $validated['step_up_token'] : null,
        );

        if (isset($authorization['error'])) {
            return $authorization['error'];
        }

        $approval = $authorization['approval'] ?? null;
        $reason = trim((string) $validated['reason']);
        $result = $sessions->forceClose($table, $user, $reason);
        $cancelledRequests = $result['cancelled_requests']->count();

        $table->refresh()->load('area');

        $session = $result['session']?->load(['openedBy', 'closedBy']);

        $activityProperties = [
            'outcome' => $result['outcome'],
            'session_id' => $session?->getKey(),
            'session_code' => $session?->code,
            'previous_table_status' => $result['previous']->value,
            'previous_session_status' => $result['previous_session_status']?->value,
            'pending_payments_failed' => $result['pending_payments_failed'],
            'cancelled_service_requests' => $cancelledRequests,
            'group_tables_reset' => count($result['other_group_tables']),
        ];

        if ($approval !== null) {
            $activityProperties['authorized_by_id'] = $approval['authorizer_id'];
            $activityProperties['authorized_by_name'] = $approval['authorizer_name'];
        }

        $activity = $logger->recordForceTableClose($user, $table, $reason, $activityProperties);

        return ApiResponse::success([
            'table' => new DiningTableResource($table),
            'session' => $session !== null ? new OrderResource($session) : null,
            'outcome' => $result['outcome'],
            'pending_payments_failed' => $result['pending_payments_failed'],
            'cancelled_service_requests' => $cancelledRequests,
            'audit_log_id' => $activity->getKey(),
        ], sprintf('Sesi meja %s berhasil ditutup paksa.', $table->code));
    }

    public function summary(
        Request $request,
        DiningTable $table,
        OutletContext $outletContext,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $table->load(['area', 'tableGroup.tables']);

        /** @var Order|null $activeSession */
        $activeSession = $table->activeSession()?->load('openedBy');

        $ordersQuery = $activeSession !== null && $activeSession->table_group_id !== null
            ? Order::query()->where('table_group_id', $activeSession->table_group_id)
            : $table->orders();

        $ordersCount = (clone $ordersQuery)->count();
        $orders = $ordersQuery->with('openedBy')->latest('id')->limit(20)->get();

        $unpaidTotal = (int) $orders
            ->filter(fn (Order $order): bool => ! $order->payment_status->isSettled() && ! $order->status->isTerminal())
            ->sum('total_amount');

        return ApiResponse::success([
            'table' => new DiningTableResource($table),
            'status' => $table->status->value,
            'status_label' => $table->status->label(),
            'active_session' => $activeSession !== null ? new OrderResource($activeSession) : null,
            'orders' => OrderResource::collection($orders),
            'total_bill' => (int) ($activeSession->total_amount ?? 0),
            'unpaid_total' => $unpaidTotal,
            'orders_count' => $ordersCount,
        ], 'Ringkasan sesi meja.');
    }

    public function updateStatus(
        Request $request,
        DiningTable $table,
        OutletContext $outletContext,
        TableSessionService $sessions,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'status' => ['required', Rule::enum(DiningTableStatus::class)],
        ]);

        $target = DiningTableStatus::from((string) $validated['status']);
        $user = $request->user();

        if ($target === DiningTableStatus::Payment && ! $user?->can(Permission::PaymentsProcess->value)) {
            return ApiResponse::forbidden('Anda tidak memiliki hak akses untuk memproses pembayaran.');
        }

        $sessions->transition($table, $target);

        $activeSession = $table->activeOrder()->with('openedBy')->first();

        return ApiResponse::success([
            'table' => new DiningTableResource($table->load('area')),
            'session' => $activeSession !== null ? new OrderResource($activeSession) : null,
            'status' => $table->status->value,
            'status_label' => $table->status->label(),
        ], sprintf('Status meja %s diperbarui.', $table->code));
    }
}
