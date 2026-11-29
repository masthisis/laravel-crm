<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A reminder carries an optional note and can be marked done (it then leaves «یاداوری های روزانه»). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('reminder_note', 255)->nullable();
            $table->timestamp('reminder_done_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['reminder_note', 'reminder_done_at']);
        });
    }
};
