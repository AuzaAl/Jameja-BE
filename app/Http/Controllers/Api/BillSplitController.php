<?php

namespace App\Http\Controllers\Api;

use App\Enums\BillSplitType;
use App\Http\Resources\BillSplitResource;
use App\Models\BillSplit;
use App\Models\Order;
use App\Services\Orders\BillSplitService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class BillSplitController
{
    public function index(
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

        $splits = $order->billSplits()->with('items.orderItem')->get();

        return ApiResponse::success([
            'order_id' => $order->id,
            'order_code' => $order->code,
            'splits' => BillSplitResource::collection($splits),
            ...$this->summary($order, $splits),
        ], 'Daftar pembagian tagihan.');
    }

    public function store(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        BillSplitService $billSplits,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'type' => ['required', Rule::enum(BillSplitType::class)],
            'splits' => ['required_if:type,item', 'array', 'min:2', 'max:50'],
            'splits.*.label' => ['required', 'string', 'max:100', 'distinct'],
            'splits.*.items' => ['required', 'array', 'min:1', 'max:100'],
            'splits.*.items.*.order_item_id' => ['required', 'integer'],
            'splits.*.items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'person_count' => ['required_if:type,person', 'integer', 'min:2', 'max:50'],
            'labels' => ['sometimes', 'array', 'max:50'],
            'labels.*' => ['required', 'string', 'max:100', 'distinct'],
        ]);

        $type = BillSplitType::from((string) $validated['type']);

        /** @var Collection<int, BillSplit> $splits */
        $splits = $type === BillSplitType::Item
            ? $billSplits->createByItem($order, $validated['splits'] ?? [])
            : $billSplits->createByPerson(
                $order,
                (int) $validated['person_count'],
                array_values($validated['labels'] ?? []),
            );

        return ApiResponse::created([
            'splits' => BillSplitResource::collection($splits),
            ...$this->summary($order->fresh(), $splits),
        ], 'Tagihan berhasil dibagi.');
    }

    public function destroy(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        BillSplitService $billSplits,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        $billSplits->delete($order);

        return ApiResponse::success(null, 'Pembagian tagihan berhasil dihapus.');
    }

    /**
     * @param  Collection<int, BillSplit>  $splits
     * @return array<string, int|bool>
     */
    private function summary(Order $order, Collection $splits): array
    {
        return [
            'total_amount' => (int) $order->total_amount,
            'paid_amount' => (int) $order->paid_amount,
            'remaining_amount' => $order->remainingAmount(),
            'has_splits' => $splits->isNotEmpty(),
            'splits_count' => $splits->count(),
            'allocated_total' => (int) $splits->sum('amount'),
            'split_paid_total' => (int) $splits->sum('paid_amount'),
            'split_remaining_total' => (int) $splits->sum(
                fn (BillSplit $split): int => $split->remainingAmount(),
            ),
        ];
    }
}
