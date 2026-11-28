<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('v2_organizations')->cascadeOnDelete();
            $table->foreignId('call_session_id')->nullable()->constrained('voice_call_sessions')->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('voice_contacts')->nullOnDelete();
            $table->foreignId('v2_call_id')->nullable()->constrained('v2_calls')->nullOnDelete();
            $table->string('prospect_name', 191)->nullable();
            $table->string('prospect_email', 191)->nullable();
            $table->timestamp('starts_at');
            // confirmed = the calendar returned an event; unconfirmed = booking saved but calendar did not confirm
            $table->string('status', 30)->default('confirmed');
            $table->string('meeting_url', 500)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'starts_at']);
        });

        Schema::table('voice_call_sessions', function (Blueprint $table) {
            $table->json('followups')->nullable()->after('analysis');
        });
    }

    public function down(): void
    {
        Schema::table('voice_call_sessions', function (Blueprint $table) {
            $table->dropColumn('followups');
        });
        Schema::dropIfExists('voice_appointments');
    }
};
