<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('service_charge_percent', 5, 2)->default(0)->after('discount_amount');
            $table->unsignedInteger('service_charge_amount')->default(0)->after('service_charge_percent');
            $table->decimal('tax_percent', 5, 2)->default(0)->after('service_charge_amount');
            $table->unsignedInteger('tax_amount')->default(0)->after('tax_percent');
            $table->unsignedInteger('rounding_increment')->default(0)->after('tax_amount');
            $table->integer('rounding_amount')->default(0)->after('rounding_increment');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'service_charge_percent',
                'service_charge_amount',
                'tax_percent',
                'tax_amount',
                'rounding_increment',
                'rounding_amount',
            ]);
        });
    }
};
