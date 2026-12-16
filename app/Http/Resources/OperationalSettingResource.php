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
            'pay_at_end' => (bool) $this->pay_at_end,
            'receipt_contact' => $this->receipt_contact,
            'receipt_header' => $this->receipt_header,
            'receipt_footer' => $this->receipt_footer,
            'auto_open_session_on_qr' => (bool) ($this->auto_open_session_on_qr ?? false),
            'require_opening_cash' => (bool) ($this->require_opening_cash ?? true),
            'blind_cash_count' => (bool) ($this->blind_cash_count ?? true),
            'default_opening_cash' => (int) ($this->default_opening_cash ?? 500000),
            'cash_tolerance_amount' => (int) ($this->cash_tolerance_amount ?? 10000),
            'auto_lock_minutes' => (int) ($this->auto_lock_minutes ?? 10),
            'printer_routing' => $this->printer_routing,
            'payment_methods_config' => $this->resource instanceof OperationalSetting
                ? $this->resource->resolvedPaymentMethods()
                : $this->payment_methods_config,
            'mdr_bearer' => $this->mdr_bearer ?? 'Ditanggung Restoran',
            'settlement_account' => $this->settlement_account,
            'notification_preferences' => $this->resource instanceof OperationalSetting
                ? $this->resource->resolvedNotificationPreferences()
                : $this->notification_preferences,
            'wifi_info' => $this->wifi_info,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
