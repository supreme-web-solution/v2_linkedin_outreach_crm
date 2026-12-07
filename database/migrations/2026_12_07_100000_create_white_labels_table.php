<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('white_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->unique()->constrained('users')->cascadeOnDelete();

            $table->string('brand_name', 60);
            $table->string('primary_color', 7)->nullable();
            $table->string('appearance', 10)->default('system');
            $table->string('logo_path')->nullable();
            $table->string('favicon_path')->nullable();
            $table->string('support_email', 191)->nullable();
            $table->boolean('hide_powered_by')->default(false);
            $table->string('login_heading', 80)->nullable();
            $table->string('login_text', 200)->nullable();

            // The domain being set up. Several accounts may name the same one until one proves it owns it.
            $table->string('domain', 191)->nullable();
            // Set only after the ownership record was found; unique so a domain has one owner.
            $table->string('verified_domain', 191)->nullable()->unique();
            $table->string('verification_token', 64)->nullable();
            $table->timestamp('domain_verified_at')->nullable();
            $table->timestamp('domain_checked_at')->nullable();
            $table->string('domain_message')->nullable();

            $table->string('cloudflare_hostname_id', 64)->nullable();
            $table->string('cloudflare_status', 40)->nullable();
            $table->string('cloudflare_ssl_status', 40)->nullable();
            $table->string('cloudflare_txt_name')->nullable();
            $table->string('cloudflare_txt_value')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('white_labels');
    }
};
