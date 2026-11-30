<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_outreach_import_leads', function (Blueprint $table) {
            // Same meaning as on LinkedIn lists: when a phone lookup last ran, and how it went.
            $table->timestamp('phone_fetch_attempted_at')->nullable()->after('whatsapp_verify_status');
            $table->string('phone_fetch_status', 20)->nullable()->after('phone_fetch_attempted_at');
        });
    }

    public function down(): void
    {
        Schema::table('v2_outreach_import_leads', function (Blueprint $table) {
            $table->dropColumn(['phone_fetch_attempted_at', 'phone_fetch_status']);
        });
    }
};
