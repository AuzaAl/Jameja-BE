<?php

namespace App\Services\Shifts;

use App\Enums\ShiftStatus;
use App\Jobs\SendShiftSummaryEmailJob;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Membuka/menutup shift kasir dan menghitung rekonsiliasi kas ([11.12], [11.13]).
 *
 * Satu outlet hanya boleh memiliki satu shift terbuka. Semua pembayaran pada
 * rentang waktu shift dihitung sebagai bagian dari laporan shift tersebut.
 */
final class ShiftService
{
    /**
     * @var array<string, string>
     */
    private const METHOD_LABELS = [
        'cash' => 'Tunai',
        'card' => 'Kartu',
        'transfer' => 'Transfer',
        'ewallet' => 'E-Wallet',
        'qris' => 'QRIS',
        'other' => 'Lainnya',
    ];

    public function open(
        Outlet $outlet,
        User $openedBy,
        int $openingCash,
        ?string $openingNotes = null,
    ): Shift {
        try {
            /** @var Shift $shift */
            $shift = DB::transaction(function () use (
                $outlet,
                $openedBy,
                $openingCash,
                $openingNotes,
            ): Shift {
                $hasOpenShift = Shift::query()
                    ->where('outlet_id', $outlet->getKey())
                    ->where('status', ShiftStatus::Open->value)
                    ->lockForUpdate()
                    ->exists();

                if ($hasOpenShift) {
                    abort(
                        Response::HTTP_CONFLICT,
                        'Masih ada shift yang terbuka pada outlet ini. Tutup shift tersebut terlebih dahulu.',
                    );
                }

                return Shift::query()->create([
                    'outlet_id' => $outlet->getKey(),
                    'opened_by' => $openedBy->getKey(),
                    'status' => ShiftStatus::Open,
                    'opening_cash' => $openingCash,
                    'opening_notes' => $openingNotes,
                    'opened_at' => now(),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            abort(
                Response::HTTP_CONFLICT,
                'Masih ada shift yang terbuka pada outlet ini. Tutup shift tersebut terlebih dahulu.',
            );
        }

        return $shift->load(['openedBy', 'closedBy']);
    }

    /**
     * @param  array<array-key, mixed>|null  $cashBreakdown
     */
    public function close(
        Shift $shift,
        User $closedBy,
        int $countedCash,
        ?array $cashBreakdown = null,
        ?string $closingNotes = null,
    ): Shift {
        /** @var Shift $closedShift */
        $closedShift = DB::transaction(function () use (
            $shift,
            $closedBy,
            $countedCash,
            $cashBreakdown,
            $closingNotes,
        ): Shift {
            /** @var Shift $lockedShift */
            $lockedShift = Shift::query()
                ->whereKey($shift->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedShift->isOpen()) {
                abort(Response::HTTP_CONFLICT, 'Shift ini sudah ditutup.');
            }

            $closedAt = now();
            $summary = $this->calculateSummary($lockedShift, $closedAt);
            $normalizedBreakdown = $this->normalizeCashBreakdown($cashBreakdown, $countedCash);

            $lockedShift->forceFill([
                'status' => ShiftStatus::Closed,
                'closed_by' => $closedBy->getKey(),
                'expected_cash' => $summary['expected_cash'],
                'counted_cash' => $countedCash,
                'cash_difference' => $countedCash - $summary['expected_cash'],
                'total_sales' => $summary['total_sales'],
                'cash_sales' => $summary['cash_sales'],
                'non_cash_sales' => $summary['non_cash_sales'],
                'total_refunds' => $summary['total_refunds'],
                'cash_refunds' => $summary['cash_refunds'],
                'total_orders' => $summary['total_orders'],
                'cash_breakdown' => $normalizedBreakdown,
                'closing_notes' => $closingNotes,
                'closed_at' => $closedAt,
            ])->save();

            return $lockedShift->refresh();
        });

        SendShiftSummaryEmailJob::dispatch((int) $closedShift->id);

        return $closedShift->load(['openedBy', 'closedBy']);
    }

    /**
     * Ringkasan laporan shift. Shift tertutup memakai snapshot saat closing,
     * sedangkan shift terbuka dihitung real-time.
     *
     * @return array{
     *     opening_cash: int,
     *     expected_cash: int,
     *     counted_cash: int|null,
     *     cash_difference: int|null,
     *     difference_status: string|null,
     *     difference_status_label: string|null,
     *     total_sales: int,
     *     cash_sales: int,
     *     non_cash_sales: int,
     *     total_refunds: int,
     *     cash_refunds: int,
     *     net_sales: int,
     *     total_orders: int,
     *     payment_methods: array<int, array{method: string, label: string, total: int, count: int}>
     * }
     */
    public function summary(Shift $shift): array
    {
        if ($shift->status->isClosed()) {
            return $this->storedSummary($shift);
        }

        return $this->calculateSummary($shift, now());
    }

    /**
     * @return array{
     *     opening_cash: int,
     *     expected_cash: int,
     *     counted_cash: int|null,
     *     cash_difference: int|null,
     *     difference_status: string|null,
     *     difference_status_label: string|null,
     *     total_sales: int,
     *     cash_sales: int,
     *     non_cash_sales: int,
     *     total_refunds: int,
     *     cash_refunds: int,
     *     net_sales: int,
     *     total_orders: int,
     *     payment_methods: array<int, array{method: string, label: string, total: int, count: int}>
     * }
     */
    private function calculateSummary(Shift $shift, Carbon $end): array
    {
        $start = $shift->opened_at;

        $paidPayments = $this->paidBetween($shift, $start, $end);
        $totalSales = (int) (clone $paidPayments)->sum('amount');
        $cashSales = (int) (clone $paidPayments)->where('method', 'cash')->sum('amount');
        $totalOrders = (int) (clone $paidPayments)->distinct()->count('order_id');

        $refunds = $this->refundedBetween($shift, $start, $end)->get(['id', 'method', 'amount', 'refunded_amount']);
        $totalRefunds = (int) $refunds->sum(fn (Payment $payment): int => $payment->effectiveRefundedAmount());
        $cashRefunds = (int) $refunds
            ->where('method', 'cash')
            ->sum(fn (Payment $payment): int => $payment->effectiveRefundedAmount());

        $expectedCash = (int) $shift->opening_cash + $cashSales - $cashRefunds;
        $difference = $shift->cash_difference;

        return [
            'opening_cash' => (int) $shift->opening_cash,
            'expected_cash' => $expectedCash,
            'counted_cash' => $shift->counted_cash,
            'cash_difference' => $difference,
            'difference_status' => $this->differenceStatus($difference),
            'difference_status_label' => $this->differenceStatusLabel($difference),
            'total_sales' => $totalSales,
            'cash_sales' => $cashSales,
            'non_cash_sales' => $totalSales - $cashSales,
            'total_refunds' => $totalRefunds,
            'cash_refunds' => $cashRefunds,
            'net_sales' => $totalSales - $totalRefunds,
            'total_orders' => $totalOrders,
            'payment_methods' => $this->paymentMethodBreakdown($paidPayments),
        ];
    }

    /**
     * @return array{
     *     opening_cash: int,
     *     expected_cash: int,
     *     counted_cash: int|null,
     *     cash_difference: int|null,
     *     difference_status: string|null,
     *     difference_status_label: string|null,
     *     total_sales: int,
     *     cash_sales: int,
     *     non_cash_sales: int,
     *     total_refunds: int,
     *     cash_refunds: int,
     *     net_sales: int,
     *     total_orders: int,
     *     payment_methods: array<int, array{method: string, label: string, total: int, count: int}>
     * }
     */
    private function storedSummary(Shift $shift): array
    {
        $end = $shift->closed_at ?? now();
        $paidPayments = $this->paidBetween($shift, $shift->opened_at, $end);

        return [
            'opening_cash' => (int) $shift->opening_cash,
            'expected_cash' => (int) $shift->expected_cash,
            'counted_cash' => $shift->counted_cash,
            'cash_difference' => $shift->cash_difference,
            'difference_status' => $this->differenceStatus($shift->cash_difference),
            'difference_status_label' => $this->differenceStatusLabel($shift->cash_difference),
            'total_sales' => (int) $shift->total_sales,
            'cash_sales' => (int) $shift->cash_sales,
            'non_cash_sales' => (int) $shift->non_cash_sales,
            'total_refunds' => (int) $shift->total_refunds,
            'cash_refunds' => (int) $shift->cash_refunds,
            'net_sales' => $shift->netSales(),
            'total_orders' => (int) $shift->total_orders,
            'payment_methods' => $this->paymentMethodBreakdown($paidPayments),
        ];
    }

    /**
     * @return Builder<Payment>
     */
    private function paidBetween(Shift $shift, Carbon $start, Carbon $end): Builder
    {
        return $this->paymentQuery($shift)
            ->whereNotNull('paid_at')
            ->whereBetween('paid_at', [$start, $end]);
    }

    /**
     * @return Builder<Payment>
     */
    private function refundedBetween(Shift $shift, Carbon $start, Carbon $end): Builder
    {
        return $this->paymentQuery($shift)
            ->whereNotNull('refunded_at')
            ->whereBetween('refunded_at', [$start, $end]);
    }

    /**
     * @return Builder<Payment>
     */
    private function paymentQuery(Shift $shift): Builder
    {
        $outletId = (int) $shift->outlet_id;

        return Payment::query()
            ->whereHas('order', function (Builder $query) use ($outletId): void {
                /** @var Builder<Order> $query */
                $query->where('outlet_id', $outletId);
            });
    }

    /**
     * @param  Builder<Payment>  $payments
     * @return array<int, array{method: string, label: string, total: int, count: int}>
     */
    private function paymentMethodBreakdown(Builder $payments): array
    {
        /** @var array<string, int> $totals */
        $totals = [];
        /** @var array<string, int> $counts */
        $counts = [];

        foreach ($payments->get(['method', 'amount']) as $payment) {
            $method = (string) $payment->method;
            $totals[$method] = ($totals[$method] ?? 0) + (int) $payment->amount;
            $counts[$method] = ($counts[$method] ?? 0) + 1;
        }

        ksort($totals);

        $breakdown = [];

        foreach ($totals as $method => $total) {
            $breakdown[] = [
                'method' => $method,
                'label' => self::METHOD_LABELS[$method] ?? ucfirst($method),
                'total' => $total,
                'count' => $counts[$method] ?? 0,
            ];
        }

        return $breakdown;
    }

    /**
     * @param  array<array-key, mixed>|null  $breakdown
     * @return array<int, int>|null
     */
    public function normalizeCashBreakdown(?array $breakdown, int $countedCash): ?array
    {
        if ($breakdown === null || $breakdown === []) {
            return null;
        }

        $normalized = [];
        $total = 0;

        foreach ($breakdown as $denomination => $count) {
            $denomination = (int) $denomination;
            $count = (int) $count;

            if ($denomination <= 0 || $count < 0) {
                throw ValidationException::withMessages([
                    'cash_breakdown' => 'Pecahan dan jumlah uang fisik harus berupa bilangan bulat positif.',
                ]);
            }

            if ($count === 0) {
                continue;
            }

            $normalized[$denomination] = $count;
            $total += $denomination * $count;
        }

        if ($total !== $countedCash) {
            throw ValidationException::withMessages([
                'counted_cash' => sprintf(
                    'Total uang fisik (Rp %s) tidak sama dengan jumlah yang dihitung (Rp %s).',
                    number_format($total, 0, ',', '.'),
                    number_format($countedCash, 0, ',', '.'),
                ),
            ]);
        }

        krsort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    private function differenceStatus(?int $difference): ?string
    {
        if ($difference === null) {
            return null;
        }

        return match (true) {
            $difference === 0 => 'balanced',
            $difference > 0 => 'over',
            default => 'short',
        };
    }

    private function differenceStatusLabel(?int $difference): ?string
    {
        return match ($this->differenceStatus($difference)) {
            'balanced' => 'Seimbang',
            'over' => 'Lebih',
            'short' => 'Kurang',
            default => null,
        };
    }
}
