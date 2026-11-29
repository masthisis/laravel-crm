<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The create migration's ->primaryKey() was a no-op: give the table its one-row-per-referral key. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_referral_contexts', fn (Blueprint $table) => $table->unique('crm_referral_id'));
    }

    public function down(): void
    {
        Schema::table('lead_referral_contexts', fn (Blueprint $table) => $table->dropUnique(['crm_referral_id']));
    }
};
