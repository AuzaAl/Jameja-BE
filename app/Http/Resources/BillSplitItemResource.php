<?php

namespace App\Http\Resources;

use App\Models\BillSplitItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BillSplitItem
 */
class BillSplitItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $orderItem = $this->orderItem;

        return [
            'id' => $this->id,
            'order_item_id' => $this->order_item_id,
            'menu_name' => $orderItem?->menu_name,
            'unit_price' => $orderItem?->unit_price,
            'quantity' => $this->quantity,
            'amount' => $this->amount,
            'notes' => $orderItem?->notes,
        ];
    }
}
