<?php

namespace Tests\Feature\AiCalling;

use App\Ai\Tools\GetAiCallingStatusTool;
use App\Ai\Tools\PauseAiCallingCampaignTool;
use App\Ai\Tools\StartAiCallingCampaignTool;
use App\Models\AiConversation;
use App\Models\AiEmployeeSetting;
use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
use App\Models\VoiceAuditLog;
use App\Models\VoiceCampaign;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSetting;
use App\V2\Ai\AgentContext;
use App\V2\Ai\Services\ToolPolicyRegistry;
use App\V2\Ai\Services\TurnPlanContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class AiCallingSociToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2Organization $org;

    private AgentContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'soci-'.$this->user->id, 'owner_id' => $this->user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();

        $settings = AiEmployeeSetting::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'enabled' => true, 'autonomy_level' => 3]);
        $conversation = AiConversation::query()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'channel' => 'web', 'status' => 'active']);
        $this->context = new AgentContext(user: $this->user->fresh(), organizationId: $this->org->id, settings: $settings, conversation: $conversation, channel: 'web');

        app(TurnPlanContext::class)->set(['required_outcome' => 'send_now', 'side_effect_budget' => 'external_send_allowed']);
    }

    protected function tearDown(): void
    {
        app(TurnPlanContext::class)->clear();
        parent::tearDown();
    }

    private function campaign(string $status = 'running', bool $ready = true): VoiceCampaign
    {
        $agent = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Sarah', 'business_name' => 'ABC', 'status' => $ready ? 'published' : 'draft', 'version' => 1, 'provider_agent_id' => 'agent_1']);
        $number = VoicePhoneNumber::query()->firstOrCreate(['organization_id' => $this->org->id, 'e164' => '+441234567890'], ['status' => 'active']);
        $campaign = VoiceCampaign::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'agent_id' => $agent->id, 'phone_number_id' => $number->id, 'name' => 'Camp', 'status' => $status, 'timezone' => 'UTC']);
        $contact = VoiceContact::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Pat', 'phone_e164' => '+4477009'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT), 'consent_status' => 'opted_in', 'consent_evidence' => 'Form']);
        $campaign->campaignContacts()->create(['contact_id' => $contact->id, 'status' => 'pending']);

        return $campaign;
    }

    private function useTool(object $tool, array $args): array
    {
        return json_decode((string) $tool->handle(new Request($args)), true);
    }

    public function test_policies_classify_the_tools(): void
    {
        $registry = app(ToolPolicyRegistry::class);
        $this->assertSame('read', $registry->policyFor('get_ai_calling_status')['action_class']);
        $this->assertSame('external', $registry->policyFor('pause_ai_calling_campaign')['action_class']);
        $this->assertSame('prepare', $registry->policyFor('start_ai_calling_campaign')['action_class']);
        $this->assertContains('pause_ai_calling_campaign', config('socifusion_ai.default_allowed_execute_tools'));
        $this->assertNotContains('start_ai_calling_campaign', config('socifusion_ai.default_allowed_execute_tools'));
    }

    public function test_status_tool_is_tenant_scoped(): void
    {
        $this->campaign();
        $other = V2Organization::query()->create(['name' => 'Other', 'slug' => 'oth-x', 'status' => 'active']);
        VoiceCampaign::query()->create(['user_id' => $this->user->id, 'organization_id' => $other->id, 'agent_id' => 1, 'name' => 'Secret', 'status' => 'running']);

        $res = $this->useTool(new GetAiCallingStatusTool($this->context), []);

        $this->assertTrue($res['ok']);
        $this->assertSame(['Camp'], collect($res['data']['campaigns'])->pluck('name')->all());
        $this->assertFalse($res['data']['emergency_stop_on']);
    }

    public function test_pause_tool_pauses_and_audits_as_soci(): void
    {
        $campaign = $this->campaign();

        $res = $this->useTool(new PauseAiCallingCampaignTool($this->context), ['campaign_id' => $campaign->id]);

        $this->assertTrue($res['ok'], json_encode($res));
        $this->assertSame('paused', $campaign->fresh()->status);
        $log = VoiceAuditLog::query()->where('action', 'campaign_pause')->first();
        $this->assertSame('soci', $log->meta['via']);
    }

    /** The account's own "call on its own" switch. */
    private function allowStart(): void
    {
        $this->context->settings->forceFill(['auto_call' => true])->save();
    }

    public function test_start_is_not_auto_allowed_by_default(): void
    {
        $campaign = $this->campaign('draft');

        $res = $this->useTool(new StartAiCallingCampaignTool($this->context), ['campaign_id' => $campaign->id]);

        $this->assertFalse($res['data']['started']);
        $this->assertNotEmpty($res['data']['approval_id']);
        $this->assertSame('draft', $campaign->fresh()->status);
    }

    public function test_emergency_stop_blocks_start_and_only_people_release_it(): void
    {
        $this->allowStart();
        $campaign = $this->campaign('paused');

        $this->useTool(new PauseAiCallingCampaignTool($this->context), ['emergency_stop' => true]);
        $this->assertTrue((bool) VoiceSetting::query()->where('organization_id', $this->org->id)->value('kill_switch'));

        $res = $this->useTool(new StartAiCallingCampaignTool($this->context), ['campaign_id' => $campaign->id]);
        $this->assertFalse($res['data']['started']);
        $this->assertSame('paused', $campaign->fresh()->status);
    }

    public function test_start_tool_enforces_readiness_and_cannot_cross_tenants(): void
    {
        $this->allowStart();
        $unready = $this->campaign('draft', ready: false);
        $res = $this->useTool(new StartAiCallingCampaignTool($this->context), ['campaign_id' => $unready->id]);
        $this->assertFalse($res['data']['started']);
        $this->assertSame('draft', $unready->fresh()->status);

        $ready = $this->campaign('draft');
        $res = $this->useTool(new StartAiCallingCampaignTool($this->context), ['campaign_id' => $ready->id]);
        $this->assertTrue($res['data']['started'], json_encode($res));
        $this->assertSame('running', $ready->fresh()->status);

        $res = $this->useTool(new StartAiCallingCampaignTool($this->context), ['campaign_id' => 99999]);
        $this->assertFalse($res['data']['started']);
    }
}
