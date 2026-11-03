<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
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
        Schema::create('orders', function (Blueprint $table) {
            $table->id();

            // Konteks outlet & meja
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_table_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();

            // Identitas pesanan
            $table->string('code', 64)->unique();                        // ORD-20261103-0001
            $table->string('status', 32)->default(OrderStatus::Pending->value)->index();
            $table->string('payment_status', 32)->default(PaymentStatus::Unpaid->value)->index();

            // Keuangan (dalam rupiah, integer agar tidak ada floating-point error)
            $table->unsignedInteger('subtotal')->default(0);
            $table->unsignedInteger('discount_amount')->default(0);
            $table->unsignedInteger('total_amount')->default(0);

            $table->text('notes')->nullable();
            $table->timestamps();

            // Index untuk query umum
            $table->index(['outlet_id', 'status']);
            $table->index(['dining_table_id', 'status']);
        });

        // ─── [04.7] Satu sesi aktif per meja ────────────────────────────────
        // Partial unique index: dining_table_id harus unik selama status
        // masih dalam kondisi aktif (pending/preparing/ready/served).
        // Setelah paid/cancelled, meja boleh dibuka kembali.
        //
        // Sintaks partial index didukung SQLite ≥ 3.8 (testing) dan PostgreSQL.
        $activeList = implode("','", OrderStatus::activeValues());

        DB::statement(
            "CREATE UNIQUE INDEX orders_one_active_per_table
             ON orders (dining_table_id)
             WHERE status IN ('{$activeList}')"
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
