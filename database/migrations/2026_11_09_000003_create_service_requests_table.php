<?php

use App\Enums\ServiceRequestStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_table_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 32)->index();
            $table->string('status', 32)->default(ServiceRequestStatus::Pending->value)->index();
            $table->text('notes')->nullable();
            $table->unsignedSmallInteger('request_count')->default(1);
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();

            $table->index(['outlet_id', 'type', 'status']);
            $table->index(['dining_table_id', 'status']);
        });

        // Satu permintaan pelayan/bill yang masih pending per meja dan tipe.
        DB::statement(
            "CREATE UNIQUE INDEX service_requests_one_pending_per_table_type
             ON service_requests (dining_table_id, type)
             WHERE status = 'pending'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('service_requests');
    }
};
