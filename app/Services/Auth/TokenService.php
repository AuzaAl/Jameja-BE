<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

final class TokenService
{
    /**
     * @return array{token: PersonalAccessToken, plain_text_token: string}
     */
    public function issue(User $user, string $deviceName, ?int $outletId = null): array
    {
        $newToken = $user->createToken($deviceName);
        $token = $newToken->accessToken;

        $token->forceFill([
            'outlet_id' => $outletId,
            'last_activity_at' => now(),
        ])->save();

        return [
            'token' => $token,
            'plain_text_token' => $newToken->plainTextToken,
        ];
    }

    public function revokeCurrent(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            return false;
        }

        return (bool) $token->delete();
    }
}
