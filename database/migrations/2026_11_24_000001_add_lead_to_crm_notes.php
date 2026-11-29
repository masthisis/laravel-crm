<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A note belongs to a lead: lead_contact_id is the stable identity (one row per phone), crm_referral_id is only
 * the provenance of the card it was written from. Existing notes are matched to a lead; orphans stay null.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('crm_notes', 'lead_contact_id')) {
            Schema::table('crm_notes', function (Blueprint $table) {
                $table->unsignedBigInteger('lead_contact_id')->nullable();
                $table->unsignedBigInteger('crm_referral_id')->nullable();
                $table->index(['lead_contact_id', 'created_at']);
            });
        }

        // Idempotent: only notes still without a lead; the contact linked to the customer wins, then the one with the customer's phone; ties → lowest id.
        DB::table('crm_notes')->whereNull('lead_contact_id')->where('customer_id', '>', 0)->distinct()->pluck('customer_id')->chunk(500)->each(function ($ids) {
            $ids = $ids->all();
            $byCustomer = DB::table('lead_contacts')->whereIn('customer_id', $ids)->selectRaw('customer_id, min(id) as id')->groupBy('customer_id')->pluck('id', 'customer_id');
            $phones = DB::table('customers')->whereIn('id', $ids)->pluck('phone', 'id');
            $byPhone = DB::table('lead_contacts')->whereIn('phone', $phones->filter()->unique()->all())->selectRaw('phone, min(id) as id')->groupBy('phone')->pluck('id', 'phone');

            foreach ($ids as $customerId) {
                $lead = $byCustomer[$customerId] ?? (($phone = $phones[$customerId] ?? null) ? ($byPhone[$phone] ?? null) : null);
                if ($lead !== null) {
                    DB::table('crm_notes')->where('customer_id', $customerId)->whereNull('lead_contact_id')->update(['lead_contact_id' => $lead]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('crm_notes', function (Blueprint $table) {
            $table->dropIndex(['lead_contact_id', 'created_at']);
            $table->dropColumn(['lead_contact_id', 'crm_referral_id']);
        });
    }
};
