<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Call history reads one workspace's calls newest first, a page at a time. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voice_call_sessions', function (Blueprint $table) {
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('voice_call_sessions', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'created_at']);
        });
    }
};
