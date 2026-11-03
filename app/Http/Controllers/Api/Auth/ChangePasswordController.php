<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Resources\UserResource;
use App\Support\ApiResponse;
use App\Support\SessionActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class ChangePasswordController
{
    public function __invoke(
        ChangePasswordRequest $request,
        SessionActivity $activity,
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! Hash::check($request->string('current_password'), $user->password)) {
            return ApiResponse::validationError([
                'current_password' => ['Password saat ini salah.'],
            ], 'Password saat ini salah.');
        }

        $user->forceFill([
            'password' => $request->string('password')->toString(),
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        $currentToken = $request->user()?->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken
            ? $currentToken->getKey()
            : null;

        $otherTokens = $user->tokens();

        if ($currentTokenId !== null) {
            $otherTokens->where('id', '!=', $currentTokenId);
        }

        $otherTokens->delete();

        $activity->touch($request);
        $user->loadMissing('outlet');

        return ApiResponse::success([
            'user' => new UserResource($user),
        ], 'Password berhasil diganti.');
    }
}
