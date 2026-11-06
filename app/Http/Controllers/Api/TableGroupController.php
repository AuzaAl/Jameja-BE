<?php

namespace App\Http\Controllers\Api;

use App\Enums\TableGroupStatus;
use App\Http\Resources\TableGroupResource;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\TableGroup;
use App\Services\Tables\TableGroupService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TableGroupController
{
    public function index(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $request->validate([
            'status' => ['sometimes', Rule::enum(TableGroupStatus::class)],
        ]);

        $status = $request->filled('status')
            ? (string) $request->input('status')
            : TableGroupStatus::Active->value;

        $groups = TableGroup::query()
            ->where('outlet_id', $outletId)
            ->where('status', $status)
            ->with(['tables.area', 'activeOrder.openedBy'])
            ->latest('id')
            ->get();

        return ApiResponse::success(
            TableGroupResource::collection($groups),
            'Daftar grup meja.',
        );
    }

    public function show(
        Request $request,
        TableGroup $tableGroup,
        OutletContext $outletContext,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $tableGroup->outlet_id !== $outletId) {
            return ApiResponse::notFound('Grup meja tidak ditemukan pada outlet aktif.');
        }

        $tableGroup->load(['tables.area', 'activeOrder.openedBy', 'activeOrder.items']);

        return ApiResponse::success(
            new TableGroupResource($tableGroup),
            'Detail grup meja.',
        );
    }

    public function store(
        Request $request,
        OutletContext $outletContext,
        TableGroupService $service,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'table_ids' => ['required', 'array', 'min:2'],
            'table_ids.*' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        /** @var Outlet $outlet */
        $outlet = Outlet::query()->findOrFail($outletId);

        /** @var array<int, int> $tableIds */
        $tableIds = $validated['table_ids'];
        $name = isset($validated['name']) ? (string) $validated['name'] : null;

        $group = $service->create(
            outlet: $outlet,
            tableIds: $tableIds,
            name: $name,
            user: $request->user(),
        );

        return ApiResponse::created(
            new TableGroupResource($group),
            sprintf('Meja berhasil digabungkan ke %s.', $group->displayName()),
        );
    }

    public function addTable(
        Request $request,
        TableGroup $tableGroup,
        OutletContext $outletContext,
        TableGroupService $service,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $tableGroup->outlet_id !== $outletId) {
            return ApiResponse::notFound('Grup meja tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'table_id' => ['required', 'integer', 'min:1'],
        ]);

        /** @var DiningTable $table */
        $table = DiningTable::query()
            ->where('outlet_id', $outletId)
            ->findOrFail($validated['table_id']);

        $updated = $service->addTable($tableGroup, $table);

        return ApiResponse::success(
            new TableGroupResource($updated),
            sprintf('Meja %s berhasil ditambahkan ke grup meja.', $table->code),
        );
    }

    public function removeTable(
        Request $request,
        TableGroup $tableGroup,
        DiningTable $table,
        OutletContext $outletContext,
        TableGroupService $service,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $tableGroup->outlet_id !== $outletId) {
            return ApiResponse::notFound('Grup meja tidak ditemukan pada outlet aktif.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $updated = $service->removeTable($tableGroup, $table);

        return ApiResponse::success(
            new TableGroupResource($updated),
            sprintf('Meja %s berhasil dilepaskan dari grup meja.', $table->code),
        );
    }

    public function dissolve(
        Request $request,
        TableGroup $tableGroup,
        OutletContext $outletContext,
        TableGroupService $service,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $tableGroup->outlet_id !== $outletId) {
            return ApiResponse::notFound('Grup meja tidak ditemukan pada outlet aktif.');
        }

        $service->dissolve($tableGroup, $request->user());

        return ApiResponse::success(
            new TableGroupResource($tableGroup->fresh()->load(['tables.area', 'activeOrder'])),
            'Grup meja berhasil dibubarkan.',
        );
    }
}
