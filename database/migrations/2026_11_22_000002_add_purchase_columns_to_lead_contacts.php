<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each lead bought, synced from the legacy orders (LegacyLeadPurchaseSync),
 * so lead lists and conversion read local columns instead of the legacy DB per row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_contacts', function (Blueprint $table) {
            $table->unsignedInteger('paid_orders_count')->default(0);
            $table->timestamp('first_purchase_at')->nullable();
            $table->timestamp('last_purchase_at')->nullable()->index();
            $table->json('last_purchase_items')->nullable();
            // First paid order on or after the current owner's assignment: the conversion.
            $table->timestamp('purchased_after_assignment_at')->nullable();
            $table->timestamp('purchases_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lead_contacts', function (Blueprint $table) {
            $table->dropIndex(['last_purchase_at']);
            $table->dropColumn(['paid_orders_count', 'first_purchase_at', 'last_purchase_at', 'last_purchase_items', 'purchased_after_assignment_at', 'purchases_synced_at']);
        });
    }
};
