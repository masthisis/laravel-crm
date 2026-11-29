<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Old CRM operators log in with their old username and password, so a user
 * may have a username instead of an email; legacy_operator_id links the
 * imported user to rayan_crmoperator.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 64)->nullable()->unique()->after('email');
            $table->unsignedBigInteger('legacy_operator_id')->nullable()->unique()->after('exten');
            $table->string('email')->nullable()->change(); // still unique
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropUnique(['legacy_operator_id']);
            $table->dropColumn(['username', 'legacy_operator_id']);
        });
    }
};
