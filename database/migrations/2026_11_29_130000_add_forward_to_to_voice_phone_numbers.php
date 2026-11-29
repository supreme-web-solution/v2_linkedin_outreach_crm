<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The phone that rings when someone calls the number back. Null: nobody answers.
        Schema::table('voice_phone_numbers', function (Blueprint $table) {
            $table->string('forward_to', 20)->nullable()->after('label');
        });
    }

    public function down(): void
    {
        Schema::table('voice_phone_numbers', function (Blueprint $table) {
            $table->dropColumn('forward_to');
        });
    }
};
