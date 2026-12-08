<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_employee_settings', function (Blueprint $table) {
            // The account's own consent for the AI to phone leads without asking first.
            $table->boolean('auto_call')->default(false);
            $table->unsignedBigInteger('auto_call_campaign_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_employee_settings', function (Blueprint $table) {
            $table->dropColumn(['auto_call', 'auto_call_campaign_id']);
        });
    }
};
