<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A shared number belongs to the platform, not to one workspace, so it has no organization.
        Schema::table('voice_phone_numbers', function (Blueprint $table) {
            $table->boolean('shared')->default(false)->after('status');
            $table->foreignId('organization_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        \Illuminate\Support\Facades\DB::table('voice_phone_numbers')->where('shared', true)->delete();

        Schema::table('voice_phone_numbers', function (Blueprint $table) {
            $table->dropColumn('shared');
            $table->foreignId('organization_id')->nullable(false)->change();
        });
    }
};
