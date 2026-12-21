<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->timestamp('status_changed_at')->nullable()->after('status')->index();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('status_changed_at')->nullable()->after('status')->index();
        });

        // Backfill existing records so SLA timers have a sensible initial value.
        DB::table('dining_tables')
            ->whereNull('status_changed_at')
            ->update(['status_changed_at' => DB::raw('updated_at')]);

        DB::table('orders')
            ->whereNull('status_changed_at')
            ->update(['status_changed_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropIndex(['status_changed_at']);
            $table->dropColumn('status_changed_at');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status_changed_at']);
            $table->dropColumn('status_changed_at');
        });
    }
};
