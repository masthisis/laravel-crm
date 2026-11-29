<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commission_earnings', function (Blueprint $table) {
            $table->unsignedBigInteger('commission_rule_id')->nullable();
            $table->unsignedBigInteger('original_source_id')->nullable();
            $table->unsignedBigInteger('reengaged_source_id')->nullable();
            $table->unsignedBigInteger('sold_source_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('commission_earnings', function (Blueprint $table) {
            $table->dropColumn(['commission_rule_id', 'original_source_id', 'reengaged_source_id', 'sold_source_id']);
        });
    }
};
