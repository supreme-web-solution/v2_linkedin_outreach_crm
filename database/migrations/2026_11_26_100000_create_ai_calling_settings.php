<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Platform-wide AI Calling settings managed by admins in the UI (env values are only the defaults).
        Schema::create('ai_calling_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80)->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        Schema::table('voice_settings', function (Blueprint $table) {
            $table->boolean('unlimited')->nullable()->after('recording_enabled'); // null = follow the platform setting
            $table->unsignedSmallInteger('max_numbers')->nullable()->after('unlimited'); // null = platform default
        });

        Schema::table('voice_phone_numbers', function (Blueprint $table) {
            $table->timestamp('fee_charged_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('voice_phone_numbers', fn (Blueprint $t) => $t->dropColumn('fee_charged_at'));
        Schema::table('voice_settings', fn (Blueprint $t) => $t->dropColumn(['unlimited', 'max_numbers']));
        Schema::dropIfExists('ai_calling_settings');
    }
};
