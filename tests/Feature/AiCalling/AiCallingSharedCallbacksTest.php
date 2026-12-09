<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSetting;
use App\V2\Voice\VoiceCallbackRouter;
use App\V2\Voice\VoiceComplianceGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AiCallingSharedCallbacksTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2Organization $org;

    private VoiceAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.require_entitlement', false);
        config()->set('ai_calling.enabled', true);
        config()->set('ai_calling.billing.unlimited', true);

        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'cb-'.$this->user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();
        $this->agent = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'S', 'business_name' => 'B', 'status' => 'published', 'version' => 1, 'provider_agent_id' => 'agent_1']);
    }

    private function campaign(): VoiceCampaign
    {
        return VoiceCampaign::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'agent_id' => $this->agent->id, 'name' => 'C',
            'status' => 'running', 'timezone' => 'UTC', 'calling_hours_start' => '00:00', 'calling_hours_end' => '23:59',
            'calling_days' => [1, 2, 3, 4, 5, 6, 7], 'daily_call_limit' => 1000, 'max_attempts' => 3,
        ]);
    }

    private function contact(string $phone): VoiceContact
    {
        return VoiceContact::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Pat', 'phone_e164' => $phone, 'consent_status' => 'opted_in', 'consent_evidence' => 'Form']);
    }

    private function callSession(VoiceCampaign $c, VoiceContact $p, string $key, string $from = '+14155550100'): VoiceCallSession
    {
        $cc = VoiceCampaignContact::query()->firstOrCreate(['campaign_id' => $c->id, 'contact_id' => $p->id], ['status' => 'pending']);

        return VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'campaign_id' => $c->id, 'campaign_contact_id' => $cc->id, 'contact_id' => $p->id,
            'agent_id' => $this->agent->id, 'agent_version' => 1, 'idempotency_key' => $key, 'from_number' => $from,
            'to_number' => $p->phone_e164, 'status' => 'ended', 'provider_call_id' => 'call_'.$key,
        ]);
    }

    public function test_a_workspace_stops_at_its_daily_cap_only_on_shared_numbers(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        $campaign = $this->campaign();
        $first = $this->contact('+447700900111');
        $second = $this->contact('+447700900222');
        $this->callSession($campaign, $first, 'k1');
        $cc = VoiceCampaignContact::query()->firstOrCreate(['campaign_id' => $campaign->id, 'contact_id' => $second->id], ['status' => 'pending']);
        VoiceSetting::query()->create(['organization_id' => $this->org->id, 'max_daily_calls' => 1]);
        $gate = app(VoiceComplianceGate::class);

        config()->set('ai_calling.numbers.shared_mode', false);
        $this->assertNull($gate->check($campaign, $cc, $second));

        config()->set('ai_calling.numbers.shared_mode', true);
        $this->assertSame('workspace_daily_limit', $gate->check($campaign, $cc, $second)['reason']);

        // 0 on the workspace means no limit for it; the platform default applies when it is unset.
        VoiceSetting::query()->update(['max_daily_calls' => 5]);
        $this->assertNull($gate->check($campaign, $cc, $second));
        VoiceSetting::query()->update(['max_daily_calls' => null]);
        config()->set('ai_calling.numbers.shared_daily_calls', 1);
        $this->assertSame('workspace_daily_limit', $gate->check($campaign, $cc, $second)['reason']);

        Carbon::setTestNow();
    }

    public function test_test_calls_do_not_count_toward_the_daily_cap_and_usage_is_shown(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        config()->set('ai_calling.numbers.shared_mode', true);
        config()->set('ai_calling.numbers.shared_daily_calls', 5);
        $campaign = $this->campaign();
        $this->callSession($campaign, $this->contact('+447700900111'), 'real-1');
        $this->callSession($campaign, $this->contact('+447700900222'), VoiceCallSession::TEST_KEY_PREFIX.'t1');

        $allowance = app(VoiceComplianceGate::class)->dailyAllowance($this->org->id, 'UTC');
        $this->assertSame(['limit' => 5, 'used' => 1], $allowance);

        $page = $this->actingAs($this->user)->get('/ai-calling')->assertOk();
        $this->assertSame(5, $page->inertiaProps('daily_allowance')['limit']);

        config()->set('ai_calling.numbers.shared_mode', false);
        $this->assertNull(app(VoiceComplianceGate::class)->dailyAllowance($this->org->id, 'UTC'));
        Carbon::setTestNow();
    }

    public function test_a_customer_saves_and_clears_a_callback_number(): void
    {
        $this->actingAs($this->user)->put('/ai-calling/callback-number', ['callback_number' => '+234 801 234 5678'])->assertSessionHasNoErrors();
        $this->assertSame('+2348012345678', VoiceSetting::query()->where('organization_id', $this->org->id)->value('callback_number'));

        $this->actingAs($this->user)->put('/ai-calling/callback-number', ['callback_number' => '0801'])->assertSessionHasErrors('callback_number');

        VoicePhoneNumber::query()->create(['shared' => true, 'e164' => '+14155550100', 'status' => 'active']);
        $this->actingAs($this->user)->put('/ai-calling/callback-number', ['callback_number' => '+14155550100'])->assertSessionHasErrors('callback_number');

        $this->actingAs($this->user)->put('/ai-calling/callback-number', ['callback_number' => ''])->assertSessionHasNoErrors();
        $this->assertNull(VoiceSetting::query()->where('organization_id', $this->org->id)->value('callback_number'));
    }

    public function test_a_callback_goes_to_the_workspace_that_called_the_person(): void
    {
        $campaign = $this->campaign();
        $person = $this->contact('+2348012345678');
        $this->callSession($campaign, $person, 'k1');
        VoiceSetting::query()->create(['organization_id' => $this->org->id, 'callback_number' => '+2348099999999']);
        $router = app(VoiceCallbackRouter::class);

        $answer = $router->answer('+2348012345678', '+14155550100');
        $this->assertSame('agent_1', $answer['override_agent_id']);
        $this->assertSame('+2348099999999', $answer['dynamic_variables']['callback_number']);
        $this->assertSame('+2348099999999', $answer['agent_override']['retell_llm']['general_tools'][0]['transfer_destination']['number']);

        // A stranger, or a different number, matches nobody.
        $this->assertSame([], $router->answer('+2348000000000', '+14155550100'));
        $this->assertSame([], $router->answer('+2348012345678', '+14155550199'));

        // No callback number: the right agent still answers, but nothing is put through.
        VoiceSetting::query()->update(['callback_number' => null]);
        $this->assertArrayNotHasKey('agent_override', $router->answer('+2348012345678', '+14155550100'));
    }

    public function test_the_inbound_endpoint_refuses_unsigned_requests(): void
    {
        $this->postJson('/api/v2/provider-events/retell-inbound', ['call_inbound' => ['from_number' => '+2348012345678', 'to_number' => '+14155550100']])
            ->assertStatus(401);
    }
}
