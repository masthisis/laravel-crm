<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Admin-approved SMS templates: agents pick one, they never type text. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_templates', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->unsignedInteger('provider_template_id');
            $table->text('body_preview'); // approved text with {placeholders}: preview and part count only
            $table->json('parameters'); // [{name: provider parameter, placeholder: key}] in provider order
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_templates');
    }
};
