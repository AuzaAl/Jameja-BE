<?php

namespace App\Services\Auth;

use App\Http\Resources\OutletResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\OutletContext;
use App\Support\SessionActivity;
use Illuminate\Http\Request;

final class AuthPayload
{
    public function __construct(
        private readonly TokenService $tokens,
        private readonly OutletContext $outletContext,
        private readonly SessionActivity $activity,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user, Request $request, ?string $deviceName = null): array
    {
        $user->loadMissing('outlet');

        $assignedOutlet = $user->outlet;
        $issued = $this->tokens->issue(
            $user,
            $deviceName ?: 'staff-api',
            $assignedOutlet?->getKey(),
        );

        if ($assignedOutlet !== null) {
            $this->outletContext->set($request, $assignedOutlet);
        }

        $this->activity->touch($request);

        return [
            'token' => $issued['plain_text_token'],
            'token_type' => 'Bearer',
            'user' => new UserResource($user),
            'current_outlet' => $assignedOutlet !== null ? new OutletResource($assignedOutlet) : null,
            'requires_outlet_selection' => $assignedOutlet === null,
            'must_change_password' => $user->must_change_password,
        ];
    }
}
