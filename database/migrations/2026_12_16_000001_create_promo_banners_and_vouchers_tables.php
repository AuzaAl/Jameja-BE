<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promo_banners', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('title', 140);
            $table->string('subtitle', 255)->nullable();
            $table->string('badge_text', 60)->nullable();
            $table->string('image_path', 255)->nullable();
            $table->foreignId('target_menu_id')->nullable()->constrained('menus')->nullOnDelete();
            $table->string('voucher_code', 32)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('vouchers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('code', 32)->unique();
            $table->string('name', 140);
            $table->string('description', 255)->nullable();
            $table->string('type', 16)->default('fixed'); // fixed | percent
            $table->unsignedBigInteger('value');
            $table->unsignedBigInteger('max_discount')->nullable();
            $table->unsignedBigInteger('min_order_amount')->default(0);
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['code', 'is_active']);
        });

        Schema::create('voucher_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('discount_amount');
            $table->timestamp('redeemed_at');
            $table->timestamps();

            $table->unique(['voucher_id', 'order_id']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            if (DB::getDriverName() === 'sqlite') {
                // Hindari table-rebuild SQLite agar partial unique index orders_one_active_per_table tetap utuh.
                $table->unsignedBigInteger('voucher_id')->nullable()->index();
                $table->string('voucher_code', 32)->nullable();
            } else {
                $table->foreignId('voucher_id')->nullable()->after('discount_amount')->constrained()->nullOnDelete();
                $table->string('voucher_code', 32)->nullable()->after('voucher_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (DB::getDriverName() === 'sqlite') {
                $table->dropColumn(['voucher_id', 'voucher_code']);
            } else {
                $table->dropConstrainedForeignId('voucher_id');
                $table->dropColumn('voucher_code');
            }
        });

        Schema::dropIfExists('voucher_redemptions');
        Schema::dropIfExists('vouchers');
        Schema::dropIfExists('promo_banners');
    }
};
