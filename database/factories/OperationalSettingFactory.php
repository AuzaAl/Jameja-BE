<?php

namespace Database\Factories;

use App\Models\OperationalSetting;
use App\Models\Outlet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OperationalSetting>
 */
class OperationalSettingFactory extends Factory
{
    protected $model = OperationalSetting::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'tax_percent' => 0,
            'service_charge_percent' => 0,
            'rounding_increment' => 0,
            'pay_at_end' => true,
        ];
    }
}
