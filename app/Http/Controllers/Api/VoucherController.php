<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\OrderResource;
use App\Http\Resources\VoucherResource;
use App\Models\Order;
use App\Models\Voucher;
use App\Services\Promos\VoucherService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VoucherController
{
    public function index(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        $vouchers = Voucher::query()
            ->when(
                $outletId !== null && ! $request->boolean('all_outlets'),
                fn ($query) => $query->forOutlet($outletId),
            )
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success(
            VoucherResource::collection($vouchers),
            'Daftar voucher promo.',
        );
    }

    public function store(Request $request, OutletContext $outletContext): JsonResponse
    {
        $validated = $request->validate([
            'outlet_id' => ['sometimes', 'nullable', 'integer', 'exists:outlets,id'],
            'all_outlets' => ['sometimes', 'boolean'],
            'code' => ['required', 'string', 'max:32', 'alpha_dash'],
            'name' => ['required', 'string', 'max:140'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'type' => ['required', Rule::in([Voucher::TYPE_FIXED, Voucher::TYPE_PERCENT])],
            'value' => ['required', 'integer', 'min:1', 'max:100000000'],
            'max_discount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'min_order_amount' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $normalizedCode = strtoupper(trim($validated['code']));

        if (Voucher::query()->where('code', $normalizedCode)->exists()) {
            return ApiResponse::validationError([
                'code' => ['Kode voucher sudah digunakan.'],
            ]);
        }

        if ($validated['type'] === Voucher::TYPE_PERCENT && (int) $validated['value'] > 100) {
            return ApiResponse::validationError([
                'value' => ['Diskon persentase maksimal 100%.'],
            ]);
        }

        $outletId = $request->boolean('all_outlets')
            ? null
            : ($validated['outlet_id'] ?? $outletContext->id($request));

        $voucher = Voucher::query()->create([
            'outlet_id' => $outletId,
            'code' => $normalizedCode,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'type' => $validated['type'],
            'value' => (int) $validated['value'],
            'max_discount' => $validated['max_discount'] ?? null,
            'min_order_amount' => (int) ($validated['min_order_amount'] ?? 0),
            'usage_limit' => $validated['usage_limit'] ?? null,
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'is_active' => $request->boolean('is_active', true),
        ]);

        return ApiResponse::created(
            new VoucherResource($voucher),
            'Voucher berhasil dibuat.',
        );
    }

    public function update(Request $request, Voucher $voucher): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:32', 'alpha_dash'],
            'name' => ['sometimes', 'required', 'string', 'max:140'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'type' => ['sometimes', 'required', Rule::in([Voucher::TYPE_FIXED, Voucher::TYPE_PERCENT])],
            'value' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000000'],
            'max_discount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'min_order_amount' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['code'])) {
            $normalizedCode = strtoupper(trim((string) $validated['code']));

            if (Voucher::query()->where('code', $normalizedCode)->whereKeyNot($voucher->id)->exists()) {
                return ApiResponse::validationError([
                    'code' => ['Kode voucher sudah digunakan.'],
                ]);
            }

            $validated['code'] = $normalizedCode;
        }

        $effectiveType = (string) ($validated['type'] ?? $voucher->type);
        $effectiveValue = (int) ($validated['value'] ?? $voucher->value);

        if ($effectiveType === Voucher::TYPE_PERCENT && $effectiveValue > 100) {
            return ApiResponse::validationError([
                'value' => ['Diskon persentase maksimal 100%.'],
            ]);
        }

        if ($request->has('is_active')) {
            $validated['is_active'] = $request->boolean('is_active');
        }

        $voucher->update($validated);

        return ApiResponse::success(
            new VoucherResource($voucher->refresh()),
            'Voucher berhasil diperbarui.',
        );
    }

    public function destroy(Voucher $voucher): JsonResponse
    {
        $voucher->delete();

        return ApiResponse::noContent('Voucher berhasil dihapus.');
    }

    public function validateCode(
        Request $request,
        OutletContext $outletContext,
        VoucherService $voucherService,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'subtotal' => ['required', 'integer', 'min:0'],
        ]);

        $result = $voucherService->validateCode(
            (string) $validated['code'],
            $outletId,
            (int) $validated['subtotal'],
        );

        return ApiResponse::success([
            'voucher' => new VoucherResource($result['voucher']),
            'discount_amount' => $result['discount_amount'],
        ], 'Kode voucher valid.');
    }

    public function applyToOrder(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        VoucherService $voucherService,
    ): JsonResponse {
        if ($order->outlet_id !== $outletContext->id($request)) {
            return ApiResponse::notFound('Pesanan tidak ditemukan di outlet ini.');
        }

        if (! $order->isActive()) {
            return ApiResponse::conflict('Voucher hanya dapat diterapkan pada pesanan aktif.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        $updated = $voucherService->applyToOrder($order, (string) $validated['code']);
        $updated->load(['diningTable', 'items', 'payments', 'openedBy', 'closedBy']);

        return ApiResponse::success(
            new OrderResource($updated),
            sprintf('Voucher %s berhasil diterapkan.', $updated->voucher_code),
        );
    }

    public function removeFromOrder(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        VoucherService $voucherService,
    ): JsonResponse {
        if ($order->outlet_id !== $outletContext->id($request)) {
            return ApiResponse::notFound('Pesanan tidak ditemukan di outlet ini.');
        }

        if (! $order->isActive()) {
            return ApiResponse::conflict('Voucher hanya dapat dihapus pada pesanan aktif.');
        }

        $updated = $voucherService->removeFromOrder($order);
        $updated->load(['diningTable', 'items', 'payments', 'openedBy', 'closedBy']);

        return ApiResponse::success(
            new OrderResource($updated),
            'Voucher berhasil dilepas dari pesanan.',
        );
    }
}
