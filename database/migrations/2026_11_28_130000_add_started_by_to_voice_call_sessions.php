<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set for test calls, which have no campaign to name an owner.
        Schema::table('voice_call_sessions', function (Blueprint $table) {
            $table->foreignId('started_by_user_id')->nullable()->after('agent_version')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('voice_call_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('started_by_user_id');
        });
    }
};
