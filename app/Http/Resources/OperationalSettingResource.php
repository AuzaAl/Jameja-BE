<?php

namespace App\Http\Resources;

use App\Models\OperationalSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OperationalSetting
 */
class OperationalSettingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'tax_percent' => (float) $this->tax_percent,
            'service_charge_percent' => (float) $this->service_charge_percent,
            'rounding_increment' => $this->rounding_increment,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
