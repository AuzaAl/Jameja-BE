<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Resources\OutletResource;
use App\Http\Resources\UserResource;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use App\Support\SessionActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController
{
    public function __invoke(
        Request $request,
        OutletContext $outletContext,
        SessionActivity $activity,
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        $user->loadMissing('outlet');
        $locked = $activity->isLocked($request);

        if (! $locked) {
            $activity->touch($request);
        }

        $currentOutlet = $outletContext->outlet($request);

        return ApiResponse::success([
            'user' => new UserResource($user),
            'current_outlet' => $currentOutlet !== null ? new OutletResource($currentOutlet) : null,
            'requires_outlet_selection' => $currentOutlet === null,
            'session_locked' => $locked,
        ], 'Data sesi saat ini.');
    }
}
