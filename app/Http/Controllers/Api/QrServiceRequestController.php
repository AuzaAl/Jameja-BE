<?php

namespace App\Http\Controllers\Api;

use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Http\Resources\ServiceRequestResource;
use App\Models\ServiceRequest;
use App\Services\Qr\QrContext;
use App\Services\ServiceRequests\ServiceRequestService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QrServiceRequestController
{
    public function callWaiter(
        string $token,
        Request $request,
        ServiceRequestService $service,
        QrContext $context,
    ): JsonResponse {
        return $this->create($token, $request, $service, $context, ServiceRequestType::CallWaiter);
    }

    public function requestBill(
        string $token,
        Request $request,
        ServiceRequestService $service,
        QrContext $context,
    ): JsonResponse {
        return $this->create($token, $request, $service, $context, ServiceRequestType::RequestBill);
    }

    public function cancel(
        string $token,
        ServiceRequest $serviceRequest,
        Request $request,
        QrContext $context,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if ($serviceRequest->dining_table_id !== $table->id) {
            return ApiResponse::notFound('Permintaan layanan tidak ditemukan untuk meja ini.');
        }

        if ($mismatch = $context->resolveSessionHeader($request, $context->activeOrder($table))) {
            return $mismatch;
        }

        if ($serviceRequest->status !== ServiceRequestStatus::Pending) {
            return ApiResponse::conflict('Permintaan layanan sudah diproses dan tidak dapat dibatalkan.');
        }

        $serviceRequest->forceFill([
            'status' => ServiceRequestStatus::Cancelled,
            'handled_at' => now(),
            'resolution_notes' => 'Dibatalkan oleh tamu dari layar QR.',
        ])->save();

        return ApiResponse::success(
            new ServiceRequestResource($serviceRequest->refresh()),
            'Panggilan berhasil dibatalkan.',
        );
    }

    private function create(
        string $token,
        Request $request,
        ServiceRequestService $service,
        QrContext $context,
        ServiceRequestType $type,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if ($mismatch = $context->resolveSessionHeader($request, $context->activeOrder($table))) {
            return $mismatch;
        }

        $validated = $request->validate([
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $result = $service->create(
            $table,
            $type,
            isset($validated['notes']) ? (string) $validated['notes'] : null,
        );

        $data = [
            'request' => new ServiceRequestResource($result['request']),
            'duplicate' => $result['duplicate'],
        ];

        $message = $result['duplicate']
            ? 'Permintaan sudah dikirim dan masih menunggu tindakan staff.'
            : sprintf('Permintaan %s berhasil dikirim ke staff.', $type->label());

        return $result['duplicate']
            ? ApiResponse::success($data, $message)
            : ApiResponse::created($data, $message);
    }
}
