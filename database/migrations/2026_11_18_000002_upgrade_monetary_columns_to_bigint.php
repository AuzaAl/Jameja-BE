<?php

use App\Enums\OrderStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_price')->change();
            $table->unsignedBigInteger('line_total')->change();
        });

        Schema::table('bill_split_items', function (Blueprint $table) {
            $table->unsignedBigInteger('amount')->change();
        });

        Schema::table('bill_splits', function (Blueprint $table) {
            $table->unsignedBigInteger('amount')->change();
            $table->unsignedBigInteger('paid_amount')->default(0)->change();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('amount')->change();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('subtotal')->default(0)->change();
            $table->unsignedBigInteger('discount_amount')->default(0)->change();
            $table->unsignedBigInteger('service_charge_amount')->default(0)->change();
            $table->unsignedBigInteger('tax_amount')->default(0)->change();
            $table->bigInteger('rounding_amount')->default(0)->change();
            $table->unsignedBigInteger('total_amount')->default(0)->change();
            $table->unsignedBigInteger('paid_amount')->default(0)->change();
        });

        $this->restoreActiveIndexes();
    }

    public function down(): void
    {
        $this->restoreActiveIndexes();

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('subtotal')->default(0)->change();
            $table->unsignedInteger('discount_amount')->default(0)->change();
            $table->unsignedInteger('service_charge_amount')->default(0)->change();
            $table->unsignedInteger('tax_amount')->default(0)->change();
            $table->integer('rounding_amount')->default(0)->change();
            $table->unsignedInteger('total_amount')->default(0)->change();
            $table->unsignedInteger('paid_amount')->default(0)->change();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('amount')->change();
        });

        Schema::table('bill_splits', function (Blueprint $table) {
            $table->unsignedInteger('amount')->change();
            $table->unsignedInteger('paid_amount')->default(0)->change();
        });

        Schema::table('bill_split_items', function (Blueprint $table) {
            $table->unsignedInteger('amount')->change();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('unit_price')->change();
            $table->unsignedInteger('line_total')->change();
        });

        $this->restoreActiveIndexes();
    }

    /**
     * SQLite rebuilds the orders table when column types change, which can drop
     * partial unique indexes. Restore both invariants after the rebuild.
     */
    private function restoreActiveIndexes(): void
    {
        $activeList = implode("','", OrderStatus::activeValues());

        DB::statement('DROP INDEX IF EXISTS orders_one_active_per_table');
        DB::statement(
            "CREATE UNIQUE INDEX orders_one_active_per_table
             ON orders (dining_table_id)
             WHERE status IN ('{$activeList}')"
        );

        DB::statement('DROP INDEX IF EXISTS orders_one_active_per_group');
        DB::statement(
            "CREATE UNIQUE INDEX orders_one_active_per_group
             ON orders (table_group_id)
             WHERE status IN ('{$activeList}') AND table_group_id IS NOT NULL"
        );

        DB::statement('CREATE INDEX IF NOT EXISTS orders_table_group_id_index ON orders (table_group_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS dining_tables_table_group_id_index ON dining_tables (table_group_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS payments_bill_split_id_index ON payments (bill_split_id)');
    }
};
