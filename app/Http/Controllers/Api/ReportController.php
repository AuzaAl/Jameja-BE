<?php

namespace App\Http\Controllers\Api;

use App\Services\Reports\ReportService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use App\Support\Reports\ReportExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ReportController
{
    public function sales(
        Request $request,
        OutletContext $outletContext,
        ReportService $service,
        ReportExporter $exporter,
    ): JsonResponse|Response {
        $outletId = $this->outletId($request, $outletContext);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $this->validatedRange($request, [
            'period' => ['sometimes', Rule::in(['daily', 'monthly'])],
        ]);

        $period = isset($validated['period']) ? (string) $validated['period'] : 'daily';
        [$from, $to] = $this->range($validated, $period);
        $report = $service->sales($outletId, $from, $to, $period);

        if (isset($validated['format'])) {
            $headers = [
                'Periode',
                'Penjualan Bruto',
                'Refund',
                'Penjualan Neto',
                'Jumlah Order',
                'Rata-rata Order',
                'Penjualan Tunai',
                'Penjualan Non-Tunai',
            ];
            $rows = array_map(fn (array $item): array => [
                $item['period'],
                $item['gross_sales'],
                $item['total_refunds'],
                $item['net_sales'],
                $item['total_orders'],
                $item['average_order_value'],
                $item['cash_sales'],
                $item['non_cash_sales'],
            ], $report['series']);

            return $this->download(
                $exporter,
                (string) $validated['format'],
                'laporan-penjualan-'.($period === 'monthly' ? 'bulanan' : 'harian').'-'.$this->rangeSlug($from, $to, $period),
                'Laporan Penjualan',
                $headers,
                $rows,
            );
        }

        return ApiResponse::success($report, 'Laporan penjualan.');
    }

    public function menus(
        Request $request,
        OutletContext $outletContext,
        ReportService $service,
        ReportExporter $exporter,
    ): JsonResponse|Response {
        $outletId = $this->outletId($request, $outletContext);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $this->validatedRange($request, [
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        [$from, $to] = $this->range($validated);
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 10;
        $menus = $service->menus($outletId, $from, $to, $limit);

        if (isset($validated['format'])) {
            $headers = ['ID Menu', 'Nama Menu', 'Jumlah Terjual', 'Pendapatan', 'Jumlah Order'];
            $rows = array_map(fn (array $item): array => [
                $item['menu_id'],
                $item['menu_name'],
                $item['quantity_sold'],
                $item['revenue'],
                $item['order_count'],
            ], $menus);

            return $this->download(
                $exporter,
                (string) $validated['format'],
                'laporan-menu-terlaris-'.$this->rangeSlug($from, $to),
                'Menu Terlaris',
                $headers,
                $rows,
            );
        }

        return ApiResponse::success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'menus' => $menus,
        ], 'Laporan menu terlaris.');
    }

    public function categories(
        Request $request,
        OutletContext $outletContext,
        ReportService $service,
        ReportExporter $exporter,
    ): JsonResponse|Response {
        $outletId = $this->outletId($request, $outletContext);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $this->validatedRange($request);
        [$from, $to] = $this->range($validated);
        $categories = $service->categories($outletId, $from, $to);

        if (isset($validated['format'])) {
            $headers = ['ID Kategori', 'Nama Kategori', 'Jumlah Terjual', 'Pendapatan', 'Jumlah Order'];
            $rows = array_map(fn (array $item): array => [
                $item['category_id'],
                $item['category_name'],
                $item['quantity_sold'],
                $item['revenue'],
                $item['order_count'],
            ], $categories);

            return $this->download(
                $exporter,
                (string) $validated['format'],
                'laporan-kategori-'.$this->rangeSlug($from, $to),
                'Penjualan Kategori',
                $headers,
                $rows,
            );
        }

        return ApiResponse::success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'categories' => $categories,
        ], 'Laporan penjualan per kategori.');
    }

    public function paymentMethods(
        Request $request,
        OutletContext $outletContext,
        ReportService $service,
        ReportExporter $exporter,
    ): JsonResponse|Response {
        $outletId = $this->outletId($request, $outletContext);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $this->validatedRange($request);
        [$from, $to] = $this->range($validated);
        $methods = $service->paymentMethods($outletId, $from, $to);

        if (isset($validated['format'])) {
            $headers = ['Metode', 'Label', 'Total Pembayaran', 'Jumlah Transaksi', 'Refund', 'Jumlah Refund', 'Neto'];
            $rows = array_map(fn (array $item): array => [
                $item['method'],
                $item['label'],
                $item['total'],
                $item['count'],
                $item['refunds'],
                $item['refund_count'],
                $item['net_total'],
            ], $methods);

            return $this->download(
                $exporter,
                (string) $validated['format'],
                'laporan-metode-pembayaran-'.$this->rangeSlug($from, $to),
                'Metode Pembayaran',
                $headers,
                $rows,
            );
        }

        return ApiResponse::success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'methods' => $methods,
        ], 'Laporan metode pembayaran.');
    }

    private function outletId(Request $request, OutletContext $outletContext): ?int
    {
        if ($request->filled('outlet_id')) {
            $requestedId = $request->integer('outlet_id');
            $user = $request->user();
            if ($requestedId > 0 && $user !== null && $user->canAccessOutlet($requestedId)) {
                return $requestedId;
            }
        }

        return $outletContext->id($request);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(array $validated, string $period = 'daily'): array
    {
        $now = Carbon::now();
        $from = isset($validated['from'])
            ? Carbon::parse((string) $validated['from'])
            : $now->copy()->startOfMonth();
        $to = isset($validated['to'])
            ? Carbon::parse((string) $validated['to'])
            : $now->copy();

        if ($period === 'monthly') {
            $from->startOfMonth();
            $to->endOfMonth();
        } else {
            $from->startOfDay();
            $to->endOfDay();
        }

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages([
                'from' => 'Tanggal awal tidak boleh setelah tanggal akhir.',
            ]);
        }

        if ($from->diffInDays($to) > 366) {
            throw ValidationException::withMessages([
                'to' => 'Rentang laporan maksimal 366 hari.',
            ]);
        }

        return [$from, $to];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function validatedRange(Request $request, array $extra = []): array
    {
        return $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'format' => ['sometimes', Rule::in(['csv', 'xlsx'])],
            ...$extra,
        ]);
    }

    private function rangeSlug(Carbon $from, Carbon $to, string $period = 'daily'): string
    {
        $format = $period === 'monthly' ? 'Y-m' : 'Y-m-d';

        return $from->format($format).'_'.$to->format($format);
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, int|float|string|bool|null>>  $rows
     */
    private function download(
        ReportExporter $exporter,
        string $format,
        string $filename,
        string $sheetName,
        array $headers,
        array $rows,
    ): Response {
        $isXlsx = $format === 'xlsx';

        return response(
            $isXlsx
                ? $exporter->xlsx($sheetName, $headers, $rows)
                : $exporter->csv($headers, $rows),
            Response::HTTP_OK,
            [
                'Content-Type' => $isXlsx
                    ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                    : 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$filename.'.'.($isXlsx ? 'xlsx' : 'csv').'"',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
