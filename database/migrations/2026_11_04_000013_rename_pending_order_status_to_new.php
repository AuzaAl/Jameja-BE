<?php

use App\Enums\OrderStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('orders')->where('status', 'pending')->update(['status' => OrderStatus::New->value]);

        Schema::table('orders', function (Blueprint $table) {
            $table->string('status', 32)->default(OrderStatus::New->value)->change();
        });

        $this->ensureActiveOrderIndex(OrderStatus::activeValues());
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('orders')->where('status', OrderStatus::New->value)->update(['status' => 'pending']);

        Schema::table('orders', function (Blueprint $table) {
            $table->string('status', 32)->default('pending')->change();
        });

        $this->ensureActiveOrderIndex(['pending', 'preparing', 'ready', 'served']);
    }

    /**
     * @param  array<int, string>  $activeValues
     */
    private function ensureActiveOrderIndex(array $activeValues): void
    {
        $activeList = implode("','", $activeValues);

        DB::statement('DROP INDEX IF EXISTS orders_one_active_per_table');

        DB::statement(
            "CREATE UNIQUE INDEX orders_one_active_per_table
             ON orders (dining_table_id)
             WHERE status IN ('{$activeList}')"
        );
    }
};
