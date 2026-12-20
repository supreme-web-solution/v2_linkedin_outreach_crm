<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_incidents', function (Blueprint $table) {
            $table->id();
            // The outside service, as admins know it: Unipile, FullEnrich, Zernio, Retell...
            $table->string('service', 64)->index();
            // out_of_credits, rate_limited, auth_failed or unreachable.
            $table->string('kind', 32);
            // open until the service works again or an admin closes it.
            $table->string('status', 16)->default('open')->index();
            $table->string('message', 255);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('endpoint', 255)->nullable();
            $table->string('reference', 64)->nullable();
            $table->string('account_id', 191)->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->index(['service', 'kind', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_incidents');
    }
};
