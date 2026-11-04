<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('refunded_at')->nullable()->after('paid_at');
            $table->string('refund_reason', 500)->nullable()->after('refunded_at');
            $table->string('provider_refund_id', 64)->nullable()->after('refund_reason');
            $table->json('refund_response')->nullable()->after('gateway_response');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn([
                'refunded_at',
                'refund_reason',
                'provider_refund_id',
                'refund_response',
            ]);
        });
    }
};
