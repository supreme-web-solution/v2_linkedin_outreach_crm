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
use App\V2\Voice\VoiceCampaignService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class CampaignCompletionAndDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2Organization $org;

    private VoiceAgent $agent;

    private VoicePhoneNumber $number;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('billing.require_entitlement', false);

        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'org-done', 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();
        $this->agent = VoiceAgent::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'S', 'business_name' => 'B',
            'status' => 'published', 'version' => 1, 'provider_agent_id' => 'agent_1',
        ]);
        $this->number = VoicePhoneNumber::query()->create(['organization_id' => $this->org->id, 'e164' => '+441234567890', 'status' => 'active']);
    }

    private function campaign(string $status, string $name = 'C'): VoiceCampaign
    {
        return VoiceCampaign::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'agent_id' => $this->agent->id,
            'phone_number_id' => $this->number->id, 'name' => $name, 'status' => $status, 'timezone' => 'UTC',
        ]);
    }

    private function enrol(VoiceCampaign $campaign, string $status): void
    {
        static $n = 0;
        $n++;
        $contact = VoiceContact::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'phone_e164' => '+4479111'.str_pad((string) $n, 5, '0', STR_PAD_LEFT),
        ]);
        VoiceCampaignContact::query()->create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => $status]);
    }

    public function test_a_running_campaign_completes_when_nobody_is_left(): void
    {
        $campaign = $this->campaign('running');
        $this->enrol($campaign, 'completed');
        $this->enrol($campaign, 'excluded');

        $this->assertTrue(app(VoiceCampaignService::class)->completeIfDone($campaign));
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    public function test_a_campaign_with_someone_waiting_keeps_running(): void
    {
        $campaign = $this->campaign('running');
        $this->enrol($campaign, 'pending');

        $this->assertFalse(app(VoiceCampaignService::class)->completeIfDone($campaign));
        $this->assertSame('running', $campaign->fresh()->status);
    }

    public function test_a_campaign_with_a_call_in_progress_keeps_running(): void
    {
        $campaign = $this->campaign('running');
        $this->enrol($campaign, 'completed');
        VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'campaign_id' => $campaign->id, 'idempotency_key' => uniqid('k'), 'status' => 'dialing',
            'to_number' => '+447911000001', 'from_number' => '+441234567890',
        ]);

        $this->assertFalse(app(VoiceCampaignService::class)->completeIfDone($campaign));
    }

    public function test_a_running_campaign_cannot_be_deleted(): void
    {
        $campaign = $this->campaign('running');

        $this->actingAs($this->user)->delete("/ai-calling/campaigns/{$campaign->id}")
            ->assertSessionHas('error');

        $this->assertNotNull(VoiceCampaign::query()->find($campaign->id));
    }

    public function test_a_stopped_campaign_is_deleted_and_its_history_is_kept(): void
    {
        $campaign = $this->campaign('stopped');
        $session = VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'campaign_id' => $campaign->id, 'idempotency_key' => uniqid('k'), 'status' => 'completed',
            'to_number' => '+447911000002', 'from_number' => '+441234567890',
        ]);

        $this->actingAs($this->user)->delete("/ai-calling/campaigns/{$campaign->id}")
            ->assertSessionHas('success');

        $this->assertNull(VoiceCampaign::query()->find($campaign->id));
        $this->assertNotNull(VoiceCallSession::query()->find($session->id), 'call history stays');
    }

    public function test_bulk_delete_removes_only_campaigns_that_cannot_call(): void
    {
        $draft = $this->campaign('draft', 'D');
        $running = $this->campaign('running', 'R');
        $completed = $this->campaign('completed', 'X');

        $this->actingAs($this->user)
            ->post('/ai-calling/campaigns/bulk-delete', ['ids' => [$draft->id, $running->id, $completed->id]])
            ->assertSessionHas('success', '2 campaigns deleted. 1 still running or paused: stop them first.');

        $this->assertNull(VoiceCampaign::query()->find($draft->id));
        $this->assertNull(VoiceCampaign::query()->find($completed->id));
        $this->assertNotNull(VoiceCampaign::query()->find($running->id));
    }
}
