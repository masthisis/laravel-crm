<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent work board: where each referral sits, and the legacy row it was imported from.
 * stage: null = تماس گرفته نشده; otherwise a crm_oncall_categories id (عدم پاسخگویی, پاسخ داده شده, پیگیری مجدد).
 * خرید is derived from a paid invoice, عدم خرید from status = 2; neither is stored in stage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_referrals', function (Blueprint $table) {
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->unsignedSmallInteger('stage')->nullable()->index();
            $table->timestamp('stage_at')->nullable();
            $table->timestamp('follow_up_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('crm_referrals', function (Blueprint $table) {
            $table->dropUnique(['legacy_id']);
            $table->dropColumn(['legacy_id', 'stage', 'stage_at', 'follow_up_at']);
        });
    }
};
