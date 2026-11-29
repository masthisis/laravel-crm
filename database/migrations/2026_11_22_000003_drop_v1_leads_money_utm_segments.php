<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One lead system (lead_contacts / lead_entries / lead_assignments /
 * crm_referrals) and one money system (crm_invoices + commission
 * earnings/payouts) remain. This drops the replaced v1 lead and money
 * tables, the UTM and segment tables (marketing's job now), the local
 * product catalog (products are read from the legacy DB) and the unused
 * impersonation tokens (the PWA owns them).
 *
 * DESTRUCTIVE and not reversible: back up before running it on a DB
 * that holds data.
 */
return new class extends Migration
{
    /** Children before parents. */
    private const TABLES = [
        'commissions', 'commission_rules', 'subscriptions', 'orders', 'lead_activities', 'leads', 'products',
        'assignment_batches', 'utm_records', 'utm_links', 'source_attributions', 'lead_segment_caches',
        'customer_impersonation_tokens',
    ];

    public function up(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        // Live sources (UTM, organic, unpaid invoices, segments) no longer
        // exist. Rows stay for the referrals that point at them, switched off.
        DB::table('lead_sources')->whereIn('driver', ['utm', 'organic', 'invoices', 'segment', 'all'])->update(['is_active' => false]);
    }

    public function down(): void
    {
        // Not reversible: restore from a backup.
    }
};
