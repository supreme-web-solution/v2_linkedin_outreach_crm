<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voice_settings', function (Blueprint $table) {
            // Most calls a workspace may make a day while shared numbers are on. Null = the platform value.
            $table->unsignedInteger('max_daily_calls')->nullable();
            // Where people who ring a shared number back are put through to.
            $table->string('callback_number', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('voice_settings', function (Blueprint $table) {
            $table->dropColumn(['max_daily_calls', 'callback_number']);
        });
    }
};
