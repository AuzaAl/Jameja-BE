<?php

namespace App\Http\Resources;

use App\Models\Menu;
use App\Services\Storage\MenuPhotoStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Menu
 */
class MenuResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $photoStorage = app(MenuPhotoStorage::class);

        return [
            'id' => $this->id,
            'menu_category_id' => $this->menu_category_id,
            'category' => new MenuCategoryResource($this->whenLoaded('category')),
            'name' => $this->name,
            'sku' => $this->sku,
            'description' => $this->description,
            'price' => $this->price,
            'cost_price' => (int) ($this->cost_price ?? 0),
            'station' => $this->station->value,
            'station_label' => $this->station->label(),
            'is_available' => $this->is_available,
            'is_sold_out' => ! $this->is_available,
            'photo_path' => $this->photo_path,
            'photo_url' => $photoStorage->url($this->photo_path),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
