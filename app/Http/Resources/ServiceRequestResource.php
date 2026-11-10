<?php

namespace App\Http\Resources;

use App\Models\ServiceRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ServiceRequest
 */
class ServiceRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'notes' => $this->notes,
            'request_count' => $this->request_count,
            'table' => $this->whenLoaded(
                'diningTable',
                fn () => $this->diningTable === null ? null : [
                    'id' => $this->diningTable->id,
                    'code' => $this->diningTable->code,
                    'name' => $this->diningTable->name,
                    'status' => $this->diningTable->status->value,
                    'status_label' => $this->diningTable->status->label(),
                ],
            ),
            'session' => $this->whenLoaded(
                'order',
                fn () => $this->order === null ? null : [
                    'id' => $this->order->id,
                    'code' => $this->order->code,
                    'status' => $this->order->status->value,
                    'payment_status' => $this->order->payment_status->value,
                    'total_amount' => (int) $this->order->total_amount,
                    'remaining_amount' => $this->order->remainingAmount(),
                ],
            ),
            'handled_by' => $this->whenLoaded(
                'handledBy',
                fn () => $this->handledBy === null ? null : [
                    'id' => $this->handledBy->id,
                    'name' => $this->handledBy->name,
                ],
            ),
            'handled_at' => $this->handled_at?->toIso8601String(),
            'resolution_notes' => $this->resolution_notes,
            'requested_at' => $this->created_at->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
