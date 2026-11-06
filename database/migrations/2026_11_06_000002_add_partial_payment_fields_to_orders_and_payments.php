<?php

use App\Enums\PaymentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lacak nominal yang sudah dibayar dan hubungkan payment ke split bill ([11.8]).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('paid_amount')->default(0)->after('total_amount');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('bill_split_id')->nullable()->after('order_id')
                ->constrained()->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->after('method')
                ->constrained('users')->nullOnDelete();
            $table->string('reference', 100)->nullable()->after('currency');
            $table->string('notes', 500)->nullable()->after('reference');
        });

        $paidByOrder = DB::table('payments')
            ->select('order_id', DB::raw('SUM(amount) as paid_amount'))
            ->where('status', PaymentStatus::Paid->value)
            ->groupBy('order_id')
            ->pluck('paid_amount', 'order_id');

        foreach ($paidByOrder as $orderId => $paidAmount) {
            DB::table('orders')
                ->where('id', (int) $orderId)
                ->update(['paid_amount' => (int) $paidAmount]);
        }
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['bill_split_id']);
            $table->dropForeign(['recorded_by']);
            $table->dropColumn(['bill_split_id', 'recorded_by', 'reference', 'notes']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('paid_amount');
        });
    }
};
