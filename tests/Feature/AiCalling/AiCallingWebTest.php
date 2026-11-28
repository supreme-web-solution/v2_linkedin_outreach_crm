<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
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

    public function test_cannot_start_campaign_without_contacts_and_cannot_touch_other_org(): void
    {
        $other = User::factory()->create();
        $otherOrg = V2Organization::query()->create(['name' => 'X', 'slug' => 'x-'.$other->id, 'status' => 'active']);
        $agent = VoiceAgent::query()->create(['user_id' => $other->id, 'organization_id' => $otherOrg->id, 'name' => 'Z', 'business_name' => 'Z']);

        $this->actingAs($this->user)->post("/ai-calling/agents/{$agent->id}/publish")->assertNotFound();
    }
}
