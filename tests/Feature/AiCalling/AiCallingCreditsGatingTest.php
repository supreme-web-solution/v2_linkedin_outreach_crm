<?php

namespace Tests\Feature\AiCalling;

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
use App\Models\VoiceUsageLedger;
use App\V2\Voice\VoiceComplianceGate;
use App\V2\Voice\VoiceCredits;
use App\V2\Voice\VoiceOutcomeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiCallingCreditsGatingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function userWithOrg(array $entitlements = ['FE'], bool $admin = false): array
    {
        $user = User::factory()->create(['entitlements' => $entitlements, 'is_platform_admin' => $admin]);
        $org = V2Organization::query()->create(['name' => 'Org '.$user->id, 'slug' => 'g-'.$user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $user->forceFill(['current_organization_id' => $org->id])->save();

        return [$user->fresh(), $org];
    }

    public function test_ai_calling_is_an_addon(): void
    {
        config()->set('billing.require_entitlement', true);

        [$fe] = $this->userWithOrg(['FE']);
        $this->actingAs($fe)->get('/ai-calling')->assertRedirect('/dashboard');

        [$addon] = $this->userWithOrg(['FE', 'AiCalling']);
        $this->actingAs($addon)->get('/ai-calling')->assertOk();

        [$bundle] = $this->userWithOrg(['Bundle']);
        $this->actingAs($bundle)->get('/ai-calling/credits')->assertOk();
    }

    public function test_sidebar_flag_follows_the_entitlement(): void
    {
        config()->set('billing.require_entitlement', true);
        [$fe] = $this->userWithOrg(['FE']);
        [$addon] = $this->userWithOrg(['FE', 'AiCalling']);

        $this->actingAs($fe)->get('/dashboard')->assertInertia(fn ($p) => $p->where('aiCallingEnabled', false));
        $this->actingAs($addon)->get('/dashboard')->assertInertia(fn ($p) => $p->where('aiCallingEnabled', true));
    }

    public function test_gate_defers_calls_when_the_owner_loses_the_addon(): void
    {
        config()->set('billing.require_entitlement', true);
        [$user, $org] = $this->userWithOrg(['FE']);
        (new VoiceCredits)->grant($org->id, 100);
        $agent = VoiceAgent::query()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'name' => 'S', 'business_name' => 'B', 'status' => 'published', 'provider_agent_id' => 'a']);
        $number = VoicePhoneNumber::query()->create(['organization_id' => $org->id, 'e164' => '+441234567890', 'status' => 'active']);
        $campaign = VoiceCampaign::query()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'agent_id' => $agent->id, 'phone_number_id' => $number->id, 'name' => 'C', 'status' => 'running', 'timezone' => 'UTC', 'calling_days' => [1, 2, 3, 4, 5]]);
        $contact = VoiceContact::query()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'name' => 'Pat', 'phone_e164' => '+447700900123', 'consent_status' => 'opted_in', 'consent_evidence' => 'Form']);
        $cc = VoiceCampaignContact::query()->create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'pending']);

        $verdict = app(VoiceComplianceGate::class)->check($campaign, $cc, $contact);
        $this->assertSame(['type' => 'defer', 'reason' => 'addon_not_active'], $verdict);

        $user->forceFill(['entitlements' => ['FE', 'AiCalling']])->save();
        $this->assertNull(app(VoiceComplianceGate::class)->check($campaign->fresh(), $cc, $contact));
    }

    public function test_credits_page_shows_balance_and_ledger_tenant_scoped(): void
    {
        config()->set('billing.require_entitlement', false);
        [$user, $org] = $this->userWithOrg();
        [, $other] = $this->userWithOrg();
        (new VoiceCredits)->grant($org->id, 40, 'Mine');
        (new VoiceCredits)->grant($other->id, 999, 'Theirs');

        $props = $this->actingAs($user)->get('/ai-calling/credits')->assertOk()->viewData('page')['props'];

        $this->assertSame(40.0, (float) $props['usage']['balance']);
        $this->assertSame(['Mine'], collect($props['ledger']['data'])->pluck('description')->all());
    }

    public function test_admin_can_grant_and_correct_credits_but_others_cannot(): void
    {
        config()->set('billing.require_entitlement', false);
        [$admin] = $this->userWithOrg(['FE'], admin: true);
        [$normal] = $this->userWithOrg();
        [, $org] = $this->userWithOrg();

        $this->actingAs($normal)->post('/admin/ai-calling-credits', ['organization_id' => $org->id, 'credits' => 50])->assertForbidden();
        $this->actingAs($admin)->get('/admin/ai-calling-credits')->assertOk();

        $this->actingAs($admin)->post('/admin/ai-calling-credits', ['organization_id' => $org->id, 'credits' => 50, 'note' => 'Welcome'])->assertSessionHas('success');
        $this->assertSame(50.0, (new VoiceCredits)->balance($org->id));
        $this->assertSame('admin_grant', VoiceUsageLedger::query()->where('organization_id', $org->id)->value('type'));
        $this->assertTrue(VoiceAuditLog::query()->where('organization_id', $org->id)->where('action', 'credits_granted')->exists());

        $this->actingAs($admin)->post('/admin/ai-calling-credits', ['organization_id' => $org->id, 'credits' => -500])->assertSessionHas('error');
        $this->assertSame(50.0, (new VoiceCredits)->balance($org->id));

        $this->actingAs($admin)->post('/admin/ai-calling-credits', ['organization_id' => $org->id, 'credits' => -20])->assertSessionHas('success');
        $this->assertSame(30.0, (new VoiceCredits)->balance($org->id));
    }

    public function test_unlimited_mode_never_waits_for_credits_and_shows_unlimited(): void
    {
        config()->set('billing.require_entitlement', false);
        [$user, $org] = $this->userWithOrg();
        $agent = VoiceAgent::query()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'name' => 'S', 'business_name' => 'B', 'status' => 'published', 'provider_agent_id' => 'a']);
        $number = VoicePhoneNumber::query()->create(['organization_id' => $org->id, 'e164' => '+441234567890', 'status' => 'active']);
        $campaign = VoiceCampaign::query()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'agent_id' => $agent->id, 'phone_number_id' => $number->id, 'name' => 'C', 'status' => 'running', 'timezone' => 'UTC', 'calling_days' => [1, 2, 3, 4, 5], 'max_attempts' => 2, 'daily_call_limit' => 100, 'calling_hours_start' => '09:00', 'calling_hours_end' => '17:00']);
        $contact = VoiceContact::query()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'name' => 'Pat', 'phone_e164' => '+447700900125', 'consent_status' => 'opted_in', 'consent_evidence' => 'Form']);
        $cc = VoiceCampaignContact::query()->create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'pending']);

        // Credits apply by default: zero balance defers the call.
        $this->assertSame('insufficient_credits', app(VoiceComplianceGate::class)->check($campaign, $cc, $contact)['reason']);

        config()->set('ai_calling.billing.unlimited', true);
        $this->assertNull(app(VoiceComplianceGate::class)->check($campaign, $cc, $contact));

        $props = $this->actingAs($user)->get('/ai-calling/credits')->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['usage']['unlimited']);
        $this->assertFalse($props['usage']['low']);
    }

    public function test_low_balance_alert_fires_once_when_a_charge_crosses_the_line(): void
    {
        config()->set('billing.require_entitlement', false);
        config()->set('ai_calling.billing.low_balance_credits', 100);
        [$user, $org] = $this->userWithOrg();
        (new VoiceCredits)->grant($org->id, 101);
        $agent = VoiceAgent::query()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'name' => 'S', 'business_name' => 'B', 'status' => 'published', 'provider_agent_id' => 'a']);
        $campaign = VoiceCampaign::query()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'agent_id' => $agent->id, 'name' => 'C', 'status' => 'running', 'timezone' => 'UTC']);
        $contact = VoiceContact::query()->create(['user_id' => $user->id, 'organization_id' => $org->id, 'name' => 'Pat', 'phone_e164' => '+447700900124', 'consent_status' => 'opted_in', 'consent_evidence' => 'Form']);
        $cc = VoiceCampaignContact::query()->create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'calling']);
        VoiceCallSession::query()->create([
            'organization_id' => $org->id, 'campaign_id' => $campaign->id, 'campaign_contact_id' => $cc->id, 'contact_id' => $contact->id,
            'agent_id' => $agent->id, 'agent_version' => 1, 'idempotency_key' => 'low-1', 'from_number' => '+441234567890',
            'to_number' => $contact->phone_e164, 'status' => 'dialing', 'provider_call_id' => 'call_low',
        ]);

        $ended = ['event' => 'call_ended', 'call_id' => 'call_low', 'call' => ['call_id' => 'call_low', 'disconnection_reason' => 'user_hangup', 'duration_ms' => 120000, 'call_cost' => ['combined_cost' => 50]]];
        app(VoiceOutcomeService::class)->handle($ended);
        app(VoiceOutcomeService::class)->handle($ended); // replay

        $this->assertLessThan(100, (new VoiceCredits)->balance($org->id));
        $this->assertSame(1, VoiceAuditLog::query()->where('action', 'low_balance')->count());
        $bell = V2UserActivity::query()->where('module', 'ai_calling')->where('identifier', 'like', '%credits are low%')->get();
        $this->assertCount(1, $bell);
        $this->assertSame('/ai-calling/credits', $bell[0]->meta['href']);
    }
}
