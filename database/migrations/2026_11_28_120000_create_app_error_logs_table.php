<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_error_logs', function (Blueprint $table) {
            $table->id();
            // The outside service that failed, or "App" for an error raised here.
            $table->string('source', 64)->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('organization_id')->nullable()->index();
            $table->string('activity', 191);
            $table->string('page', 255)->nullable();
            $table->string('channel', 32)->nullable()->index();
            $table->string('account_id', 191)->nullable();
            $table->unsignedSmallInteger('status')->nullable();
            $table->string('error_type', 120)->nullable();
            $table->string('title', 255);
            $table->text('detail')->nullable();
            $table->string('endpoint', 255)->nullable();
            $table->string('reference', 64)->nullable();
            // Identical errors close together are counted on one row.
            $table->char('fingerprint', 40)->index();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('last_seen_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_error_logs');
    }
};
