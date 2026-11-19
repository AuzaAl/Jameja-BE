<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('status', 16)->default('new')->after('station')->index();
        });

        DB::statement(
            "UPDATE order_items
             SET status = CASE (
                 SELECT orders.status FROM orders WHERE orders.id = order_items.order_id
             )
                 WHEN 'preparing' THEN 'preparing'
                 WHEN 'ready' THEN 'ready'
                 WHEN 'served' THEN 'served'
                 WHEN 'paid' THEN 'served'
                 ELSE 'new'
             END"
        );
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn('status');
        });
    }
};
