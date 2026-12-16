<?php

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class QrOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'payment_status' => $this->payment_status->value,
            'payment_status_label' => $this->payment_status->label(),
            'subtotal' => (int) $this->subtotal,
            'discount_amount' => (int) $this->discount_amount,
            'voucher_code' => $this->voucher_code,
            'service_charge_percent' => (float) $this->service_charge_percent,
            'service_charge_amount' => (int) $this->service_charge_amount,
            'tax_percent' => (float) $this->tax_percent,
            'tax_amount' => (int) $this->tax_amount,
            'rounding_amount' => (int) $this->rounding_amount,
            'total_amount' => (int) $this->total_amount,
            'paid_amount' => (int) $this->paid_amount,
            'remaining_amount' => $this->remainingAmount(),
            'opened_via' => $this->opened_via,
            'source' => $this->source,
            'session_token' => $this->when($this->status->isActive(), fn () => $this->qr_session_token),
            'items' => QrOrderItemResource::collection($this->whenLoaded('items')),
            'created_at' => $this->created_at->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
        ];
    }
}
