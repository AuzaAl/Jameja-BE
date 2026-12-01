<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentStatus;
use App\Enums\Station;
use App\Jobs\PrintReceipt;
use App\Jobs\PrintStationTicket;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Services\Printing\ReceiptPrinter;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Throwable;

class PrintController
{
    public function printReceipt(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        ReceiptPrinter $receiptPrinter,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'payment_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        /** @var Payment|null $payment */
        $payment = isset($validated['payment_id'])
            ? $order->payments()->whereKey((int) $validated['payment_id'])->first()
            : $order->payments()->where('status', PaymentStatus::Paid->value)->latest('id')->first();

        $agentEnabled = (bool) config('printing.enabled', false);
        $receiptsEnabled = (bool) config('printing.receipts_enabled', false);
        $dispatched = false;

        if ($agentEnabled && $receiptsEnabled && $payment !== null && $payment->status === PaymentStatus::Paid) {
            PrintReceipt::dispatch($order->getKey(), $payment->getKey());
            $dispatched = true;
        }

        $payload = $receiptPrinter->buildPayload($order, $payment);

        return ApiResponse::success([
            'dispatched' => $dispatched,
            'agent_enabled' => $agentEnabled,
            'receipts_enabled' => $receiptsEnabled,
            'document_type' => $payload['type'],
            'payload' => $payload,
        ], $dispatched
            ? 'Struk dikirim ke antrean printer thermal.'
            : 'Payload struk siap dicetak via browser (Print Agent nonaktif).');
    }

    public function printTicket(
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

        $validated = $request->validate([
            'station' => ['sometimes', Rule::enum(Station::class)],
        ]);

        $order->loadMissing(['items']);
        $targetStation = isset($validated['station']) ? (string) $validated['station'] : null;

        $grouped = $order->items
            ->filter(fn (OrderItem $item): bool => $item->voided_at === null)
            ->when(
                $targetStation !== null,
                fn ($items) => $items->where('station', Station::from($targetStation)),
            )
            ->groupBy(fn (OrderItem $item): string => $item->station->value);

        $agentEnabled = (bool) config('printing.enabled', false);
        $stations = [];
        $dispatched = false;

        foreach ($grouped as $stationValue => $stationItems) {
            $itemIds = $stationItems->pluck('id')->all();
            if ($itemIds === []) {
                continue;
            }

            $stations[] = $stationValue;

            if ($agentEnabled) {
                PrintStationTicket::dispatch($order->getKey(), $stationValue, $itemIds);
                $dispatched = true;
            }
        }

        return ApiResponse::success([
            'dispatched' => $dispatched,
            'agent_enabled' => $agentEnabled,
            'stations' => $stations,
        ], $dispatched
            ? 'Tiket dapur/bar dikirim ke antrean printer station.'
            : 'Print Agent nonaktif (PRINT_AGENT_ENABLED=false); gunakan KDS/BDS atau cetak browser.');
    }

    public function testAgent(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $enabled = (bool) config('printing.enabled', false);
        $receiptsEnabled = (bool) config('printing.receipts_enabled', false);
        $agentUrl = (string) config('printing.agent_url', 'http://localhost:8080');
        $printer = config('printing.printer');

        if (! $enabled) {
            return ApiResponse::success([
                'enabled' => false,
                'receipts_enabled' => $receiptsEnabled,
                'reachable' => false,
                'agent_url' => $agentUrl,
                'printer' => $printer,
            ], 'Print Agent dalam mode siap-pasang (PRINT_AGENT_ENABLED=false).');
        }

        $reachable = false;
        $statusCode = null;
        $detail = null;

        try {
            $req = Http::acceptJson()->asJson()->timeout(3);
            $token = (string) config('printing.agent_token', '');
            if ($token !== '') {
                $req->withToken($token);
            }

            $response = $req->post($agentUrl, [
                'type' => 'test_print',
                'outlet_id' => $outletId,
                'printer' => $printer,
                'generated_at' => now()->toIso8601String(),
            ]);

            $statusCode = $response->status();
            $reachable = $response->successful();
        } catch (Throwable $exception) {
            $detail = $exception->getMessage();
        }

        return ApiResponse::success([
            'enabled' => true,
            'receipts_enabled' => $receiptsEnabled,
            'reachable' => $reachable,
            'status_code' => $statusCode,
            'agent_url' => $agentUrl,
            'printer' => $printer,
            'detail' => $detail,
        ], $reachable
            ? 'Print Agent lokal merespons normal.'
            : 'Print Agent aktif, tetapi bridge lokal tidak terjangkau.');
    }
}
