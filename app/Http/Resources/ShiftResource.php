<?php

namespace App\Http\Resources;

use App\Models\Shift;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Shift
 */
class ShiftResource extends JsonResource
{
    protected bool $preserveKeys = true;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'is_open' => $this->isOpen(),
            'opening_cash' => $this->opening_cash,
            'expected_cash' => $this->expected_cash,
            'counted_cash' => $this->counted_cash,
            'cash_difference' => $this->cash_difference,
            'difference_status' => $this->differenceStatus(),
            'difference_status_label' => $this->differenceStatusLabel(),
            'total_sales' => $this->total_sales,
            'cash_sales' => $this->cash_sales,
            'non_cash_sales' => $this->non_cash_sales,
            'total_refunds' => $this->total_refunds,
            'cash_refunds' => $this->cash_refunds,
            'net_sales' => $this->netSales(),
            'total_orders' => $this->total_orders,
            'cash_breakdown' => $this->cash_breakdown,
            'opening_notes' => $this->opening_notes,
            'closing_notes' => $this->closing_notes,
            'opened_by' => $this->whenLoaded(
                'openedBy',
                fn () => $this->openedBy === null ? null : [
                    'id' => $this->openedBy->id,
                    'name' => $this->openedBy->name,
                ],
            ),
            'closed_by' => $this->whenLoaded(
                'closedBy',
                fn () => $this->closedBy === null ? null : [
                    'id' => $this->closedBy->id,
                    'name' => $this->closedBy->name,
                ],
            ),
            'opened_at' => $this->opened_at->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'duration_minutes' => $this->durationMinutes(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
