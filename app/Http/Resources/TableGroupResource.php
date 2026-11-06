<?php

namespace App\Http\Resources;

use App\Models\TableGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TableGroup
 */
class TableGroupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'name' => $this->name,
            'display_name' => $this->displayName(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'total_capacity' => $this->totalCapacity(),
            'tables_count' => $this->tables()->count(),
            'tables' => DiningTableResource::collection($this->whenLoaded('tables')),
            'active_order' => $this->whenLoaded(
                'activeOrder',
                fn () => $this->activeOrder !== null ? new OrderResource($this->activeOrder) : null,
            ),
            'opened_at' => $this->opened_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
