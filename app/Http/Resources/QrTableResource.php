<?php

namespace App\Http\Resources;

use App\Models\DiningTable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DiningTable
 */
class QrTableResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'capacity' => $this->capacity,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'is_grouped' => $this->isGrouped(),
            'area' => $this->whenLoaded('area', fn () => $this->area === null ? null : [
                'id' => $this->area->id,
                'name' => $this->area->name,
            ]),
            'outlet' => $this->whenLoaded('outlet', fn () => $this->outlet === null ? null : [
                'id' => $this->outlet->id,
                'name' => $this->outlet->name,
                'slug' => $this->outlet->slug,
            ]),
        ];
    }
}
