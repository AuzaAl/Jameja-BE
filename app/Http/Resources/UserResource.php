<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'outlet_id' => $this->outlet_id,
            'is_active' => $this->is_active,
            'must_change_password' => $this->must_change_password,
            'password_changed_at' => $this->passwordChangedAtIso(),
            'has_pin' => $this->pin !== null,
            'pin_locked' => $this->isPinLocked(),
            'pin_locked_until' => $this->pinLockedUntilIso(),
            'outlet' => new OutletResource($this->whenLoaded('outlet')),
            'roles' => $this->getRoleNames()->values(),
            'permissions' => $this->getAllPermissions()->pluck('name')->values(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
