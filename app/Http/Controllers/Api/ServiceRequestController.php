<?php

namespace App\Http\Controllers\Api;

use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Http\Resources\ServiceRequestResource;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\ServiceRequests\ServiceRequestService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ServiceRequestController
{
    public function index(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'type' => ['sometimes', Rule::enum(ServiceRequestType::class)],
            'status' => ['sometimes', Rule::enum(ServiceRequestStatus::class)],
            'dining_table_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $perPage = isset($validated['per_page']) ? (int) $validated['per_page'] : 50;

        $serviceRequests = ServiceRequest::query()
            ->where('outlet_id', $outletId)
            ->with(['diningTable', 'order', 'handledBy'])
            ->when(
                isset($validated['type']),
                fn ($query) => $query->where('type', (string) $validated['type']),
            )
            ->when(
                isset($validated['status']),
                fn ($query) => $query->where('status', (string) $validated['status']),
            )
            ->when(
                isset($validated['dining_table_id']),
                fn ($query) => $query->where('dining_table_id', (int) $validated['dining_table_id']),
            )
            ->latest('id')
            ->limit($perPage)
            ->get();

        return ApiResponse::success(
            ServiceRequestResource::collection($serviceRequests),
            'Daftar permintaan layanan meja.',
        );
    }

    public function update(
        Request $request,
        ServiceRequest $serviceRequest,
        OutletContext $outletContext,
        ServiceRequestService $service,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $serviceRequest->outlet_id !== $outletId) {
            return ApiResponse::notFound('Permintaan tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([
                ServiceRequestStatus::Completed->value,
                ServiceRequestStatus::Cancelled->value,
            ])],
            'resolution_notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $updated = $service->update(
            $serviceRequest,
            $user,
            ServiceRequestStatus::from((string) $validated['status']),
            isset($validated['resolution_notes'])
                ? (string) $validated['resolution_notes']
                : null,
        );

        return ApiResponse::success(
            new ServiceRequestResource($updated),
            'Permintaan layanan meja berhasil diperbarui.',
        );
    }

    public function cashierInbox(Request $request, OutletContext $outletContext): JsonResponse
    {
        $request->merge([
            'type' => ServiceRequestType::RequestBill->value,
            'status' => $request->filled('status')
                ? $request->input('status')
                : ServiceRequestStatus::Pending->value,
        ]);

        return $this->index($request, $outletContext);
    }
}
