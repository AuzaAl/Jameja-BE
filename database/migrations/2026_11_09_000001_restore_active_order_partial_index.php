<?php

use App\Enums\OrderStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * SQLite rebuilds the orders table when a nullable foreign key is added,
     * which strips the WHERE clause from the partial unique index. Restore it
     * so a table may have historical orders while keeping at most one active
     * session ([04.7], [11.10]).
     */
    public function up(): void
    {
        $this->ensureActiveOrderIndex();
    }

    public function down(): void
    {
        $this->ensureActiveOrderIndex();
    }

    private function ensureActiveOrderIndex(): void
    {
        $activeList = implode("','", OrderStatus::activeValues());

        DB::statement('DROP INDEX IF EXISTS orders_one_active_per_table');

        DB::statement(
            "CREATE UNIQUE INDEX orders_one_active_per_table
             ON orders (dining_table_id)
             WHERE status IN ('{$activeList}')"
        );
    }
};
