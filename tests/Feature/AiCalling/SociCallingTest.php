<?php

namespace Tests\Feature\AiCalling;

use App\Ai\Tools\CreateAiCallingCampaignTool;
use App\Ai\Tools\GetAiCallingStatusTool;
use App\Ai\Tools\SetupAiVoiceAgentTool;
use App\Ai\Tools\StartAiCallingCampaignTool;
use App\Models\AiActionApproval;
use App\Models\AiConversation;
use App\Models\AiEmployeeSetting;
use App\Models\Audience;
use App\Models\AudienceList;
use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
use App\Models\VoiceCampaign;
use App\Models\VoicePhoneNumber;
use App\V2\Ai\AgentContext;
use App\V2\Ai\Services\CommandCenterService;
use App\V2\Voice\VoiceAgentService;
use App\V2\Voice\VoiceAutoCaller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

/** What the AI employee may do about phone calls. Nothing here places a call. */
class SociCallingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.require_entitlement', false);
        config()->set('ai_calling.enabled', true);
        config()->set('ai_calling.kill_switch', false);
        Http::preventStrayRequests();

        $this->user = User::factory()->create(['timezone' => 'Europe/London']);
        $this->org = V2Organization::query()->create(['name' => 'Owner', 'slug' => 'o-1', 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();

        VoiceAgent::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Sarah',
            'business_name' => 'ABC', 'status' => 'published', 'version' => 1, 'provider_agent_id' => 'agent_1',
        ]);
        VoicePhoneNumber::query()->create(['e164' => '+441234567890', 'organization_id' => $this->org->id, 'status' => 'active']);

        Audience::query()->forceCreate(['user_id' => $this->user->id, 'audience_id' => 'aud-1', 'audience_name' => 'Founders']);
        AudienceList::query()->create(['audience_id' => 'aud-1', 'con_first_name' => 'Ada', 'con_last_name' => 'Obi', 'con_phone' => '+447700900111']);
        AudienceList::query()->create(['audience_id' => 'aud-1', 'con_first_name' => 'Ben', 'con_last_name' => 'Ray', 'con_phone' => '+447700900222']);
    }

    /** @return array<string, mixed> */
    private function tool(string $class, array $args = []): array
    {
        $conversation = AiConversation::query()->firstOrCreate(
            ['user_id' => $this->user->id, 'organization_id' => $this->org->id],
        );
        $context = new AgentContext($this->user, $this->org->id, $this->settings(AiEmployeeSetting::query()->first()?->only(['auto_call']) ?? []), $conversation, 'web');

        return json_decode((string) (new $class($context))->handle(new Request($args)), true);
    }

    private function createFor(array $args = []): array
    {
        return $this->tool(CreateAiCallingCampaignTool::class, $args + ['name' => 'Spring', 'objective' => 'lead_qualification']);
    }

    private function settings(array $values = []): AiEmployeeSetting
    {
        return AiEmployeeSetting::query()->updateOrCreate(
            ['organization_id' => $this->org->id, 'user_id' => $this->user->id],
            $values + ['enabled' => true, 'autonomy_level' => 3],
        );
    }

    public function test_a_named_lead_is_called_only_after_approval(): void
    {
        $this->settings();
        $created = $this->createFor(['people' => ['Ada']]);
        $this->assertSame(1, $created['data']['people_added'] ?? $created['people_added']);

        $campaign = VoiceCampaign::query()->sole();
        $started = $this->tool(StartAiCallingCampaignTool::class, ['campaign_id' => $campaign->id]);

        $this->assertFalse($started['data']['started'] ?? $started['started']);
        $this->assertSame('draft', $campaign->fresh()->status);

        $approval = AiActionApproval::query()->sole();
        $this->assertFalse(app(CommandCenterService::class)->isAutoLaunchApproval($approval));
        app(CommandCenterService::class)->launchAcknowledged($approval, $this->user);
        $this->assertSame('running', $campaign->fresh()->status);
    }

    public function test_with_the_switch_on_it_starts_without_asking(): void
    {
        $this->settings(['auto_call' => true]);
        $this->createFor(['everyone_with_a_number' => true]);
        $this->tool(StartAiCallingCampaignTool::class, ['campaign_id' => VoiceCampaign::query()->sole()->id]);

        $this->assertSame('running', VoiceCampaign::query()->sole()->status);
        $this->assertSame(0, AiActionApproval::query()->count());
    }

    public function test_it_sets_up_and_publishes_a_voice_agent_from_the_users_facts(): void
    {
        $this->settings();
        $this->mock(VoiceAgentService::class)->shouldReceive('publish')->once()
            ->andReturnUsing(fn (VoiceAgent $agent) => tap($agent)->forceFill(['status' => 'published']));

        $asked = $this->tool(SetupAiVoiceAgentTool::class, ['name' => 'Tom']);
        $this->assertSame('business', $asked['need'] ?? $asked['data']['need']);

        $this->tool(SetupAiVoiceAgentTool::class, ['name' => 'Tom', 'business_name' => 'ABC', 'offer' => 'Websites for bakers']);

        $this->assertSame(['services' => 'Websites for bakers'], VoiceAgent::query()->where('name', 'Tom')->sole()->knowledge);
    }

    public function test_status_reports_leads_and_agents(): void
    {
        $this->settings();
        $status = $this->tool(GetAiCallingStatusTool::class);
        $status = $status['data'] ?? $status;

        $this->assertSame(2, $status['leads']['ready']);
        $this->assertFalse($status['calls_leads_on_its_own']);
    }

    public function test_it_only_calls_on_its_own_when_switched_on_and_never_twice(): void
    {
        $caller = app(VoiceAutoCaller::class);
        $this->assertSame(0, $caller->run($this->settings()));
        $this->assertSame(0, VoiceCampaign::query()->count());

        $this->actingAs($this->user)->postJson('/ai-employee/settings', ['auto_call' => true, 'timezone' => 'Africa/Lagos'])
            ->assertOk()->assertJsonPath('settings.auto_call', true);
        $this->artisan('voice:auto-call-leads')->assertSuccessful();

        $campaign = VoiceCampaign::query()->sole();
        $this->assertSame(['running', 'Africa/Lagos', 25], [$campaign->status, $campaign->timezone, (int) $campaign->daily_call_limit]);
        $this->assertSame(2, $campaign->campaignContacts()->count());
        $this->assertSame(0, $caller->run($this->settings(['auto_call' => true])));

        $this->actingAs($this->user)->postJson('/ai-employee/settings', ['auto_call' => false])->assertOk();
        $this->assertSame('paused', $campaign->fresh()->status);
        $this->actingAs($this->user)->postJson('/ai-employee/settings', ['auto_call' => true])->assertOk();
        $this->assertSame('running', $campaign->fresh()->status);

        // A campaign a person paused stays paused.
        $campaign->fresh()->forceFill(['status' => 'paused'])->save();
        $this->artisan('voice:auto-call-leads')->assertSuccessful();
        $this->assertSame('paused', $campaign->fresh()->status);
    }
}
