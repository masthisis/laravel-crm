<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reference data that used to be hard-coded: names of legacy codes (order
 * statuses, gateways, ticket statuses, plans, risk levels…), code sets that
 * carry a rule (statuses that count as a purchase…), product groups, and
 * lead types with their commission rate. Filled by ReferenceDataSeeder,
 * edited in the panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_code_lists', function (Blueprint $table) {
            $table->id();
            $table->string('list', 64);
            $table->string('code', 64);
            $table->string('label')->nullable();
            $table->string('alias')->nullable(); // another spelling of the code in older legacy rows
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['list', 'code']);
        });

        Schema::create('crm_lead_types', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name');
            // Used when a sale has no source rate (09 §1); empty = the default percent.
            $table->decimal('commission_percent', 5, 2)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_lead_types');
        Schema::dropIfExists('crm_code_lists');
    }
};
