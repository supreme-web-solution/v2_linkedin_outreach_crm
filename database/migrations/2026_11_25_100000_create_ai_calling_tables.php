<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained('v2_organizations')->cascadeOnDelete();
            $table->boolean('kill_switch')->default(false);
            $table->boolean('recording_enabled')->default(false);
            $table->json('allowed_countries')->nullable();
            $table->json('blocked_countries')->nullable();
            $table->timestamps();
        });

        Schema::create('voice_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained('v2_organizations')->cascadeOnDelete();
            $table->string('name', 191);
            $table->string('business_name', 191);
            $table->string('template', 50)->default('lead_qualifier');
            $table->text('objective')->nullable();
            $table->string('voice_id', 100)->nullable();
            $table->string('language', 20)->default('en-US');
            $table->string('personality', 50)->default('professional');
            $table->string('speaking_speed', 20)->default('normal');
            $table->text('opening_line')->nullable();
            $table->json('knowledge')->nullable();
            $table->json('qualification_questions')->nullable();
            $table->text('restrictions')->nullable();
            $table->string('transfer_number', 32)->nullable();
            $table->string('status', 30)->default('draft');
            $table->unsignedInteger('version')->default(0);
            $table->string('provider_llm_id', 191)->nullable();
            $table->string('provider_agent_id', 191)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
        });

        Schema::create('voice_agent_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('voice_agents')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->longText('prompt');
            $table->json('snapshot');
            $table->timestamps();

            $table->unique(['agent_id', 'version']);
        });

        Schema::create('voice_phone_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('v2_organizations')->cascadeOnDelete();
            $table->string('e164', 32);
            $table->string('label', 120)->nullable();
            $table->string('country', 2)->nullable();
            $table->string('zernio_number_id', 100)->nullable();
            $table->string('zernio_trunk_id', 100)->nullable();
            $table->string('status', 30)->default('pending');
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'e164']);
        });

        Schema::create('voice_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained('v2_organizations')->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('v2_leads')->nullOnDelete();
            $table->string('name', 191)->nullable();
            $table->string('phone_e164', 32);
            $table->string('company', 191)->nullable();
            $table->string('job_title', 191)->nullable();
            $table->string('country', 2)->nullable();
            $table->string('timezone', 64)->nullable();
            $table->string('source', 80)->nullable();
            $table->string('consent_status', 30)->default('unknown');
            $table->string('consent_source', 120)->nullable();
            $table->text('consent_evidence')->nullable();
            $table->timestamp('consent_at')->nullable();
            $table->boolean('do_not_call')->default(false);
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'phone_e164']);
        });

        Schema::create('voice_consent_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('voice_contacts')->cascadeOnDelete();
            $table->string('status', 30);
            $table->string('source', 120)->nullable();
            $table->string('purpose', 120)->nullable();
            $table->text('evidence')->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();
        });

        Schema::create('voice_suppressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('v2_organizations')->cascadeOnDelete();
            $table->string('phone_e164', 32);
            $table->string('reason', 60);
            $table->string('source', 60)->nullable();
            $table->unsignedBigInteger('call_session_id')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'phone_e164']);
        });

        Schema::create('voice_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained('v2_organizations')->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained('voice_agents')->cascadeOnDelete();
            $table->foreignId('phone_number_id')->nullable()->constrained('voice_phone_numbers')->nullOnDelete();
            $table->string('name', 191);
            $table->string('objective', 60)->default('lead_qualification');
            $table->string('status', 30)->default('draft');
            $table->string('timezone', 64)->default('UTC');
            $table->string('calling_hours_start', 5)->default('09:00');
            $table->string('calling_hours_end', 5)->default('17:00');
            $table->json('calling_days')->nullable();
            $table->unsignedSmallInteger('max_concurrent')->default(2);
            $table->unsignedInteger('daily_call_limit')->default(100);
            $table->unsignedSmallInteger('max_attempts')->default(2);
            $table->unsignedInteger('retry_interval_minutes')->default(240);
            $table->unsignedInteger('max_call_seconds')->default(600);
            $table->timestamp('starts_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
        });

        Schema::create('voice_campaign_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('voice_campaigns')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('voice_contacts')->cascadeOnDelete();
            $table->string('status', 30)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_outcome', 40)->nullable();
            $table->string('skip_reason', 80)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();

            $table->unique(['campaign_id', 'contact_id']);
            $table->index(['campaign_id', 'status', 'next_attempt_at']);
        });

        Schema::create('voice_call_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('v2_organizations')->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('voice_campaigns')->nullOnDelete();
            $table->foreignId('campaign_contact_id')->nullable()->constrained('voice_campaign_contacts')->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('voice_contacts')->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('voice_agents')->nullOnDelete();
            $table->unsignedInteger('agent_version')->nullable();
            $table->string('idempotency_key', 120)->unique();
            $table->string('provider', 30)->default('retell');
            $table->string('provider_call_id', 191)->nullable()->unique();
            $table->string('from_number', 32)->nullable();
            $table->string('to_number', 32);
            $table->string('status', 30)->default('queued');
            $table->string('outcome', 40)->nullable();
            $table->string('disconnection_reason', 80)->nullable();
            $table->unsignedSmallInteger('attempt_number')->default(1);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->longText('transcript')->nullable();
            $table->text('summary')->nullable();
            $table->unsignedSmallInteger('interest_score')->nullable();
            $table->json('analysis')->nullable();
            $table->text('recording_url')->nullable();
            $table->decimal('provider_cost_cents', 12, 2)->nullable();
            $table->decimal('credits_charged', 12, 2)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['campaign_id', 'created_at']);
        });

        Schema::create('voice_provider_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 30);
            $table->string('event_key', 191)->unique();
            $table->string('event_type', 60);
            $table->json('payload');
            $table->string('status', 20)->default('received');
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('voice_usage_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('v2_organizations')->cascadeOnDelete();
            $table->foreignId('call_session_id')->nullable()->constrained('voice_call_sessions')->nullOnDelete();
            $table->string('type', 30);
            $table->decimal('credits', 12, 2);
            $table->decimal('cost_cents', 12, 2)->default(0);
            $table->string('description', 191)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'type']);
            $table->unique(['call_session_id', 'type']);
        });
    }

    public function down(): void
    {
        foreach ([
            'voice_usage_ledger', 'voice_provider_events', 'voice_call_sessions', 'voice_campaign_contacts',
            'voice_campaigns', 'voice_suppressions', 'voice_consent_events', 'voice_contacts',
            'voice_phone_numbers', 'voice_agent_versions', 'voice_agents', 'voice_settings',
        ] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
