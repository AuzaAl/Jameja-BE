<?php

use App\Enums\Station;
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
        Schema::table('menu_categories', function (Blueprint $table) {
            $table->string('station', 32)->default(Station::Kitchen->value)->after('slug')->index();
        });

        DB::table('menu_categories')
            ->where('slug', 'minuman')
            ->update(['station' => Station::Bar->value]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('menu_categories', function (Blueprint $table) {
            $table->dropIndex(['station']);
            $table->dropColumn('station');
        });
    }
};
