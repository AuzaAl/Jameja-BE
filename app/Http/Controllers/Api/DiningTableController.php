<?php

namespace App\Http\Controllers\Api;

use App\Enums\DiningTableStatus;
use App\Http\Resources\DiningTableResource;
use App\Models\DiningTable;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DiningTableController
{
    public function index(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $request->validate([
            'area_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::enum(DiningTableStatus::class)],
            'is_active' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'string', 'max:100'],
        ]);

        $tables = DiningTable::query()
            ->where('outlet_id', $outletId)
            ->with('area')
            ->when($request->filled('area_id'), fn ($query) => $query->where('area_id', $request->integer('area_id')))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when($request->has('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = '%'.$request->string('search')->toString().'%';

                $query->where(function ($query) use ($search) {
                    $query->whereLike('code', $search, caseSensitive: false)
                        ->orWhereLike('name', $search, caseSensitive: false);
                });
            })
            ->orderBy('code')
            ->get();

        return ApiResponse::success(
            DiningTableResource::collection($tables),
            'Daftar meja.',
        );
    }

    public function show(Request $request, DiningTable $table, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        $table->load('area');

        return ApiResponse::success(
            new DiningTableResource($table),
            'Detail meja.',
        );
    }

    public function store(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ($request->filled('code')) {
            $request->merge(['code' => trim((string) $request->input('code'))]);
        }

        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:32',
                'alpha_dash',
                Rule::unique('dining_tables', 'code')
                    ->where(fn ($query) => $query->where('outlet_id', $outletId)),
            ],
            'name' => ['nullable', 'string', 'max:255'],
            'area_id' => [
                'nullable',
                'integer',
                Rule::exists('areas', 'id')
                    ->where(fn ($query) => $query->where('outlet_id', $outletId)),
            ],
            'capacity' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'pos_x' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'pos_y' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $validated['outlet_id'] = $outletId;
        $validated['capacity'] = $validated['capacity'] ?? 2;
        $validated['qr_token'] = Str::lower(Str::random(12));
        $validated['status'] = DiningTableStatus::Available;
        $validated['is_active'] = $request->boolean('is_active', true);

        $table = DiningTable::query()->create($validated)->load('area');

        return ApiResponse::created(
            new DiningTableResource($table),
            'Meja berhasil dibuat.',
        );
    }

    public function update(Request $request, DiningTable $table, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        if ($request->filled('code')) {
            $request->merge(['code' => trim((string) $request->input('code'))]);
        }

        $validated = $request->validate([
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:32',
                'alpha_dash',
                Rule::unique('dining_tables', 'code')
                    ->where(fn ($query) => $query->where('outlet_id', $outletId))
                    ->ignore($table->id),
            ],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'area_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('areas', 'id')
                    ->where(fn ($query) => $query->where('outlet_id', $outletId)),
            ],
            'capacity' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
            'pos_x' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'pos_y' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($request->has('is_active')) {
            $validated['is_active'] = $request->boolean('is_active');
        }

        $table->update($validated);

        return ApiResponse::success(
            new DiningTableResource($table->refresh()->load('area')),
            'Meja berhasil diperbarui.',
        );
    }

    public function updateLayout(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'positions' => ['required', 'array', 'min:1', 'max:200'],
            'positions.*.id' => [
                'required',
                'integer',
                Rule::exists('dining_tables', 'id')
                    ->where(fn ($query) => $query->where('outlet_id', $outletId)),
            ],
            'positions.*.pos_x' => ['required', 'integer', 'min:0', 'max:10000'],
            'positions.*.pos_y' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);

        /** @var array<int, array{id: int, pos_x: int, pos_y: int}> $positions */
        $positions = $validated['positions'];

        DB::transaction(function () use ($outletId, $positions): void {
            foreach ($positions as $entry) {
                DiningTable::query()
                    ->where('outlet_id', $outletId)
                    ->whereKey((int) $entry['id'])
                    ->update([
                        'pos_x' => (int) $entry['pos_x'],
                        'pos_y' => (int) $entry['pos_y'],
                    ]);
            }
        });

        $tables = DiningTable::query()
            ->where('outlet_id', $outletId)
            ->with('area')
            ->orderBy('code')
            ->get();

        return ApiResponse::success(
            DiningTableResource::collection($tables),
            'Tata letak denah meja berhasil disimpan.',
        );
    }

    public function destroy(Request $request, DiningTable $table, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $table->outlet_id !== $outletId) {
            return ApiResponse::notFound('Meja tidak ditemukan pada outlet aktif.');
        }

        if ($table->activeOrder()->exists()) {
            return ApiResponse::conflict(
                'Meja masih memiliki pesanan aktif. Tutup pesanan terlebih dahulu.',
            );
        }

        if ($table->orders()->exists()) {
            return ApiResponse::conflict(
                'Meja sudah memiliki riwayat pesanan. Nonaktifkan meja jika sudah tidak digunakan.',
            );
        }

        $table->delete();

        return ApiResponse::noContent('Meja berhasil dihapus.');
    }
}
