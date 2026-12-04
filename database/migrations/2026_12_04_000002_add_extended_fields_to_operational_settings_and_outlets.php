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
        Schema::table('operational_settings', function (Blueprint $table) {
            $table->string('receipt_contact')->nullable()->after('pay_at_end');
            $table->string('receipt_header')->nullable()->after('receipt_contact');
            $table->string('receipt_footer')->nullable()->after('receipt_header');
            $table->boolean('auto_open_session_on_qr')->default(false)->after('receipt_footer');
            $table->boolean('require_opening_cash')->default(true)->after('auto_open_session_on_qr');
            $table->boolean('blind_cash_count')->default(true)->after('require_opening_cash');
            $table->unsignedBigInteger('default_opening_cash')->default(500000)->after('blind_cash_count');
            $table->unsignedBigInteger('cash_tolerance_amount')->default(10000)->after('default_opening_cash');
            $table->unsignedSmallInteger('auto_lock_minutes')->default(10)->after('cash_tolerance_amount');
            $table->json('printer_routing')->nullable()->after('auto_lock_minutes');
        });

        Schema::table('outlets', function (Blueprint $table) {
            $table->string('operating_hours')->nullable()->after('phone');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('operational_settings', function (Blueprint $table) {
            $table->dropColumn([
                'receipt_contact',
                'receipt_header',
                'receipt_footer',
                'auto_open_session_on_qr',
                'require_opening_cash',
                'blind_cash_count',
                'default_opening_cash',
                'cash_tolerance_amount',
                'auto_lock_minutes',
                'printer_routing',
            ]);
        });

        Schema::table('outlets', function (Blueprint $table) {
            $table->dropColumn('operating_hours');
        });
    }
};
