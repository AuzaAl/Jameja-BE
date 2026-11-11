<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Activitylog\Models\Activity;

/**
 * @mixin Activity
 */
class SensitiveActionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $properties = $this->properties?->toArray() ?? [];

        return [
            'id' => $this->id,
            'log_name' => $this->log_name,
            'event' => $this->event,
            'action_type' => $properties['action_type'] ?? $this->event,
            'description' => $this->description,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'causer' => $this->whenLoaded(
                'causer',
                fn () => $this->causer === null ? null : [
                    'id' => $this->causer->getKey(),
                    'name' => (string) $this->causer->getAttribute('name'),
                ],
            ),
            'properties' => $properties,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
