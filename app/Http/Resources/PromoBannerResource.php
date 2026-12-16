<?php

namespace App\Http\Resources;

use App\Models\PromoBanner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PromoBanner
 */
class PromoBannerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'badge_text' => $this->badge_text,
            'image_path' => $this->image_path,
            'image_url' => $this->resolvedImageUrl(),
            'target_menu_id' => $this->target_menu_id,
            'target_menu_name' => $this->whenLoaded('targetMenu', fn () => $this->targetMenu?->name),
            'voucher_code' => $this->voucher_code,
            'sort_order' => $this->sort_order,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
