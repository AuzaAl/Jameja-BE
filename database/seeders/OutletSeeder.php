<?php

namespace Database\Seeders;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Models\Area;
use App\Models\DiningTable;
use App\Models\OperationalSetting;
use App\Models\Outlet;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class OutletSeeder extends Seeder
{
    /**
     * Seed demo outlets, areas, and dining tables.
     */
    public function run(): void
    {
        /** @var array<int, array{name: string, slug: string, address: string, phone: string}> $outlets */
        $outlets = [
            [
                'name' => 'JaMeja Demo Pusat',
                'slug' => 'jameja-pusat',
                'address' => 'Jl. Merdeka No. 10, Jakarta Pusat',
                'phone' => '021-5550001',
            ],
            [
                'name' => 'JaMeja Demo Cabang',
                'slug' => 'jameja-cabang',
                'address' => 'Jl. Asia Afrika No. 20, Bandung',
                'phone' => '022-5550002',
            ],
        ];

        foreach ($outlets as $outletData) {
            $outlet = Outlet::updateOrCreate(
                ['slug' => $outletData['slug']],
                [
                    'name' => $outletData['name'],
                    'address' => $outletData['address'],
                    'phone' => $outletData['phone'],
                    'timezone' => 'Asia/Jakarta',
                    'is_active' => true,
                ],
            );

            OperationalSetting::query()->firstOrCreate(
                ['outlet_id' => $outlet->getKey()],
                [
                    'tax_percent' => 0,
                    'service_charge_percent' => 0,
                    'rounding_increment' => 0,
                    'pay_at_end' => true,
                ],
            );

            $this->seedAreasAndTables($outlet, $outletData['slug']);
        }
    }

    private function seedAreasAndTables(Outlet $outlet, string $outletSlug): void
    {
        /** @var array<int, array{name: string, sort_order: int, tables: int, capacity: int}> $areas */
        $areas = [
            ['name' => 'Indoor', 'sort_order' => 1, 'tables' => 4, 'capacity' => 4],
            ['name' => 'Outdoor', 'sort_order' => 2, 'tables' => 2, 'capacity' => 4],
            ['name' => 'VIP', 'sort_order' => 3, 'tables' => 2, 'capacity' => 8],
        ];

        foreach ($areas as $areaData) {
            $area = Area::updateOrCreate(
                [
                    'outlet_id' => $outlet->getKey(),
                    'name' => $areaData['name'],
                ],
                [
                    'sort_order' => $areaData['sort_order'],
                    'is_active' => true,
                ],
            );

            for ($number = 1; $number <= $areaData['tables']; $number++) {
                $code = sprintf('%s-%02d', Str::upper(Str::substr($areaData['name'], 0, 3)), $number);

                $existing = DiningTable::query()
                    ->where('outlet_id', $outlet->getKey())
                    ->where('code', $code)
                    ->with('activeOrder')
                    ->first();

                if ($existing === null) {
                    DiningTable::query()->create([
                        'outlet_id' => $outlet->getKey(),
                        'area_id' => $area->getKey(),
                        'code' => $code,
                        'name' => $areaData['name'].' '.$number,
                        'capacity' => $areaData['capacity'],
                        'qr_token' => $outletSlug.'-'.Str::slug($code),
                        'status' => DiningTableStatus::Available,
                        'is_active' => true,
                    ]);

                    continue;
                }

                $updates = [
                    'area_id' => $area->getKey(),
                    'name' => $areaData['name'].' '.$number,
                    'capacity' => $areaData['capacity'],
                    'qr_token' => $outletSlug.'-'.Str::slug($code),
                ];

                // Reconcile tables whose status drifted to available while an active order still exists.
                if ($existing->activeOrder !== null && $existing->status === DiningTableStatus::Available) {
                    $updates['status'] = match ($existing->activeOrder->status) {
                        OrderStatus::Preparing => DiningTableStatus::Processing,
                        OrderStatus::Ready => DiningTableStatus::Ready,
                        OrderStatus::Served => DiningTableStatus::Payment,
                        default => DiningTableStatus::Occupied,
                    };
                }

                $existing->update($updates);
            }
        }
    }
}
