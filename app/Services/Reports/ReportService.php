<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Laporan penjualan, menu terlaris, kategori, dan metode pembayaran ([12.11]-[12.13]).
 *
 * Pendapatan diakui pada waktu pembayaran (`paid_at`) dan refund pada waktu
 * pengembalian (`refunded_at`). Semua nominal dalam rupiah integer.
 */
final class ReportService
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

    /**
     * @return array{
     *     period: string,
     *     from: string,
     *     to: string,
     *     summary: array{
     *         gross_sales: int,
     *         total_refunds: int,
     *         net_sales: int,
     *         total_orders: int,
     *         average_order_value: int,
     *         cash_sales: int,
     *         non_cash_sales: int,
     *         tax_amount: int,
     *         service_charge_amount: int,
     *         discount_amount: int
     *     },
     *     series: array<int, array{
     *         period: string,
     *         gross_sales: int,
     *         total_refunds: int,
     *         net_sales: int,
     *         total_orders: int,
     *         average_order_value: int,
     *         cash_sales: int,
     *         non_cash_sales: int
     *     }>
     * }
     */
    public function sales(int $outletId, Carbon $from, Carbon $to, string $period = 'daily'): array
    {
        $buckets = $this->emptyBuckets($from, $to, $period);
        $dateFormat = $period === 'monthly' ? 'Y-m' : 'Y-m-d';
        /** @var array<string, array<int, true>> $bucketOrders */
        $bucketOrders = [];
        /** @var array<int, true> $allOrderIds */
        $allOrderIds = [];
        $grossSales = 0;
        $cashSales = 0;
        $totalRefunds = 0;

        // Stream plain stdClass rows (no Eloquent hydration) so multi-month reports stay O(1) memory.
        $payments = $this->paidQuery($outletId, $from, $to)
            ->toBase()
            ->select(['order_id', 'method', 'amount', 'paid_at'])
            ->cursor();

        foreach ($payments as $payment) {
            if (! is_object($payment) || $payment->paid_at === null) {
                continue;
            }

            $amount = (int) $payment->amount;
            $orderId = (int) $payment->order_id;
            $isCash = (string) $payment->method === 'cash';

            $grossSales += $amount;
            if ($isCash) {
                $cashSales += $amount;
            }
            $allOrderIds[$orderId] = true;

            $key = Carbon::parse((string) $payment->paid_at)->format($dateFormat);
            if (! isset($buckets[$key])) {
                continue;
            }

            $buckets[$key]['gross_sales'] += $amount;
            if ($isCash) {
                $buckets[$key]['cash_sales'] += $amount;
            }
            $bucketOrders[$key][$orderId] = true;
        }

        $refunds = $this->refundedQuery($outletId, $from, $to)
            ->toBase()
            ->select(['amount', 'refunded_amount', 'refunded_at'])
            ->cursor();

        foreach ($refunds as $refund) {
            if (! is_object($refund) || $refund->refunded_at === null) {
                continue;
            }

            $refundedRaw = (int) $refund->refunded_amount;
            $effectiveRefund = $refundedRaw > 0 ? $refundedRaw : (int) $refund->amount;
            $totalRefunds += $effectiveRefund;

            $key = Carbon::parse((string) $refund->refunded_at)->format($dateFormat);
            if (! isset($buckets[$key])) {
                continue;
            }

            $buckets[$key]['total_refunds'] += $effectiveRefund;
        }

        $series = [];

        foreach ($buckets as $key => $bucket) {
            $orderCount = count($bucketOrders[$key] ?? []);
            $netSales = $bucket['gross_sales'] - $bucket['total_refunds'];

            $series[] = [
                'period' => $key,
                'gross_sales' => $bucket['gross_sales'],
                'total_refunds' => $bucket['total_refunds'],
                'net_sales' => $netSales,
                'total_orders' => $orderCount,
                'average_order_value' => $this->average($netSales, $orderCount),
                'cash_sales' => $bucket['cash_sales'],
                'non_cash_sales' => $bucket['gross_sales'] - $bucket['cash_sales'],
            ];
        }

        $netSales = $grossSales - $totalRefunds;
        $totalOrders = count($allOrderIds);

        // Aggregate order tax/service/discount in SQL via subquery to avoid large WHERE IN bind limits.
        $orderTotals = $totalOrders === 0
            ? null
            : Order::query()
                ->whereIn('id', $this->paidQuery($outletId, $from, $to)->select('order_id'))
                ->toBase()
                ->selectRaw('COALESCE(SUM(tax_amount), 0) as tax_amount, COALESCE(SUM(service_charge_amount), 0) as service_charge_amount, COALESCE(SUM(discount_amount), 0) as discount_amount')
                ->first();

        return [
            'period' => $period,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'summary' => [
                'gross_sales' => $grossSales,
                'total_refunds' => $totalRefunds,
                'net_sales' => $netSales,
                'total_orders' => $totalOrders,
                'average_order_value' => $this->average($netSales, $totalOrders),
                'cash_sales' => $cashSales,
                'non_cash_sales' => $grossSales - $cashSales,
                'tax_amount' => is_object($orderTotals) ? (int) $orderTotals->tax_amount : 0,
                'service_charge_amount' => is_object($orderTotals) ? (int) $orderTotals->service_charge_amount : 0,
                'discount_amount' => is_object($orderTotals) ? (int) $orderTotals->discount_amount : 0,
            ],
            'series' => $series,
        ];
    }

    /**
     * @return array<int, array{
     *     menu_id: int|null,
     *     menu_name: string,
     *     quantity_sold: int,
     *     revenue: int,
     *     order_count: int
     * }>
     */
    public function menus(int $outletId, Carbon $from, Carbon $to, int $limit = 10): array
    {
        $items = $this->settledItems($outletId, $from, $to);

        if ($items->isEmpty()) {
            return [];
        }

        $menuIds = $items
            ->pluck('menu_id')
            ->filter(fn (mixed $id): bool => $id !== null)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        /** @var Collection<int, Menu> $menus */
        $menus = $menuIds->isEmpty()
            ? collect()
            : Menu::query()->whereIn('id', $menuIds)->get(['id', 'name'])->keyBy('id');

        /** @var array<string, array{menu_id: int|null, menu_name: string, quantity_sold: int, revenue: int, order_ids: array<int, true>}> $grouped */
        $grouped = [];

        foreach ($items as $item) {
            $menuId = $item->menu_id !== null ? (int) $item->menu_id : null;
            $menuName = $menuId !== null
                ? $menus->get($menuId)->name
                : (string) $item->menu_name;
            $key = $menuId !== null ? 'id:'.$menuId : 'name:'.$menuName;

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'menu_id' => $menuId,
                    'menu_name' => $menuName,
                    'quantity_sold' => 0,
                    'revenue' => 0,
                    'order_ids' => [],
                ];
            }

            $grouped[$key]['quantity_sold'] += (int) $item->quantity;
            $grouped[$key]['revenue'] += (int) $item->line_total;
            $grouped[$key]['order_ids'][(int) $item->order_id] = true;
        }

        $rows = [];

        foreach ($grouped as $row) {
            $rows[] = [
                'menu_id' => $row['menu_id'],
                'menu_name' => $row['menu_name'],
                'quantity_sold' => $row['quantity_sold'],
                'revenue' => $row['revenue'],
                'order_count' => count($row['order_ids']),
            ];
        }

        usort($rows, function (array $left, array $right): int {
            return $right['quantity_sold'] <=> $left['quantity_sold']
                ?: $right['revenue'] <=> $left['revenue']
                ?: strcmp($left['menu_name'], $right['menu_name']);
        });

        return array_slice($rows, 0, $limit);
    }

    /**
     * @return array<int, array{
     *     category_id: int|null,
     *     category_name: string,
     *     quantity_sold: int,
     *     revenue: int,
     *     order_count: int
     * }>
     */
    public function categories(int $outletId, Carbon $from, Carbon $to): array
    {
        $items = $this->settledItems($outletId, $from, $to);

        if ($items->isEmpty()) {
            return [];
        }

        $menuIds = $items
            ->pluck('menu_id')
            ->filter(fn (mixed $id): bool => $id !== null)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        /** @var Collection<int, Menu> $menus */
        $menus = $menuIds->isEmpty()
            ? collect()
            : Menu::query()->with('category')->whereIn('id', $menuIds)->get()->keyBy('id');

        /** @var array<string, array{category_id: int|null, category_name: string, quantity_sold: int, revenue: int, order_ids: array<int, true>}> $grouped */
        $grouped = [];

        foreach ($items as $item) {
            $menu = $item->menu_id !== null ? $menus->get((int) $item->menu_id) : null;
            $category = $menu?->category;
            $categoryId = $category !== null ? (int) $category->getKey() : null;
            $categoryName = $category->name ?? 'Tanpa kategori';
            $key = $categoryId !== null ? 'id:'.$categoryId : 'none';

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'category_id' => $categoryId,
                    'category_name' => $categoryName,
                    'quantity_sold' => 0,
                    'revenue' => 0,
                    'order_ids' => [],
                ];
            }

            $grouped[$key]['quantity_sold'] += (int) $item->quantity;
            $grouped[$key]['revenue'] += (int) $item->line_total;
            $grouped[$key]['order_ids'][(int) $item->order_id] = true;
        }

        $rows = [];

        foreach ($grouped as $row) {
            $rows[] = [
                'category_id' => $row['category_id'],
                'category_name' => $row['category_name'],
                'quantity_sold' => $row['quantity_sold'],
                'revenue' => $row['revenue'],
                'order_count' => count($row['order_ids']),
            ];
        }

        usort($rows, function (array $left, array $right): int {
            return $right['revenue'] <=> $left['revenue']
                ?: $right['quantity_sold'] <=> $left['quantity_sold']
                ?: strcmp($left['category_name'], $right['category_name']);
        });

        return $rows;
    }

    /**
     * @return array<int, array{
     *     method: string,
     *     label: string,
     *     total: int,
     *     count: int,
     *     refunds: int,
     *     refund_count: int,
     *     net_total: int
     * }>
     */
    public function paymentMethods(int $outletId, Carbon $from, Carbon $to): array
    {
        $payments = $this->paidQuery($outletId, $from, $to)->get(['id', 'method', 'amount']);
        $refunds = $this->refundedQuery($outletId, $from, $to)->get(['id', 'method', 'amount', 'refunded_amount']);

        /** @var array<string, array{method: string, label: string, total: int, count: int, refunds: int, refund_count: int}> $grouped */
        $grouped = [];

        foreach ($payments as $payment) {
            $method = (string) $payment->method;

            if (! isset($grouped[$method])) {
                $grouped[$method] = [
                    'method' => $method,
                    'label' => self::METHOD_LABELS[$method] ?? ucfirst($method),
                    'total' => 0,
                    'count' => 0,
                    'refunds' => 0,
                    'refund_count' => 0,
                ];
            }

            $grouped[$method]['total'] += (int) $payment->amount;
            $grouped[$method]['count']++;
        }

        foreach ($refunds as $refund) {
            $method = (string) $refund->method;

            if (! isset($grouped[$method])) {
                $grouped[$method] = [
                    'method' => $method,
                    'label' => self::METHOD_LABELS[$method] ?? ucfirst($method),
                    'total' => 0,
                    'count' => 0,
                    'refunds' => 0,
                    'refund_count' => 0,
                ];
            }

            $grouped[$method]['refunds'] += $refund->effectiveRefundedAmount();
            $grouped[$method]['refund_count']++;
        }

        ksort($grouped);

        $rows = [];

        foreach ($grouped as $row) {
            $rows[] = [
                ...$row,
                'net_total' => $row['total'] - $row['refunds'],
            ];
        }

        return $rows;
    }

    /**
     * @return Builder<Payment>
     */
    private function paidQuery(int $outletId, Carbon $from, Carbon $to): Builder
    {
        return $this->paymentQuery($outletId)
            ->whereNotNull('paid_at')
            ->whereBetween('paid_at', [$from, $to]);
    }

    /**
     * @return Builder<Payment>
     */
    private function refundedQuery(int $outletId, Carbon $from, Carbon $to): Builder
    {
        return $this->paymentQuery($outletId)
            ->whereNotNull('refunded_at')
            ->whereBetween('refunded_at', [$from, $to]);
    }

    /**
     * @return Builder<Payment>
     */
    private function paymentQuery(int $outletId): Builder
    {
        return Payment::query()
            ->whereHas('order', function (Builder $query) use ($outletId): void {
                /** @var Builder<Order> $query */
                $query->where('outlet_id', $outletId);
            });
    }

    /**
     * Item dari order yang sudah memiliki pembayaran pada periode laporan.
     *
     * @return Collection<int, OrderItem>
     */
    private function settledItems(int $outletId, Carbon $from, Carbon $to): Collection
    {
        $orderIds = $this->paidQuery($outletId, $from, $to)
            ->distinct()
            ->pluck('order_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($orderIds->isEmpty()) {
            return collect();
        }

        $settledOrderIds = Order::query()
            ->whereIn('id', $orderIds)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->pluck('id');

        if ($settledOrderIds->isEmpty()) {
            return collect();
        }

        /** @var Collection<int, OrderItem> $items */
        $items = OrderItem::query()
            ->whereIn('order_id', $settledOrderIds)
            ->whereNull('voided_at')
            ->get(['id', 'order_id', 'menu_id', 'menu_name', 'quantity', 'line_total']);

        return $items;
    }

    /**
     * @return array<string, array{
     *     gross_sales: int,
     *     total_refunds: int,
     *     cash_sales: int
     * }>
     */
    private function emptyBuckets(Carbon $from, Carbon $to, string $period): array
    {
        $buckets = [];
        $cursor = $from->copy();

        if ($period === 'monthly') {
            $cursor->startOfMonth();
            $end = $to->copy()->startOfMonth();
        } else {
            $cursor->startOfDay();
            $end = $to->copy()->startOfDay();
        }

        while ($cursor->lessThanOrEqualTo($end)) {
            $key = $cursor->format($period === 'monthly' ? 'Y-m' : 'Y-m-d');
            $buckets[$key] = [
                'gross_sales' => 0,
                'total_refunds' => 0,
                'cash_sales' => 0,
            ];

            $period === 'monthly'
                ? $cursor->addMonthNoOverflow()
                : $cursor->addDay();
        }

        return $buckets;
    }

    private function average(int $total, int $count): int
    {
        return $count === 0 ? 0 : (int) round($total / $count);
    }
}
