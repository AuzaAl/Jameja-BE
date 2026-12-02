<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\DiningTableResource;
use App\Models\DiningTable;
use App\Services\Qr\TableQrService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DiningTableQrController
{
    public function show(
        Request $request,
        DiningTable $table,
        OutletContext $outletContext,
        TableQrService $qrService,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $table->load('area');

        return ApiResponse::success(
            $this->qrResponsePayload($table, $qrService),
            'QR meja berhasil dibuat.',
        );
    }

    public function rotate(
        Request $request,
        DiningTable $table,
        OutletContext $outletContext,
        TableQrService $qrService,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $qrService->rotate($table);
        $table->refresh()->load('area');

        return ApiResponse::success(
            $this->qrResponsePayload($table, $qrService),
            'Token QR meja berhasil diputar.',
        );
    }

    /**
     * @return array{
     *     table: DiningTableResource,
     *     qr: array{payload: string, svg: string, download_url: string, file_name: string}
     * }
     */
    private function qrResponsePayload(DiningTable $table, TableQrService $qrService): array
    {
        return [
            'table' => new DiningTableResource($table),
            'qr' => [
                'payload' => $qrService->payload($table),
                'svg' => $qrService->svg($table),
                'download_url' => url('/api/tables/'.$table->id.'/qr.svg'),
                'file_name' => $qrService->fileName($table),
            ],
        ];
    }

    public function download(
        Request $request,
        DiningTable $table,
        OutletContext $outletContext,
        TableQrService $qrService,
    ): Response {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $fileName = $qrService->fileName($table);
        $disposition = $request->boolean('inline') ? 'inline' : 'attachment';

        return response($qrService->svg($table), Response::HTTP_OK, [
            'Content-Type' => 'image/svg+xml',
            'Content-Disposition' => $disposition.'; filename="'.$fileName.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
