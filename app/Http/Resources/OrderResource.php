<?php

namespace App\Http\Resources;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $primaryPayment = null;
        if ($this->relationLoaded('payments')) {
            /** @var Payment|null $paid */
            $paid = $this->payments->first(fn (Payment $p): bool => $p->status === PaymentStatus::Paid);
            $primaryPayment = $paid ?? $this->payments->sortByDesc('id')->first();
        }

        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'dining_table_id' => $this->dining_table_id,
            'dining_table' => $this->whenLoaded(
                'diningTable',
                fn () => $this->diningTable === null ? null : [
                    'id' => $this->diningTable->id,
                    'code' => $this->diningTable->code,
                    'name' => $this->diningTable->name,
                    'status' => $this->diningTable->status->value,
                    'status_label' => $this->diningTable->status->label(),
                ],
            ),
            'table_group_id' => $this->table_group_id,
            'table_group' => new TableGroupResource($this->whenLoaded('tableGroup')),
            'code' => $this->code,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'status_changed_at' => ($this->status_changed_at ?? $this->updated_at)->toIso8601String(),
            'status_elapsed_minutes' => max(0, (int) ($this->status_changed_at ?? $this->updated_at)->diffInMinutes(now())),
            'payment_status' => $this->payment_status->value,
            'payment_status_label' => $this->payment_status->label(),
            'subtotal' => $this->subtotal,
            'discount_amount' => $this->discount_amount,
            'voucher_id' => $this->voucher_id,
            'voucher_code' => $this->voucher_code,
            'primary_payment_method' => $primaryPayment?->method,
            'primary_payment_method_label' => $primaryPayment?->methodLabel(),
            'service_charge_percent' => (float) $this->service_charge_percent,
            'service_charge_amount' => $this->service_charge_amount,
            'tax_percent' => (float) $this->tax_percent,
            'tax_amount' => $this->tax_amount,
            'rounding_increment' => $this->rounding_increment,
            'rounding_amount' => $this->rounding_amount,
            'total_amount' => $this->total_amount,
            'paid_amount' => $this->paid_amount,
            'remaining_amount' => $this->remainingAmount(),
            'notes' => $this->notes,
            'items' => $this->whenLoaded(
                'items',
                fn () => OrderItemResource::collection($this->items),
            ),
            'opened_via' => $this->opened_via,
            'source' => $this->source,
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
            'closed_at' => $this->closed_at?->toIso8601String(),
            'bill_splits' => $this->whenLoaded(
                'billSplits',
                fn () => BillSplitResource::collection($this->billSplits),
            ),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
