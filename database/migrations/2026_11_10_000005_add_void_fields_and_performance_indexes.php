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
        Schema::table('order_items', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable()->after('notes');
            $table->foreignId('voided_by')->nullable()->after('voided_at')->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable()->after('voided_by');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->index('paid_at', 'payments_paid_at_index');
            $table->index('refunded_at', 'payments_refunded_at_index');
        });

        Schema::table('activity_log', function (Blueprint $table) {
            $table->index(['log_name', 'id'], 'activity_log_log_name_id_index');
        });

        Schema::table('service_requests', function (Blueprint $table) {
            $table->index(['outlet_id', 'id'], 'service_requests_outlet_id_id_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('service_requests', function (Blueprint $table) {
            $table->dropIndex('service_requests_outlet_id_id_index');
        });

        Schema::table('activity_log', function (Blueprint $table) {
            $table->dropIndex('activity_log_log_name_id_index');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_refunded_at_index');
            $table->dropIndex('payments_paid_at_index');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['voided_at', 'void_reason']);
        });
    }
};
