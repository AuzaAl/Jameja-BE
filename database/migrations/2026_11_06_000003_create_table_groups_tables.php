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
        Schema::create('table_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('status', 32)->default('active')->index();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['outlet_id', 'status']);
        });

        Schema::table('dining_tables', function (Blueprint $table) {
            $table->foreignId('table_group_id')
                ->nullable()
                ->after('area_id')
                ->constrained('table_groups')
                ->nullOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('table_group_id')
                ->nullable()
                ->after('dining_table_id')
                ->constrained('table_groups')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['table_group_id']);
            $table->dropColumn('table_group_id');
        });

        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropForeign(['table_group_id']);
            $table->dropColumn('table_group_id');
        });

        Schema::dropIfExists('table_groups');
    }
};
