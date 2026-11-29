<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Legacy origin of a call-queue row, so the poller can copy it once and re-link its operator later. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_oncalls', function (Blueprint $table) {
            $table->unsignedBigInteger('legacy_id')->nullable()->unique()->after('id');
            $table->unsignedBigInteger('legacy_operator_id')->nullable()->index()->after('operator_id');
        });
    }

    public function down(): void
    {
        Schema::table('crm_oncalls', function (Blueprint $table) {
            $table->dropColumn(['legacy_id', 'legacy_operator_id']);
        });
    }
};
