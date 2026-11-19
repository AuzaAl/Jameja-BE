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
        $activeList = implode("','", OrderStatus::activeValues());

        DB::statement(
            "CREATE UNIQUE INDEX IF NOT EXISTS orders_one_active_per_group
             ON orders (table_group_id)
             WHERE status IN ('{$activeList}') AND table_group_id IS NOT NULL"
        );

        Schema::table('orders', function (Blueprint $table) {
            $table->index('table_group_id', 'orders_table_group_id_index');
        });

        Schema::table('dining_tables', function (Blueprint $table) {
            $table->index('table_group_id', 'dining_tables_table_group_id_index');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->index('bill_split_id', 'payments_bill_split_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_bill_split_id_index');
        });

        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropIndex('dining_tables_table_group_id_index');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_table_group_id_index');
        });

        DB::statement('DROP INDEX IF EXISTS orders_one_active_per_group');
    }
};
