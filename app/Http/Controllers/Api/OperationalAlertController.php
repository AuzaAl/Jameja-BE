<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Services\Alerts\OperationalAlertService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OperationalAlertController
{
    public function index(
        Request $request,
        OutletContext $outletContext,
        OperationalAlertService $alerts,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'audience' => ['sometimes', Rule::in(['all', 'cashier', 'waiter', 'supervisor'])],
        ]);

        $audienceParam = $validated['audience'] ?? null;
        $user = $request->user();

        if ($audienceParam === 'all') {
            $audiences = [];
        } elseif (is_string($audienceParam)) {
            $audiences = [$audienceParam];
        } elseif ($user !== null && $user->hasAnyRole([Role::Admin->value, Role::Supervisor->value])) {
            $audiences = [];
        } elseif ($user !== null && $user->hasRole(Role::Waiter->value)) {
            $audiences = ['waiter'];
        } else {
            $audiences = ['cashier'];
        }

        return ApiResponse::success(
            $alerts->activeForOutlet($outletId, $audiences),
            'Daftar peringatan operasional aktif.',
        );
    }
}
