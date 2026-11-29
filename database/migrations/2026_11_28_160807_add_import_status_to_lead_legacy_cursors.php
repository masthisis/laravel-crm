<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Status of the one-time imports («ورود اولیه داده‌ها»), kept on `import:<step>` cursor rows. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_legacy_cursors', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable()->after('copied');
            $table->text('last_error')->nullable()->after('finished_at');
        });
    }

    public function down(): void
    {
        Schema::table('lead_legacy_cursors', function (Blueprint $table) {
            $table->dropColumn(['started_at', 'last_error']);
        });
    }
};
