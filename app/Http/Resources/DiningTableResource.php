<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use App\Models\DiningTable;
use App\Services\Qr\TableQrService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DiningTable
 */
class DiningTableResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $canManage = $user !== null && $user->can(Permission::TablesManage->value);

        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'area_id' => $this->area_id,
            'area' => new AreaResource($this->whenLoaded('area')),
            'code' => $this->code,
            'name' => $this->name,
            'capacity' => $this->capacity,
            'pos_x' => $this->pos_x,
            'pos_y' => $this->pos_y,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'status_changed_at' => ($this->status_changed_at ?? $this->updated_at)?->toIso8601String(),
            'status_elapsed_minutes' => ($ts = $this->status_changed_at ?? $this->updated_at) !== null
                ? max(0, (int) $ts->diffInMinutes(now()))
                : 0,
            'table_group_id' => $this->table_group_id,
            'is_grouped' => $this->isGrouped(),
            'table_group' => new TableGroupResource($this->whenLoaded('tableGroup')),
            'is_active' => $this->is_active,
            'qr_scans_today' => $this->resource instanceof DiningTable ? $this->resource->scansTodayCount() : 0,
            'qr_token' => $this->when($canManage, fn () => $this->qr_token),
            'qr_payload' => $this->when(
                $canManage && $this->qr_token !== null,
                fn () => $this->resource instanceof DiningTable
                    ? app(TableQrService::class)->payload($this->resource)
                    : null,
            ),
            'qr_download_url' => $this->when(
                $canManage,
                fn () => url('/api/tables/'.$this->id.'/qr.svg'),
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
