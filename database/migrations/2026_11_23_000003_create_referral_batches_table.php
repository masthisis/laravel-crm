<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row per bulk ارجاع run (who, how, how many, split per agent). */
    public function up(): void
    {
        Schema::create('referral_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('strategy', 20); // single | distribute
            $table->unsignedInteger('total');
            $table->json('per_agent'); // {"name (code)": count}
            $table->string('source_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_batches');
    }
};
