<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\VoiceAgent;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSetting;
use App\V2\Voice\Providers\RetellVoiceProvider;
use App\V2\Voice\VoiceAgentService;
use App\V2\Voice\VoiceAgentTemplates;
use App\V2\Voice\VoiceCallScheduler;
use App\V2\Voice\VoiceCredits;
use App\V2\Voice\VoiceOutcomeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiCallingHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai_calling.retell.api_key', 'key_test');
        config()->set('ai_calling.retell.base_url', 'https://api.retellai.com');
        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'h-'.$this->user->id, 'status' => 'active']);
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function campaign(array $o = []): VoiceCampaign
    {
        $agent = VoiceAgent::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Sarah', 'business_name' => 'ABC',
            'template' => 'lead_qualifier', 'status' => 'published', 'version' => 1, 'provider_agent_id' => 'agent_1',
        ]);
        $number = VoicePhoneNumber::query()->create(['organization_id' => $this->org->id, 'e164' => '+44123456'.random_int(1000, 9999), 'status' => 'active']);

        return VoiceCampaign::query()->create(array_merge([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'agent_id' => $agent->id, 'phone_number_id' => $number->id,
            'name' => 'C', 'status' => 'running', 'timezone' => 'UTC', 'calling_hours_start' => '09:00', 'calling_hours_end' => '17:00',
            'calling_days' => [1, 2, 3, 4, 5], 'max_concurrent' => 5, 'max_attempts' => 2, 'retry_interval_minutes' => 60,
        ], $o));
    }

    private function enrol(VoiceCampaign $campaign, string $suffix): VoiceCampaignContact
    {
        $c = VoiceContact::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'P'.$suffix,
            'phone_e164' => '+4477009'.str_pad($suffix, 5, '0', STR_PAD_LEFT), 'consent_status' => 'opted_in', 'consent_evidence' => 'Form',
        ]);

        return VoiceCampaignContact::query()->create(['campaign_id' => $campaign->id, 'contact_id' => $c->id]);
    }

    private function makeSession(VoiceCampaign $campaign, VoiceCampaignContact $cc, string $status, ?string $providerId, string $key): VoiceCallSession
    {
        return VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'campaign_id' => $campaign->id, 'campaign_contact_id' => $cc->id,
            'contact_id' => $cc->contact_id, 'agent_id' => $campaign->agent_id, 'idempotency_key' => $key,
            'provider_call_id' => $providerId, 'to_number' => $cc->contact->phone_e164, 'status' => $status,
        ]);
    }

    public function test_reaper_returns_stuck_contacts_to_the_queue(): void
    {
        $campaign = $this->campaign();
        $neverDialed = $this->enrol($campaign, '1');
        $lost = $this->enrol($campaign, '2');
        $exhausted = $this->enrol($campaign, '3');
        $neverDialed->forceFill(['status' => 'queued', 'attempts' => 0])->save();
        $lost->forceFill(['status' => 'calling', 'attempts' => 0])->save();
        $exhausted->forceFill(['status' => 'calling', 'attempts' => 1])->save();

        $s1 = $this->makeSession($campaign, $neverDialed, 'queued', null, 'r1');
        $s2 = $this->makeSession($campaign, $lost, 'dialing', 'call_x', 'r2');
        $s3 = $this->makeSession($campaign, $exhausted, 'ongoing', 'call_y', 'r3');
        VoiceCallSession::query()->update(['updated_at' => now()->subHour()]);

        $this->assertSame(3, app(VoiceCallScheduler::class)->reapStaleSessions());

        $this->assertSame('never_dispatched', $s1->fresh()->error);
        $this->assertSame('pending', $neverDialed->fresh()->status);
        $this->assertSame(0, $neverDialed->fresh()->attempts); // never called, no attempt consumed

        $this->assertSame('pending', $lost->fresh()->status);
        $this->assertSame(1, $lost->fresh()->attempts);
        $this->assertTrue($lost->fresh()->next_attempt_at->isFuture());

        $this->assertSame('failed', $exhausted->fresh()->status); // out of attempts, not stuck
    }

    public function test_org_concurrency_cap_applies_across_campaigns(): void
    {
        Queue::fake();
        config()->set('ai_calling.org_max_concurrent', 2);
        (new VoiceCredits)->grant($this->org->id, 100);
        $a = $this->campaign();
        $b = $this->campaign();
        foreach (['1', '2', '3'] as $i) {
            $this->enrol($a, '1'.$i);
            $this->enrol($b, '2'.$i);
        }

        $r = app(VoiceCallScheduler::class)->dispatchDue();

        $this->assertSame(2, $r['queued']);
        $this->assertSame(2, VoiceCallSession::query()->count());
    }

    public function test_provider_wide_cap_is_respected(): void
    {
        Queue::fake();
        config()->set('ai_calling.org_max_concurrent', 50);
        config()->set('ai_calling.provider_max_concurrent', 1);
        (new VoiceCredits)->grant($this->org->id, 100);
        $a = $this->campaign();
        $this->enrol($a, '11');
        $this->enrol($a, '12');

        $this->assertSame(1, app(VoiceCallScheduler::class)->dispatchDue()['queued']);
    }

    public function test_call_is_started_with_a_hard_length_cap(): void
    {
        Http::fake(['api.retellai.com/v2/create-phone-call' => Http::response(['call_id' => 'call_1'], 201)]);

        (new RetellVoiceProvider)->startCall('agent_1', '+441111111111', '+442222222222', 'k-1', [], [], 420);

        Http::assertSent(fn ($r) => $r['agent_override']['agent']['max_call_duration_ms'] === 420000
            && $r['honor_internal_dnc'] === true
            && $r['idempotency_key'] === 'k-1');
    }

    public function test_agent_storage_follows_the_recording_setting(): void
    {
        Http::fake([
            'api.retellai.com/create-retell-llm' => Http::response(['llm_id' => 'llm_1']),
            'api.retellai.com/create-agent' => Http::response(['agent_id' => 'agent_1']),
            'api.retellai.com/update-retell-llm/*' => Http::response(['llm_id' => 'llm_1']),
            'api.retellai.com/update-agent/*' => Http::response(['agent_id' => 'agent_1']),
        ]);
        config()->set('ai_calling.retell.storage_recording_off', 'basic_attributes_only');
        config()->set('ai_calling.retell.storage_recording_on', 'everything');
        $agent = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'S', 'business_name' => 'B', 'template' => 'lead_qualifier']);

        app(VoiceAgentService::class)->publish($agent);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/create-agent') && $r['data_storage_setting'] === 'basic_attributes_only');

        VoiceSetting::query()->create(['organization_id' => $this->org->id, 'recording_enabled' => true]);
        app(VoiceAgentService::class)->publish($agent->fresh());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/update-agent/agent_1') && $r['data_storage_setting'] === 'everything');
    }

    public function test_recording_link_is_dropped_unless_recording_is_enabled(): void
    {
        $campaign = $this->campaign();
        $cc = $this->enrol($campaign, '21');
        $session = $this->makeSession($campaign, $cc, 'dialing', 'call_rec', 'rec1');
        $payload = ['event' => 'call_ended', 'call' => ['call_id' => 'call_rec', 'disconnection_reason' => 'user_hangup', 'duration_ms' => 30000, 'recording_url' => 'https://x/rec.wav']];
        $parsed = (new RetellVoiceProvider)->parseWebhook($payload);

        app(VoiceOutcomeService::class)->handle($parsed);
        $this->assertNull($session->fresh()->recording_url);

        VoiceSetting::query()->create(['organization_id' => $this->org->id, 'recording_enabled' => true]);
        app(VoiceOutcomeService::class)->handle($parsed);
        $this->assertSame('https://x/rec.wav', $session->fresh()->recording_url);
    }

    public function test_the_agent_says_it_is_an_ai_assistant_and_never_claims_to_be_human(): void
    {
        foreach (VoiceAgentTemplates::all() as $template) {
            $this->assertStringContainsString('an AI assistant', $template['opening_line']);
        }
        // A custom opening line that does not say AI gets the disclosure in front.
        $this->assertSame(
            'This is {{agent_name}}, an AI assistant calling for {{business_name}}. Hi, it is Sam from ABC.',
            VoiceAgentTemplates::withIntroduction('Hi, it is Sam from ABC.', 'ABC'),
        );

        Http::fake([
            'api.retellai.com/create-retell-llm' => Http::response(['llm_id' => 'llm_1']),
            'api.retellai.com/create-agent' => Http::response(['agent_id' => 'agent_1']),
            'api.retellai.com/update-retell-llm/*' => Http::response(['llm_id' => 'llm_1']),
            'api.retellai.com/update-agent/*' => Http::response(['agent_id' => 'agent_1']),
        ]);
        $agent = VoiceAgent::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'S', 'business_name' => 'B',
            'template' => 'lead_qualifier', 'opening_line' => 'Hello, quick question for you.',
        ]);

        app(VoiceAgentService::class)->publish($agent);

        $spoken = 'This is {{agent_name}}, an AI assistant calling for {{business_name}}. Hello, quick question for you.';
        $this->assertSame($spoken, $agent->fresh()->opening_line);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/create-retell-llm') && $r['begin_message'] === $spoken
            && str_contains($r['general_prompt'], 'say that you are an AI assistant calling')
            && str_contains($r['general_prompt'], 'Never say or imply that you are a human.')
            && ! str_contains($r['general_prompt'], 'AI voice assistant'));
    }

    public function test_saved_opening_lines_are_updated_to_the_new_wording(): void
    {
        $make = fn (string $line) => VoiceAgent::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'S', 'business_name' => 'B', 'opening_line' => $line,
        ]);
        $old = $make('Hi, this is Sam, an AI assistant calling for B.');
        $prefixed = $make('This is {{agent_name}}, an AI voice assistant from {{business_name}}. Hello.');
        $other = $make('Hi from B, we build AI tools.');

        (require database_path('migrations/2026_11_29_100000_remove_ai_from_voice_agent_openings.php'))->up();

        $this->assertSame('Hi, this is Sam, an assistant calling for B.', $old->fresh()->opening_line);
        $this->assertSame('This is {{agent_name}}, an assistant from {{business_name}}. Hello.', $prefixed->fresh()->opening_line);
        $this->assertSame('Hi from B, we build AI tools.', $other->fresh()->opening_line);
    }
}
