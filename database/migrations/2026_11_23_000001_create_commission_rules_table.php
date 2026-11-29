<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('rate', 5, 2);
            // null = any source
            $table->foreignId('original_source_id')->nullable()->constrained('lead_sources')->nullOnDelete();
            $table->foreignId('reengaged_source_id')->nullable()->constrained('lead_sources')->nullOnDelete();
            $table->foreignId('sold_source_id')->nullable()->constrained('lead_sources')->nullOnDelete();
            $table->integer('priority')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_rules');
    }
};
