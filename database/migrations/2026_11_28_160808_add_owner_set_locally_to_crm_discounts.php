<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The code owner (agent) is managed in the CRM; once set here, the legacy sync no longer overwrites it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_discounts', function (Blueprint $table) {
            $table->boolean('owner_set_locally')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('crm_discounts', function (Blueprint $table) {
            $table->dropColumn('owner_set_locally');
        });
    }
};
