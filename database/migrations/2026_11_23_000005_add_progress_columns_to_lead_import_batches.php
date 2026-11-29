<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Chunked file import: the batch keeps its own resume point (row_offset) and work file. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_import_batches', function (Blueprint $table) {
            $table->string('status', 16)->default('done')->after('format'); // running | done (old rows are done)
            $table->unsignedInteger('row_offset')->default(0)->after('status');
            $table->string('stored_path')->nullable()->after('row_offset');
            $table->json('mapping')->nullable()->after('stored_path');
            $table->json('extra')->nullable()->after('mapping');
            $table->text('last_error')->nullable()->after('errors');
        });
    }

    public function down(): void
    {
        Schema::table('lead_import_batches', function (Blueprint $table) {
            $table->dropColumn(['status', 'row_offset', 'stored_path', 'mapping', 'extra', 'last_error']);
        });
    }
};
