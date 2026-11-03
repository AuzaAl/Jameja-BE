<?php

namespace Database\Seeders;

use App\Enums\Station;
use App\Models\Menu;
use App\Models\MenuCategory;
use Illuminate\Database\Seeder;

class MenuSeeder extends Seeder
{
    /**
     * Seed global menu categories and items.
     */
    public function run(): void
    {
        /** @var array<int, array{name: string, slug: string, sort_order: int}> $categories */
        $categories = [
            ['name' => 'Makanan', 'slug' => 'makanan', 'sort_order' => 1],
            ['name' => 'Minuman', 'slug' => 'minuman', 'sort_order' => 2],
            ['name' => 'Camilan', 'slug' => 'camilan', 'sort_order' => 3],
        ];

        /** @var array<string, MenuCategory> $categoryModels */
        $categoryModels = [];

        foreach ($categories as $categoryData) {
            $categoryModels[$categoryData['slug']] = MenuCategory::updateOrCreate(
                ['slug' => $categoryData['slug']],
                [
                    'name' => $categoryData['name'],
                    'sort_order' => $categoryData['sort_order'],
                    'is_active' => true,
                ],
            );
        }

        /** @var array<int, array{category: string, name: string, description: string, price: int, station: Station}> $menus */
        $menus = [
            [
                'category' => 'makanan',
                'name' => 'Nasi Goreng Spesial',
                'description' => 'Nasi goreng dengan telur, ayam, dan kerupuk.',
                'price' => 35_000,
                'station' => Station::Kitchen,
            ],
            [
                'category' => 'makanan',
                'name' => 'Mie Goreng Jawa',
                'description' => 'Mie goreng bumbu Jawa dengan sayuran segar.',
                'price' => 30_000,
                'station' => Station::Kitchen,
            ],
            [
                'category' => 'makanan',
                'name' => 'Ayam Bakar Madu',
                'description' => 'Ayam bakar dengan saus madu dan sambal.',
                'price' => 45_000,
                'station' => Station::Kitchen,
            ],
            [
                'category' => 'makanan',
                'name' => 'Sate Ayam',
                'description' => 'Sepuluh tusuk sate ayam dengan bumbu kacang.',
                'price' => 40_000,
                'station' => Station::Kitchen,
            ],
            [
                'category' => 'camilan',
                'name' => 'Kentang Goreng',
                'description' => 'Kentang goreng renyah dengan saus.',
                'price' => 20_000,
                'station' => Station::Kitchen,
            ],
            [
                'category' => 'camilan',
                'name' => 'Pisang Goreng',
                'description' => 'Pisang goreng hangat dengan topping keju.',
                'price' => 18_000,
                'station' => Station::Kitchen,
            ],
            [
                'category' => 'minuman',
                'name' => 'Es Teh Manis',
                'description' => 'Teh manis dingin.',
                'price' => 8_000,
                'station' => Station::Bar,
            ],
            [
                'category' => 'minuman',
                'name' => 'Es Jeruk',
                'description' => 'Perasan jeruk segar dengan es.',
                'price' => 12_000,
                'station' => Station::Bar,
            ],
            [
                'category' => 'minuman',
                'name' => 'Kopi Susu Gula Aren',
                'description' => 'Espresso dengan susu dan gula aren.',
                'price' => 22_000,
                'station' => Station::Bar,
            ],
            [
                'category' => 'minuman',
                'name' => 'Jus Alpukat',
                'description' => 'Jus alpukat segar dengan susu kental manis.',
                'price' => 25_000,
                'station' => Station::Bar,
            ],
            [
                'category' => 'minuman',
                'name' => 'Air Mineral',
                'description' => 'Air mineral botol dingin.',
                'price' => 5_000,
                'station' => Station::Bar,
            ],
            [
                'category' => 'minuman',
                'name' => 'Lemon Tea',
                'description' => 'Teh lemon dingin.',
                'price' => 15_000,
                'station' => Station::Bar,
            ],
        ];

        foreach ($menus as $menuData) {
            Menu::updateOrCreate(
                [
                    'menu_category_id' => $categoryModels[$menuData['category']]->getKey(),
                    'name' => $menuData['name'],
                ],
                [
                    'description' => $menuData['description'],
                    'price' => $menuData['price'],
                    'station' => $menuData['station'],
                    'is_available' => true,
                ],
            );
        }
    }
}
