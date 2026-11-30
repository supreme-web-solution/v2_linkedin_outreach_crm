<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\VoiceAgent;
use App\Models\VoiceAuditLog;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\V2\Voice\VoiceCallScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class CampaignWaitLoggingTest extends TestCase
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
        Cache::flush();

        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'org-wait', 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();
        $this->agent = VoiceAgent::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'S', 'business_name' => 'B',
            'status' => 'published', 'version' => 1, 'provider_agent_id' => 'agent_w',
        ]);
        $this->number = VoicePhoneNumber::query()->create(['organization_id' => $this->org->id, 'e164' => '+441234567890', 'status' => 'active']);
    }

    private function runningCampaign(): VoiceCampaign
    {
        return VoiceCampaign::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'agent_id' => $this->agent->id,
            'phone_number_id' => $this->number->id, 'name' => 'Waiting campaign', 'status' => 'running', 'timezone' => 'UTC',
            'calling_hours_start' => '00:00', 'calling_hours_end' => '23:59', 'calling_days' => [1, 2, 3, 4, 5, 6, 7],
            'max_concurrent' => 2, 'max_attempts' => 3, 'daily_call_limit' => 100,
        ]);
    }

    /** A person with no time zone: a US number and no saved zone, so the gate cannot place them. */
    private function enrolUnknownZone(VoiceCampaign $campaign): void
    {
        $contact = VoiceContact::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'phone_e164' => '+12125550100', 'timezone' => null,
        ]);
        VoiceCampaignContact::query()->create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'pending']);
    }

    private function waitLogs(): Collection
    {
        return VoiceAuditLog::query()->where('action', 'campaign_waiting')->get();
    }

    public function test_a_person_who_cannot_be_placed_is_explained_in_the_activity_log(): void
    {
        $campaign = $this->runningCampaign();
        $this->enrolUnknownZone($campaign);

        app(VoiceCallScheduler::class)->dispatchForCampaign($campaign);

        $log = $this->waitLogs();
        $this->assertCount(1, $log);
        $this->assertStringContainsString('1 person has no time zone yet', $log->first()->summary);
        $this->assertSame(['timezone_unknown' => 1], $log->first()->meta['reasons'] ?? null);
    }

    public function test_the_same_wait_is_not_logged_again_within_the_hour(): void
    {
        $campaign = $this->runningCampaign();
        $this->enrolUnknownZone($campaign);

        app(VoiceCallScheduler::class)->dispatchForCampaign($campaign);
        app(VoiceCallScheduler::class)->dispatchForCampaign($campaign);

        $this->assertCount(1, $this->waitLogs());
    }

    public function test_a_campaign_with_nobody_waiting_logs_nothing(): void
    {
        $campaign = $this->runningCampaign();

        app(VoiceCallScheduler::class)->dispatchForCampaign($campaign);

        $this->assertCount(0, $this->waitLogs());
    }

    public function test_a_campaign_whose_agent_is_not_published_says_so(): void
    {
        $this->agent->forceFill(['status' => 'draft'])->save();
        $campaign = $this->runningCampaign();

        app(VoiceCallScheduler::class)->dispatchForCampaign($campaign);

        $log = $this->waitLogs();
        $this->assertCount(1, $log);
        $this->assertStringContainsString('voice agent or phone number is not ready', $log->first()->summary);
    }
}
