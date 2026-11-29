<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_sms_messages', function (Blueprint $table) {
            $table->unsignedInteger('template')->nullable()->change();
            $table->string('provider_reference', 100)->nullable()->change();
            $table->string('status', 16)->default('pending')->change();
            $table->unsignedBigInteger('lead_contact_id')->nullable()->index();
            $table->unsignedBigInteger('sms_template_id')->nullable()->index();
            $table->unsignedInteger('provider_template_id')->nullable();
            $table->json('variables')->nullable();
            $table->string('provider_status', 40)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->index(['operator_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('crm_sms_messages', function (Blueprint $table) {
            $table->dropIndex(['operator_id', 'created_at']);
            $table->dropColumn(['lead_contact_id', 'sms_template_id', 'provider_template_id', 'variables', 'provider_status', 'error', 'sent_at']);
        });
    }
};
