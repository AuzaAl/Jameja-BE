<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Models\PromoBanner;
use App\Models\ServiceRequest;
use App\Services\Qr\QrContext;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QrNotificationController
{
    /**
     * Kembalikan feed notifikasi 100% dinamis untuk sesi meja aktif:
     * perubahan status order, respons panggilan pelayan/bill, pembayaran, dan promo aktif outlet.
     */
    public function index(string $token, Request $request, QrContext $context): JsonResponse
    {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $session = $context->activeOrder($table);

        if ($mismatch = $context->resolveSessionHeader($request, $session)) {
            return $mismatch;
        }

        /** @var list<array{id: string, category: string, title: string, message: string, timestamp: string, sort_ts: int, kind: string, action_path: string|null}> $items */
        $items = [];

        if ($session !== null) {
            $session->load([
                'items' => fn ($query) => $query->whereNull('voided_at')->orderBy('id'),
                'payments' => fn ($query) => $query->latest('id')->limit(5),
            ]);

            $activeItemNames = $session->items
                ->take(3)
                ->map(fn ($item): string => $item->menu_name)
                ->implode(', ');

            $items[] = [
                'id' => 'order-created-'.$session->id,
                'category' => 'Pesanan',
                'title' => sprintf('Pesanan %s Dikonfirmasi', $session->code),
                'message' => $activeItemNames !== ''
                    ? sprintf('Meja %s — %s telah diteruskan ke dapur/bar.', $table->code, $activeItemNames)
                    : sprintf('Sesi Meja %s telah dibuka dan siap menerima pesanan.', $table->code),
                'timestamp' => $session->created_at->toIso8601String(),
                'sort_ts' => $session->created_at->getTimestamp(),
                'kind' => 'order',
                'action_path' => 'status',
            ];

            if (in_array($session->status, [OrderStatus::Preparing, OrderStatus::Ready, OrderStatus::Served], true)) {
                $statusTitle = match ($session->status) {
                    OrderStatus::Preparing => 'Pesanan Sedang Disiapkan',
                    OrderStatus::Ready => 'Pesanan Siap Diantar',
                    default => 'Pesanan Telah Disajikan',
                };

                $statusMessage = match ($session->status) {
                    OrderStatus::Preparing => sprintf('Tim dapur & bar sedang menyiapkan pesanan Meja %s.', $table->code),
                    OrderStatus::Ready => sprintf('Hidangan untuk Meja %s sudah siap dan segera diantar pelayan.', $table->code),
                    default => sprintf('Seluruh hidangan pesanan %s telah diantar ke Meja %s.', $session->code, $table->code),
                };

                $items[] = [
                    'id' => 'order-status-'.$session->id.'-'.$session->status->value,
                    'category' => 'Pesanan',
                    'title' => $statusTitle,
                    'message' => $statusMessage,
                    'timestamp' => $session->updated_at->toIso8601String(),
                    'sort_ts' => $session->updated_at->getTimestamp(),
                    'kind' => 'kitchen',
                    'action_path' => 'status',
                ];
            }

            foreach ($session->payments as $payment) {
                $ts = $payment->paid_at ?? $payment->failed_at ?? $payment->updated_at;
                $formattedAmount = 'Rp '.number_format((int) $payment->amount, 0, ',', '.');

                if ($payment->status === PaymentStatus::Paid) {
                    $items[] = [
                        'id' => 'payment-paid-'.$payment->id,
                        'category' => 'Tagihan',
                        'title' => 'Pembayaran Terverifikasi',
                        'message' => sprintf('Pembayaran %s (%s) sebesar %s telah lunas.', $session->code, $payment->methodLabel(), $formattedAmount),
                        'timestamp' => $ts->toIso8601String(),
                        'sort_ts' => $ts->getTimestamp(),
                        'kind' => 'bill',
                        'action_path' => 'bill',
                    ];
                } elseif ($payment->status === PaymentStatus::Pending) {
                    $items[] = [
                        'id' => 'payment-pending-'.$payment->id,
                        'category' => 'Tagihan',
                        'title' => 'Menunggu Pembayaran QRIS',
                        'message' => sprintf('Tagihan Meja %s sebesar %s siap dibayar.', $table->code, $formattedAmount),
                        'timestamp' => $ts->toIso8601String(),
                        'sort_ts' => $ts->getTimestamp(),
                        'kind' => 'bill',
                        'action_path' => 'bayar',
                    ];
                } elseif ($payment->status === PaymentStatus::Failed) {
                    $items[] = [
                        'id' => 'payment-failed-'.$payment->id,
                        'category' => 'Tagihan',
                        'title' => 'Pembayaran Belum Berhasil',
                        'message' => $payment->failure_reason ?: sprintf('Pembayaran %s gagal atau kedaluwarsa. Silakan coba lagi.', $formattedAmount),
                        'timestamp' => $ts->toIso8601String(),
                        'sort_ts' => $ts->getTimestamp(),
                        'kind' => 'bill',
                        'action_path' => 'bill',
                    ];
                }
            }

            $requests = ServiceRequest::query()
                ->where('dining_table_id', $table->id)
                ->where(function ($query) use ($session): void {
                    $query->where('order_id', $session->id)
                        ->orWhere('created_at', '>=', $session->created_at);
                })
                ->with('handledBy')
                ->latest('id')
                ->limit(10)
                ->get();

            foreach ($requests as $sr) {
                $isBill = $sr->type === ServiceRequestType::RequestBill;
                $ts = $sr->handled_at ?? $sr->updated_at;
                $handlerName = $sr->handledBy?->name;

                if ($sr->status === ServiceRequestStatus::Completed) {
                    $items[] = [
                        'id' => 'sr-done-'.$sr->id,
                        'category' => 'Layanan Meja',
                        'title' => $isBill ? 'Permintaan Tagihan Direspon' : 'Panggilan Pelayan Direspon',
                        'message' => $sr->resolution_notes
                            ?: sprintf(
                                '%s telah menanggapi permintaan untuk Meja %s.',
                                $handlerName ?: 'Staf kami',
                                $table->code,
                            ),
                        'timestamp' => $ts->toIso8601String(),
                        'sort_ts' => $ts->getTimestamp(),
                        'kind' => 'service',
                        'action_path' => $isBill ? 'bill' : 'panggil',
                    ];
                } elseif ($sr->status === ServiceRequestStatus::Pending) {
                    $items[] = [
                        'id' => 'sr-pending-'.$sr->id,
                        'category' => 'Layanan Meja',
                        'title' => $isBill ? 'Permintaan Tagihan Terkirim' : 'Panggilan Pelayan Terkirim',
                        'message' => $sr->notes
                            ? sprintf('Meja %s: %s', $table->code, $sr->notes)
                            : sprintf('Tim pelayan segera menuju Meja %s.', $table->code),
                        'timestamp' => $sr->created_at->toIso8601String(),
                        'sort_ts' => $sr->created_at->getTimestamp(),
                        'kind' => 'service',
                        'action_path' => $isBill ? 'bill' : 'panggil/feedback',
                    ];
                }
            }
        }

        // Promo aktif outlet (maksimal 2 terbaru)
        $promos = PromoBanner::query()
            ->forOutlet((int) $table->outlet_id)
            ->activeNow()
            ->orderBy('sort_order')
            ->limit(2)
            ->get();

        foreach ($promos as $promo) {
            $items[] = [
                'id' => 'promo-'.$promo->id,
                'category' => 'Promo Resto',
                'title' => $promo->title,
                'message' => $promo->subtitle
                    ?: ($promo->voucher_code ? sprintf('Gunakan kode %s saat checkout.', $promo->voucher_code) : 'Promo aktif berlaku hari ini.'),
                'timestamp' => $promo->updated_at->toIso8601String(),
                'sort_ts' => $promo->updated_at->getTimestamp(),
                'kind' => 'promo',
                'action_path' => 'menu',
            ];
        }

        usort($items, static fn (array $a, array $b): int => $b['sort_ts'] <=> $a['sort_ts']);

        $payload = array_map(static function (array $item): array {
            unset($item['sort_ts']);

            return $item;
        }, $items);

        return ApiResponse::success([
            'table_code' => $table->code,
            'unread_count' => count($payload),
            'notifications' => $payload,
        ], 'Daftar notifikasi sesi meja.');
    }
}
