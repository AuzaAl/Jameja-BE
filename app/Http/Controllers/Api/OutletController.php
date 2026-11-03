<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Auth\SelectOutletRequest;
use App\Http\Resources\OutletResource;
use App\Models\Outlet;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OutletController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        $outlets = Outlet::query()
            ->where('is_active', true)
            ->when(! $user->hasRole('admin'), fn ($query) => $query->whereKey($user->outlet_id))
            ->orderBy('name')
            ->get();

        return ApiResponse::success(
            OutletResource::collection($outlets),
            'Daftar outlet yang dapat diakses.',
        );
    }

    public function select(
        SelectOutletRequest $request,
        OutletContext $outletContext,
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        $outlet = Outlet::query()
            ->whereKey($request->integer('outlet_id'))
            ->where('is_active', true)
            ->first();

        if ($outlet === null) {
            return ApiResponse::notFound('Outlet tidak ditemukan atau tidak aktif.');
        }

        if (! $user->canAccessOutlet((int) $outlet->getKey())) {
            return ApiResponse::error(
                'Anda tidak memiliki akses ke outlet ini.',
                403,
                null,
                null,
                'outlet_forbidden',
            );
        }

        $outletContext->set($request, $outlet);

        return ApiResponse::success([
            'outlet' => new OutletResource($outlet),
        ], 'Outlet berhasil dipilih.');
    }
}
