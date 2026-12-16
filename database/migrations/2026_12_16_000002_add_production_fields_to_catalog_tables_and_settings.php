<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_categories', function (Blueprint $table): void {
            $table->string('icon', 40)->nullable()->after('station');
        });

        Schema::table('menus', function (Blueprint $table): void {
            $table->string('sku', 40)->nullable()->after('name');
            $table->unsignedBigInteger('cost_price')->default(0)->after('price');
        });

        Schema::table('dining_tables', function (Blueprint $table): void {
            $table->unsignedInteger('qr_scans_today')->default(0)->after('qr_token');
            $table->date('qr_scans_date')->nullable()->after('qr_scans_today');
        });

        Schema::table('operational_settings', function (Blueprint $table): void {
            $table->json('payment_methods_config')->nullable()->after('printer_routing');
            $table->string('mdr_bearer', 64)->nullable()->after('payment_methods_config');
            $table->json('settlement_account')->nullable()->after('mdr_bearer');
            $table->json('notification_preferences')->nullable()->after('settlement_account');
            $table->string('wifi_info', 160)->nullable()->after('notification_preferences');
        });
    }

    public function down(): void
    {
        Schema::table('operational_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'payment_methods_config',
                'mdr_bearer',
                'settlement_account',
                'notification_preferences',
                'wifi_info',
            ]);
        });

        Schema::table('dining_tables', function (Blueprint $table): void {
            $table->dropColumn(['qr_scans_today', 'qr_scans_date']);
        });

        Schema::table('menus', function (Blueprint $table): void {
            $table->dropColumn(['sku', 'cost_price']);
        });

        Schema::table('menu_categories', function (Blueprint $table): void {
            $table->dropColumn('icon');
        });
    }
};
