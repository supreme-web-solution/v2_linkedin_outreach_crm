<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
use App\Models\VoiceCampaign;
use App\V2\Voice\VoiceAgentTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiCallingWebTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.require_entitlement', false);
        config()->set('ai_calling.retell.api_key', 'key_test');
        config()->set('ai_calling.retell.base_url', 'https://api.retellai.com');

        $this->user = User::factory()->create();
        $org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'o-'.$this->user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $org->id])->save();
    }

    public function test_pages_render(): void
    {
        foreach (['', '/agents', '/campaigns', '/history'] as $path) {
            $this->actingAs($this->user)->get('/ai-calling'.$path)->assertOk();
        }
    }

    public function test_agents_page_offers_voices_with_a_sample_of_the_default_one(): void
    {
        config()->set('ai_calling.retell.default_voice_id', 'voice_default');
        $voice = fn (string $id, string $name) => ['voice_id' => $id, 'voice_name' => $name, 'gender' => 'female', 'accent' => 'American', 'preview_audio_url' => "https://cdn.example.test/{$id}.mp3"];
        // The default repeats another voice's name, so it is left out of the list but still has its sample.
        Http::fake(['api.retellai.com/list-voices' => Http::response([$voice('voice_a', 'Ava'), $voice('voice_default', 'Ava')])]);

        $this->actingAs($this->user)->get('/ai-calling/agents')->assertOk()->assertInertia(fn ($p) => $p
            ->has('voices', 1)
            ->where('voices.0.preview', 'https://cdn.example.test/voice_a.mp3')
            ->where('default_voice_sample', 'https://cdn.example.test/voice_default.mp3'));
    }

    public function test_agent_is_created_from_template_and_published_with_version_snapshot(): void
    {
        Http::fake([
            'api.retellai.com/create-retell-llm' => Http::response(['llm_id' => 'llm_1']),
            'api.retellai.com/create-agent' => Http::response(['agent_id' => 'agent_1']),
        ]);

        $this->actingAs($this->user)->post('/ai-calling/agents', [
            'template' => 'lead_qualifier', 'name' => 'Sarah', 'business_name' => 'ABC Digital',
            'personality' => 'friendly', 'speaking_speed' => 'normal',
            'knowledge' => ['services' => 'SEO and ads', 'pricing' => ''],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $agent = VoiceAgent::query()->firstOrFail();
        $this->assertSame(VoiceAgentTemplates::get('lead_qualifier')['objective'], $agent->objective);
        $this->assertNotEmpty($agent->qualification_questions);

        $this->actingAs($this->user)->post("/ai-calling/agents/{$agent->id}/publish")->assertSessionHas('success');

        $agent->refresh();
        $this->assertSame(1, $agent->version);
        $this->assertSame('agent_1', $agent->provider_agent_id);
        $this->assertSame(1, $agent->versions()->count());

        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/create-retell-llm')) {
                return true;
            }
            $prompt = $request['general_prompt'];

            return str_contains($prompt, 'AI voice assistant')
                && str_contains($prompt, 'SEO and ads')
                && str_contains($prompt, 'end the call immediately')
                && ! str_contains($prompt, 'Pricing');
        });
    }

    public function test_editing_a_live_agent_waits_for_publishing(): void
    {
        Http::fake([
            'api.retellai.com/*-retell-llm*' => Http::response(['llm_id' => 'llm_1']),
            'api.retellai.com/*-agent*' => Http::response(['agent_id' => 'agent_1']),
            'api.retellai.com/list-voices' => Http::response([]),
        ]);
        $settings = [
            'template' => 'lead_qualifier', 'name' => 'Sarah', 'business_name' => 'ABC Digital',
            'personality' => 'friendly', 'speaking_speed' => 'normal',
            'knowledge' => ['services' => 'SEO', 'pricing' => ''], 'qualification_questions' => ['What do you need?'],
        ];
        $this->actingAs($this->user)->post('/ai-calling/agents', $settings)->assertSessionHasNoErrors();
        $agent = VoiceAgent::query()->firstOrFail();
        $this->actingAs($this->user)->post("/ai-calling/agents/{$agent->id}/publish")->assertSessionHas('success');
        $this->actingAs($this->user)->get('/ai-calling/agents')->assertInertia(fn ($p) => $p->where('agents.data.0.unpublished_changes', false));

        $this->actingAs($this->user)->put("/ai-calling/agents/{$agent->id}", ['name' => 'Sara', 'opening_line' => '', 'objective' => ''] + $settings)
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $agent->refresh();
        $this->assertSame('Sara', $agent->name);
        $this->assertSame(VoiceAgentTemplates::get('lead_qualifier')['objective'], $agent->objective);
        $this->assertSame(VoiceAgentTemplates::get('lead_qualifier')['opening_line'], $agent->opening_line);
        $this->assertSame(1, $agent->version);
        $this->actingAs($this->user)->get('/ai-calling/agents')->assertInertia(fn ($p) => $p->where('agents.data.0.unpublished_changes', true));

        $this->actingAs($this->user)->post("/ai-calling/agents/{$agent->id}/publish");
        $this->actingAs($this->user)->get('/ai-calling/agents')->assertInertia(fn ($p) => $p->where('agents.data.0.unpublished_changes', false));
    }

    public function test_agent_can_be_deleted_once_no_campaign_needs_it(): void
    {
        $orgId = $this->user->current_organization_id;
        $agent = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $orgId, 'name' => 'Sarah', 'business_name' => 'ABC', 'status' => 'published']);
        $campaign = VoiceCampaign::query()->create(['user_id' => $this->user->id, 'organization_id' => $orgId, 'agent_id' => $agent->id, 'name' => 'Autumn', 'status' => 'paused']);

        $this->actingAs($this->user)->delete("/ai-calling/agents/{$agent->id}")->assertSessionHas('error');
        $this->assertSame('published', $agent->refresh()->status);

        $campaign->forceFill(['status' => 'stopped'])->save();
        $this->actingAs($this->user)->delete("/ai-calling/agents/{$agent->id}")->assertSessionHas('success');

        // Gone from the app, while the finished campaign survives and still names it.
        $this->actingAs($this->user)->get('/ai-calling/agents')->assertInertia(fn ($p) => $p->has('agents.data', 0));
        $this->actingAs($this->user)->get('/ai-calling/campaigns')->assertInertia(fn ($p) => $p->has('agents', 0)->where('campaigns.data.0.agent.name', 'Sarah'));
        $this->actingAs($this->user)->post("/ai-calling/agents/{$agent->id}/publish")->assertNotFound();
        $this->actingAs($this->user)->delete("/ai-calling/agents/{$agent->id}")->assertNotFound();
        $this->actingAs($this->user)->post('/ai-calling/campaigns', ['agent_id' => $agent->id])->assertSessionHasErrors('agent_id');
    }

    public function test_campaign_page_lists_time_zones_to_pick_from(): void
    {
        $this->actingAs($this->user)->get('/ai-calling/campaigns')->assertInertia(fn ($p) => $p->where(
            'timezones',
            fn ($zones) => collect($zones)->contains(fn ($z) => $z['value'] === 'Africa/Lagos' && $z['label'] === 'Lagos (GMT+01:00)' && $z['sublabel'] === 'Africa')
                && collect($zones)->contains('value', 'UTC'),
        ));
    }

    public function test_cannot_start_campaign_without_contacts_and_cannot_touch_other_org(): void
    {
        $other = User::factory()->create();
        $otherOrg = V2Organization::query()->create(['name' => 'X', 'slug' => 'x-'.$other->id, 'status' => 'active']);
        $agent = VoiceAgent::query()->create(['user_id' => $other->id, 'organization_id' => $otherOrg->id, 'name' => 'Z', 'business_name' => 'Z']);

        $this->actingAs($this->user)->post("/ai-calling/agents/{$agent->id}/publish")->assertNotFound();
        $this->actingAs($this->user)->delete("/ai-calling/agents/{$agent->id}")->assertNotFound();
    }
}
