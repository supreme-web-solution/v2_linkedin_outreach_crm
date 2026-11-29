<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Off for everyone, including existing accounts, until they turn it on.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('ai_call_emails')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ai_call_emails');
        });
    }
};
