<?php

namespace Database\Seeders;

use App\Models\Menu;
use App\Models\PromoBanner;
use App\Models\Voucher;
use Illuminate\Database\Seeder;

class PromoSeeder extends Seeder
{
    public function run(): void
    {
        $ayamBakar = Menu::query()->where('name', 'Ayam Bakar Madu')->first();
        $kopiSusu = Menu::query()->where('name', 'Kopi Susu Gula Aren')->first();

        Voucher::query()->updateOrCreate(
            ['code' => 'JAMEJA15'],
            [
                'outlet_id' => null,
                'name' => 'Potongan Dine-In Rp 15.000',
                'description' => 'Hemat Rp 15.000 untuk minimal pembelian Rp 50.000.',
                'type' => Voucher::TYPE_FIXED,
                'value' => 15_000,
                'max_discount' => null,
                'min_order_amount' => 50_000,
                'usage_limit' => 500,
                'is_active' => true,
            ],
        );

        Voucher::query()->updateOrCreate(
            ['code' => 'HEMAT10'],
            [
                'outlet_id' => null,
                'name' => 'Diskon 10% Semua Menu',
                'description' => 'Diskon 10% hingga Rp 25.000 untuk minimal pembelian Rp 40.000.',
                'type' => Voucher::TYPE_PERCENT,
                'value' => 10,
                'max_discount' => 25_000,
                'min_order_amount' => 40_000,
                'usage_limit' => 500,
                'is_active' => true,
            ],
        );

        PromoBanner::query()->updateOrCreate(
            ['title' => 'Ayam Bakar Madu Favorit'],
            [
                'outlet_id' => null,
                'subtitle' => 'Gunakan kode JAMEJA15 untuk potongan Rp 15.000 minimal Rp 50.000.',
                'badge_text' => 'Promo Meja',
                'image_path' => null,
                'target_menu_id' => $ayamBakar?->getKey(),
                'voucher_code' => 'JAMEJA15',
                'sort_order' => 1,
                'is_active' => true,
            ],
        );

        PromoBanner::query()->updateOrCreate(
            ['title' => 'Kopi Susu Gula Aren Segar'],
            [
                'outlet_id' => null,
                'subtitle' => 'Nikmati diskon 10% dengan kode HEMAT10 untuk seluruh pesanan.',
                'badge_text' => 'Rekomendasi Bar',
                'image_path' => null,
                'target_menu_id' => $kopiSusu?->getKey(),
                'voucher_code' => 'HEMAT10',
                'sort_order' => 2,
                'is_active' => true,
            ],
        );
    }
}
