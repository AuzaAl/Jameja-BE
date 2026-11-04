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
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('opened_by')->nullable()->change();
            $table->string('opened_via', 16)->default('staff')->after('opened_by')->index();
            $table->foreignId('closed_by')->nullable()->after('opened_via')->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable()->after('closed_by')->index();
        });

        $this->ensureActiveOrderIndex();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['closed_by']);
            $table->dropIndex(['opened_via']);
            $table->dropIndex(['closed_at']);
            $table->dropColumn(['closed_by', 'closed_at', 'opened_via']);
            $table->foreignId('opened_by')->nullable(false)->change();
        });

        $this->ensureActiveOrderIndex();
    }

    /**
     * SQLite rebuilds the orders table when changing column nullability, which
     * drops the partial unique index created in the original orders migration.
     */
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
