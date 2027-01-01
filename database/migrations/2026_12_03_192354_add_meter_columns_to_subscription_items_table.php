<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier v16 writes `meter_id` and `meter_event_name` on subscription items
 * (metered billing moved to Stripe Billing Meters). Mirrors the two migrations
 * shipped in vendor/laravel/cashier/database/migrations (2025_06_06_*).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_items', function (Blueprint $table): void {
            $table->string('meter_id')->nullable()->after('stripe_price');
            $table->string('meter_event_name')->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_items', function (Blueprint $table): void {
            $table->dropColumn(['meter_id', 'meter_event_name']);
        });
    }
};
