<?php

use App\Enums\ShiftStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('status', 16)->default(ShiftStatus::Open->value)->index();

            $table->unsignedBigInteger('opening_cash')->default(0);
            $table->unsignedBigInteger('expected_cash')->nullable();
            $table->unsignedBigInteger('counted_cash')->nullable();
            $table->bigInteger('cash_difference')->nullable();

            $table->unsignedBigInteger('total_sales')->default(0);
            $table->unsignedBigInteger('cash_sales')->default(0);
            $table->unsignedBigInteger('non_cash_sales')->default(0);
            $table->unsignedBigInteger('total_refunds')->default(0);
            $table->unsignedBigInteger('cash_refunds')->default(0);
            $table->unsignedInteger('total_orders')->default(0);

            $table->json('cash_breakdown')->nullable();
            $table->text('opening_notes')->nullable();
            $table->text('closing_notes')->nullable();

            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['outlet_id', 'opened_at']);
            $table->index(['outlet_id', 'status']);
        });

        DB::statement(
            "CREATE UNIQUE INDEX shifts_one_open_per_outlet
             ON shifts (outlet_id)
             WHERE status = '".ShiftStatus::Open->value."'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('shifts');
    }
};
