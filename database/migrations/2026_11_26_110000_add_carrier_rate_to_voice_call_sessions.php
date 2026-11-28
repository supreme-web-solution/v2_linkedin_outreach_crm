<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voice_call_sessions', function (Blueprint $table) {
            // Carrier price quoted for this destination when the call was placed.
            $table->decimal('carrier_cents_per_minute', 10, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('voice_call_sessions', function (Blueprint $table) {
            $table->dropColumn('carrier_cents_per_minute');
        });
    }
};
