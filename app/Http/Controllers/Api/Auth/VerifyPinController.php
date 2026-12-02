<?php

namespace App\Http\Controllers\Api\Auth;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use App\Services\Auth\SupervisorStepUp;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class VerifyPinController
{
    public function __invoke(
        Request $request,
        OutletContext $outletContext,
        SupervisorStepUp $stepUp,
    ): JsonResponse {
        $validated = $request->validate([
            'pin' => ['required', 'string', 'regex:/^\d{4,8}$/'],
            'permission' => ['sometimes', 'string', Rule::in(Permission::values())],
            'authorizer_id' => ['sometimes', 'integer', 'exists:users,id'],
        ]);

        $actor = $request->user();
        if ($actor === null) {
            return ApiResponse::unauthorized();
        }

        if (! $actor->is_active) {
            return ApiResponse::error(
                'Akun Anda tidak aktif. Hubungi admin.',
                Response::HTTP_FORBIDDEN,
                null,
                null,
                'account_inactive',
            );
        }

        $outletId = $outletContext->id($request);
        if ($outletId === null) {
            return ApiResponse::error(
                'Pilih outlet terlebih dahulu untuk melanjutkan.',
                Response::HTTP_CONFLICT,
                null,
                ['requires_outlet_selection' => true],
                'outlet_required',
            );
        }

        $actorLockKey = sprintf('auth:verify_pin:actor:%d:%d', $outletId, $actor->getKey());
        $outletLockKey = sprintf('auth:verify_pin:outlet:%d', $outletId);

        $remainingActorLock = $stepUp->remainingLockSeconds($actorLockKey);
        $remainingOutletLock = $stepUp->remainingLockSeconds($outletLockKey);
        $remainingLock = max($remainingActorLock, $remainingOutletLock);

        if ($remainingLock > 0) {
            return $stepUp->lockedResponse(
                $remainingLock,
                'pin_locked',
                'Verifikasi PIN terkunci sementara karena terlalu banyak percobaan.',
            );
        }

        $permission = $validated['permission'] ?? Permission::OrdersVoid->value;
        $pin = (string) $validated['pin'];
        $targetAuthorizerId = isset($validated['authorizer_id']) ? (int) $validated['authorizer_id'] : null;

        $candidates = User::query()
            ->where('is_active', true)
            ->whereNotNull('pin')
            ->when($targetAuthorizerId !== null, fn ($q) => $q->whereKey($targetAuthorizerId))
            ->whereHas('roles', fn ($q) => $q->whereIn('name', [
                Role::Supervisor->value,
                Role::Admin->value,
            ]))
            ->where(fn ($sub) => $sub
                ->where('outlet_id', $outletId)
                ->orWhereHas('roles', fn ($r) => $r->where('name', Role::Admin->value)))
            ->get();

        $authorizer = $candidates->first(function (User $candidate) use ($pin, $permission): bool {
            if ($candidate->isPinLocked() || ! $candidate->can($permission)) {
                return false;
            }

            return $candidate->pin !== null && Hash::check($pin, $candidate->pin);
        });

        if ($authorizer === null) {
            if ($targetAuthorizerId !== null && $candidates->count() === 1) {
                $targetCandidate = $candidates->first();
                if ($targetCandidate !== null && ! $targetCandidate->isPinLocked()) {
                    $targetCandidate->registerFailedPinAttempt();
                }
            }

            $maxAttempts = max(1, (int) config('auth.pin.max_attempts', 5));
            $lockMinutes = max(1, (int) config('auth.pin.lock_minutes', 5));

            $actorLockedNow = $stepUp->recordFailure($actorLockKey, $maxAttempts, $lockMinutes);
            $outletLockedNow = $stepUp->recordFailure($outletLockKey, $maxAttempts * 2, $lockMinutes);
            $lockedNow = max($actorLockedNow, $outletLockedNow);

            if ($lockedNow > 0) {
                return $stepUp->lockedResponse(
                    $lockedNow,
                    'pin_locked',
                    'Verifikasi PIN terkunci sementara karena terlalu banyak percobaan.',
                );
            }

            return ApiResponse::error(
                'PIN otorisasi tidak valid atau tidak memiliki izin.',
                Response::HTTP_UNAUTHORIZED,
                null,
                null,
                'invalid_pin',
            );
        }

        $stepUp->clearFailures($actorLockKey);
        $stepUp->clearFailures($outletLockKey);
        $authorizer->clearPinFailures();

        $issued = $stepUp->issue($request, $actor, $outletId, $permission, $authorizer);

        return ApiResponse::success([
            'authorized' => true,
            'permission' => $permission,
            'step_up_token' => $issued['token'],
            'expires_at' => $issued['expires_at'],
            'authorizer' => [
                'id' => $authorizer->getKey(),
                'name' => $authorizer->name,
                'roles' => $authorizer->getRoleNames()->values(),
            ],
        ], 'PIN otorisasi terverifikasi.');
    }
}
