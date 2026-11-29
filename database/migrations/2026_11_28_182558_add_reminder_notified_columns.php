<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the due-reminder notification went out, so it is sent once per reminder time. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('reminder_notified_at')->nullable();
        });
        Schema::table('crm_referrals', function (Blueprint $table) {
            $table->timestamp('follow_up_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('reminder_notified_at'));
        Schema::table('crm_referrals', fn (Blueprint $table) => $table->dropColumn('follow_up_notified_at'));
    }
};
