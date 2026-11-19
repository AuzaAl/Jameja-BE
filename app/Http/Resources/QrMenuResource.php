<?php

namespace App\Http\Resources;

use App\Models\Menu;
use App\Services\Storage\MenuPhotoStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Menu
 */
class QrMenuResource extends JsonResource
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
            'name' => $this->name,
            'description' => $this->description,
            'price' => $this->price,
            'is_available' => $this->is_available,
            'is_sold_out' => ! $this->is_available,
            'photo_url' => $photoStorage->url($this->photo_path),
        ];
    }
}
