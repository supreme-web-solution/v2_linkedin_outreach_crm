<?php

namespace Tests\Feature\AiCalling;

use App\Jobs\V2\PlaceVoiceCallJob;
use App\Models\AppErrorLog;
use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\V2UserActivity;
use App\Models\VoiceAgent;
use App\Models\VoiceAuditLog;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\V2\Voice\VoiceAudit;
use App\V2\Voice\VoiceComplianceGate;
use App\V2\Voice\VoiceCredits;
use App\V2\Voice\VoiceOutcomeService;
use App\V2\Voice\VoiceProviderInterface;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiCallingTrackingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.require_entitlement', false);
        config()->set('ai_calling.retell.api_key', 'key_test');
        config()->set('ai_calling.retell.base_url', 'https://api.retellai.com');
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'UTC'));

        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 't-'.$this->user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: VoiceCampaign, 1: VoiceCampaignContact, 2: VoiceCallSession} */
    private function liveCall(string $status = 'dialing'): array
    {
        $agent = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Sarah', 'business_name' => 'ABC', 'status' => 'published', 'version' => 1, 'provider_agent_id' => 'agent_1']);
        $number = VoicePhoneNumber::query()->firstOrCreate(['organization_id' => $this->org->id, 'e164' => '+441234567890'], ['status' => 'active']);
        static $n = 0;
        $n++;
        $phone = '+4477009'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
        $campaign = VoiceCampaign::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'agent_id' => $agent->id, 'phone_number_id' => $number->id, 'name' => 'C', 'status' => 'running', 'timezone' => 'UTC', 'calling_days' => [1, 2, 3, 4, 5], 'max_attempts' => 2, 'max_call_seconds' => 300]);
        $contact = VoiceContact::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Pat', 'phone_e164' => $phone, 'consent_status' => 'opted_in', 'consent_evidence' => 'Form']);
        $cc = VoiceCampaignContact::query()->create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => $status === 'queued' ? 'queued' : 'calling']);
        $session = VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'campaign_id' => $campaign->id, 'campaign_contact_id' => $cc->id, 'contact_id' => $contact->id,
            'agent_id' => $agent->id, 'agent_version' => 1, 'idempotency_key' => 'trk-'.random_int(1, 99999), 'from_number' => '+441234567890',
            'to_number' => $contact->phone_e164, 'status' => $status, 'provider_call_id' => $status === 'queued' ? null : 'call_t1',
        ]);

        return [$campaign, $cc, $session];
    }

    public function test_user_actions_are_audited_with_severity(): void
    {
        $this->actingAs($this->user)->post('/ai-calling/kill-switch', ['on' => true])->assertRedirect();
        $this->actingAs($this->user)->post('/ai-calling/recording', ['on' => true])->assertRedirect();
        $this->actingAs($this->user)->post('/ai-calling/kill-switch', ['on' => false])->assertRedirect();

        $logs = VoiceAuditLog::query()->where('organization_id', $this->org->id)->orderBy('id')->get();
        $this->assertSame(['kill_switch_on', 'recording_enabled', 'kill_switch_off'], $logs->pluck('action')->all());
        $this->assertSame('warning', $logs[0]->severity);
        $this->assertSame($this->user->id, $logs[0]->user_id);
        $this->assertSame('user', $logs[0]->actor);
    }

    public function test_failed_publish_is_audited_as_error(): void
    {
        Http::fake(['api.retellai.com/*' => Http::response(['message' => 'boom'], 500)]);
        $agent = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'S', 'business_name' => 'B']);

        $this->actingAs($this->user)->post("/ai-calling/agents/{$agent->id}/publish")->assertSessionHas('error');

        $this->assertSame('error', VoiceAuditLog::query()->where('action', 'agent_publish_failed')->value('severity'));
    }

    public function test_placed_and_failed_calls_are_audited_by_the_job(): void
    {
        [, $cc, $session] = $this->liveCall('queued');
        (new VoiceCredits)->grant($this->org->id, 100);
        Http::fake(['api.retellai.com/v2/create-phone-call' => Http::response(['call_id' => 'call_ok'], 201)]);

        (new PlaceVoiceCallJob($session->id))->handle(app(VoiceProviderInterface::class), app(VoiceComplianceGate::class));

        $this->assertSame('call_ok', $session->fresh()->provider_call_id);
        $this->assertTrue(VoiceAuditLog::query()->where('action', 'call_placed')->where('entity_id', $session->id)->exists());

        // A provider failure is an error entry and the contact is queued for retry.
        [, $cc2, $session2] = $this->liveCall('queued');
        Http::swap(new Factory);
        Http::fake(['api.retellai.com/v2/create-phone-call' => Http::response(['message' => 'down'], 500)]);

        (new PlaceVoiceCallJob($session2->id))->handle(app(VoiceProviderInterface::class), app(VoiceComplianceGate::class));

        $this->assertSame('failed', $session2->fresh()->status);
        $this->assertSame('error', VoiceAuditLog::query()->where('action', 'call_failed')->value('severity'));
        $this->assertSame('pending', $cc2->fresh()->status);
    }

    public function test_opt_out_is_audited_and_bell_notification_is_created_once(): void
    {
        [, , $session] = $this->liveCall();
        $parsed = fn (string $event, array $call) => ['event' => $event, 'call_id' => 'call_t1', 'call' => ['call_id' => 'call_t1'] + $call];

        $svc = app(VoiceOutcomeService::class);
        $svc->handle($parsed('call_ended', ['disconnection_reason' => 'user_hangup', 'duration_ms' => 20000]));
        $analyzed = $parsed('call_analyzed', ['disconnection_reason' => 'user_hangup', 'call_analysis' => ['call_summary' => 'Asked to stop', 'custom_analysis_data' => ['opted_out' => true]]]);
        $svc->handle($analyzed);
        $svc->handle($analyzed); // replay

        $this->assertGreaterThanOrEqual(1, VoiceAuditLog::query()->where('action', 'opt_out_recorded')->count());
        $this->assertSame('warning', VoiceAuditLog::query()->where('action', 'opt_out_recorded')->value('severity'));
        $bell = V2UserActivity::query()->where('module', 'ai_calling')->where('user_id', $this->user->id)->get();
        $this->assertCount(1, $bell);
        $this->assertStringContainsString('Opt-out recorded', $bell[0]->identifier);
        $this->assertSame('/ai-calling/history', $bell[0]->meta['href']);
    }

    public function test_failures_reach_the_admin_error_log_and_not_the_customer(): void
    {
        Http::fake(['api.retellai.com/*' => Http::response(['message' => 'boom'], 500)]);
        $agent = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'S', 'business_name' => 'B']);
        $this->actingAs($this->user)->post("/ai-calling/agents/{$agent->id}/publish")->assertSessionHas('error');
        app(VoiceAudit::class)->system($this->org->id, 'number_connect_failed', 'Setting up +447700900000 failed', null, null, ['error' => 'No credit left'], 'warning');
        app(VoiceAudit::class)->system($this->org->id, 'test_call_placed', 'Test call placed', null, null, ['user' => 1, 'provider_call_id' => 'call_x'], 'info');

        foreach (['', '?severity=error', '?severity=warning'] as $query) {
            $logs = collect($this->actingAs($this->user)->get('/ai-calling/activity'.$query)->assertOk()->viewData('page')['props']['logs']['data']);
            $this->assertEmpty(array_intersect($logs->pluck('action')->all(), ['agent_publish_failed', 'number_connect_failed']), $query);
        }
        $placed = collect($this->actingAs($this->user)->get('/ai-calling/activity')->viewData('page')['props']['logs']['data'])->firstWhere('action', 'test_call_placed');
        $this->assertNull($placed['meta']);

        // The administrator still gets both, from the log line written with each.
        $titles = AppErrorLog::query()->get()->map(fn ($e) => $e->title.' '.$e->detail)->implode("\n");
        $this->assertStringContainsString('Publishing S failed', $titles);
        $this->assertStringContainsString('No credit left', $titles);
    }

    public function test_activity_page_and_dashboard_are_wired_and_tenant_scoped(): void
    {
        $otherOrg = V2Organization::query()->create(['name' => 'Other', 'slug' => 'other-x', 'status' => 'active']);
        VoiceAuditLog::query()->create(['organization_id' => $otherOrg->id, 'action' => 'secret', 'summary' => 'Other org secret', 'actor' => 'system']);
        VoiceAuditLog::query()->create(['organization_id' => $this->org->id, 'action' => 'mine', 'summary' => 'My event', 'actor' => 'system', 'severity' => 'info']);

        $res = $this->actingAs($this->user)->get('/ai-calling/activity')->assertOk();
        $json = $res->viewData('page')['props'];
        $this->assertSame(['My event'], collect($json['logs']['data'])->pluck('summary')->all());

        $this->actingAs($this->user)->get('/ai-calling')->assertOk();
        $this->actingAs($this->user)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->has('aiCalling.calls'));
    }
}
