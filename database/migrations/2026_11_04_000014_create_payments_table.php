<?php

use App\Enums\PaymentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('provider_order_id', 64);
            $table->string('provider_transaction_id', 64)->nullable();
            $table->string('method', 32)->default('qris');
            $table->string('status', 32)->default(PaymentStatus::Pending->value);
            $table->unsignedInteger('amount');
            $table->string('currency', 3)->default('IDR');
            $table->text('qr_string')->nullable();
            $table->text('qr_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_reason')->nullable();
            $table->json('gateway_response')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_order_id']);
            $table->unique(['provider', 'provider_transaction_id']);
            $table->index(['order_id', 'status']);
            $table->index(['order_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
