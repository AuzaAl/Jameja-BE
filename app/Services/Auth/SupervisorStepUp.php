<?php

namespace App\Services\Auth;

use App\Enums\Role;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

final class SupervisorStepUp
{
    /**
     * Issue a short-lived single-use step-up token bound to the current caller, device, outlet, and permission.
     *
     * @return array{token: string, expires_at: string}
     */
    public function issue(
        Request $request,
        User $actor,
        int $outletId,
        string $permission,
        User $authorizer,
    ): array {
        $ttlSeconds = max(30, (int) config('auth.step_up.ttl_seconds', 300));
        $expiresAt = now()->addSeconds($ttlSeconds);
        $plainToken = Str::random(48);

        Cache::put($this->stepUpKey($plainToken), [
            'actor_id' => (int) $actor->getKey(),
            'token_id' => $this->accessTokenId($request),
            'session_id' => $this->sessionId($request),
            'outlet_id' => $outletId,
            'permission' => $permission,
            'authorizer_id' => (int) $authorizer->getKey(),
            'authorizer_name' => (string) $authorizer->name,
            'expires_at' => $expiresAt->getTimestamp(),
        ], $expiresAt);

        return [
            'token' => $plainToken,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Authorize a sensitive action either via direct supervisor/admin authority or a single-use step-up token.
     *
     * @return array{approval?: array{authorizer_id: int, authorizer_name: string}, error?: JsonResponse}
     */
    public function authorize(
        Request $request,
        User $actor,
        int $outletId,
        string $permission,
        ?string $token,
    ): array {
        $cleanToken = is_string($token) ? trim($token) : '';

        if ($cleanToken !== '') {
            $record = Cache::pull($this->stepUpKey($cleanToken));

            if (! is_array($record)) {
                return ['error' => $this->invalidTokenResponse()];
            }

            if ((int) ($record['actor_id'] ?? 0) !== (int) $actor->getKey()
                || (int) ($record['outlet_id'] ?? 0) !== $outletId
                || (string) ($record['permission'] ?? '') !== $permission
                || (int) ($record['expires_at'] ?? 0) < now()->getTimestamp()) {
                return ['error' => $this->invalidTokenResponse()];
            }

            if (! $this->matchesCallerBinding($request, $record)) {
                return ['error' => $this->invalidTokenResponse()];
            }

            /** @var User|null $authorizer */
            $authorizer = User::query()
                ->whereKey((int) ($record['authorizer_id'] ?? 0))
                ->where('is_active', true)
                ->first();

            if ($authorizer === null
                || ! $authorizer->hasAnyRole([Role::Supervisor->value, Role::Admin->value])
                || ! $authorizer->canAccessOutlet($outletId)
                || ! $authorizer->can($permission)) {
                return ['error' => $this->invalidTokenResponse()];
            }

            return [
                'approval' => [
                    'authorizer_id' => (int) $authorizer->getKey(),
                    'authorizer_name' => (string) $authorizer->name,
                ],
            ];
        }

        if ($actor->hasAnyRole([Role::Supervisor->value, Role::Admin->value])) {
            return [
                'approval' => [
                    'authorizer_id' => (int) $actor->getKey(),
                    'authorizer_name' => (string) $actor->name,
                ],
            ];
        }

        return [
            'error' => ApiResponse::error(
                'Otorisasi PIN supervisor/admin diperlukan untuk aksi ini.',
                Response::HTTP_FORBIDDEN,
                null,
                [
                    'requires_step_up' => true,
                    'permission' => $permission,
                ],
                'supervisor_pin_required',
            ),
        ];
    }

    public function remainingLockSeconds(string $scopeKey): int
    {
        $lockedUntil = Cache::get($scopeKey.':lock');

        if (! is_int($lockedUntil)) {
            return 0;
        }

        $remaining = $lockedUntil - now()->getTimestamp();

        if ($remaining <= 0) {
            Cache::forget($scopeKey.':lock');

            return 0;
        }

        return $remaining;
    }

    public function recordFailure(string $scopeKey, int $maxAttempts, int $lockMinutes): int
    {
        $ttl = now()->addMinutes(max(1, $lockMinutes));
        $countKey = $scopeKey.':count';
        $attempts = (int) Cache::get($countKey, 0) + 1;

        Cache::put($countKey, $attempts, $ttl);

        if ($attempts >= max(1, $maxAttempts)) {
            $lockedUntil = $ttl->getTimestamp();
            Cache::put($scopeKey.':lock', $lockedUntil, $ttl);
            Cache::forget($countKey);

            return max(1, $lockedUntil - now()->getTimestamp());
        }

        return 0;
    }

    public function clearFailures(string $scopeKey): void
    {
        Cache::forget($scopeKey.':count');
        Cache::forget($scopeKey.':lock');
    }

    public function lockedResponse(int $retryAfterSeconds, string $code, string $message): JsonResponse
    {
        return ApiResponse::error(
            $message,
            Response::HTTP_LOCKED,
            null,
            [
                'locked_until' => now()->addSeconds($retryAfterSeconds)->toIso8601String(),
                'retry_after_seconds' => $retryAfterSeconds,
            ],
            $code,
        );
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function matchesCallerBinding(Request $request, array $record): bool
    {
        $expectedTokenId = isset($record['token_id']) ? (int) $record['token_id'] : null;
        $currentTokenId = $this->accessTokenId($request);

        if ($expectedTokenId !== null) {
            return $currentTokenId === $expectedTokenId;
        }

        $expectedSessionId = isset($record['session_id']) && is_string($record['session_id'])
            ? $record['session_id']
            : null;

        return $currentTokenId === null
            && $expectedSessionId !== null
            && $this->sessionId($request) === $expectedSessionId;
    }

    private function accessTokenId(Request $request): ?int
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
    }

    private function sessionId(Request $request): ?string
    {
        return $request->hasSession() ? $request->session()->getId() : null;
    }

    private function stepUpKey(string $plainToken): string
    {
        return 'auth:step_up:'.hash('sha256', $plainToken);
    }

    private function invalidTokenResponse(): JsonResponse
    {
        return ApiResponse::error(
            'Token otorisasi supervisor tidak valid atau telah kedaluwarsa.',
            Response::HTTP_FORBIDDEN,
            null,
            [
                'requires_step_up' => true,
            ],
            'invalid_step_up_token',
        );
    }
}
