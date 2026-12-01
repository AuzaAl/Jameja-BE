<?php

namespace App\Http\Controllers\Api\Auth;

use App\Enums\Permission;
use App\Enums\Role;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class VerifyPinController
{
    public function __invoke(Request $request, OutletContext $outletContext): JsonResponse
    {
        $validated = $request->validate([
            'pin' => ['required', 'string', 'regex:/^\d{4,8}$/'],
            'permission' => ['sometimes', 'string', Rule::in(Permission::values())],
        ]);

        $actor = $request->user();
        if ($actor === null) {
            return ApiResponse::unauthorized();
        }

        $permission = $validated['permission'] ?? Permission::OrdersVoid->value;
        $outletId = $outletContext->id($request) ?? $actor->outlet_id;
        $pin = (string) $validated['pin'];

        $candidates = User::query()
            ->where('is_active', true)
            ->whereNotNull('pin')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', [
                Role::Supervisor->value,
                Role::Admin->value,
            ]))
            ->when(
                $outletId !== null,
                fn ($q) => $q->where(fn ($sub) => $sub
                    ->where('outlet_id', $outletId)
                    ->orWhereHas('roles', fn ($r) => $r->where('name', Role::Admin->value))),
            )
            ->get();

        $authorizer = $candidates->first(function (User $candidate) use ($pin, $permission): bool {
            if ($candidate->isPinLocked() || ! $candidate->can($permission)) {
                return false;
            }

            return $candidate->pin !== null && Hash::check($pin, $candidate->pin);
        });

        if ($authorizer === null) {
            return ApiResponse::error(
                'PIN otorisasi tidak valid atau tidak memiliki izin.',
                Response::HTTP_UNAUTHORIZED,
                null,
                null,
                'invalid_pin',
            );
        }

        return ApiResponse::success([
            'authorized' => true,
            'permission' => $permission,
            'authorizer' => new UserResource($authorizer),
        ], 'PIN otorisasi terverifikasi.');
    }
}
