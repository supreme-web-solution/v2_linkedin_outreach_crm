<?php

namespace Tests\Feature\AiCalling;

use App\Jobs\V2\PlaceVoiceCallJob;
use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSuppression;
use App\V2\Voice\VoiceCallScheduler;
use App\V2\Voice\VoiceCampaignService;
use App\V2\Voice\VoiceCredits;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Stopping a campaign and starting it again, including calls caught half way. */
class AiCallingRestartTest extends TestCase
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
        config()->set('ai_calling.retell.api_key', 'key_test');
        config()->set('ai_calling.retell.base_url', 'https://api.retellai.com');
        config()->set('ai_calling.zernio.api_key', 'zk_test');
        config()->set('ai_calling.zernio.base_url', 'https://zernio.example.test');
        Http::preventStrayRequests();
        Http::fake([
            'zernio.example.test/v1/voice/calls/estimate*' => Http::response(['perMinuteUsd' => 0.02, 'trunk' => ['wouldBlock' => false]]),
            'api.retellai.com/v2/create-phone-call' => Http::sequence()->push(['call_id' => 'call_1'])->push(['call_id' => 'call_2'])->push(['call_id' => 'call_3']),
        ]);
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'UTC'));

        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'r-'.$this->user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();
        (new VoiceCredits)->grant($this->org->id, 100);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function agent(string $status = 'published'): VoiceAgent
    {
        return VoiceAgent::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Sarah', 'business_name' => 'ABC',
            'status' => $status, 'version' => 1, 'provider_agent_id' => 'agent_1',
        ]);
    }

    private function number(string $status = 'active'): VoicePhoneNumber
    {
        return VoicePhoneNumber::query()->create(['organization_id' => $this->org->id, 'e164' => '+44123456'.random_int(1000, 9999), 'status' => $status]);
    }

    private function campaign(array $values = []): VoiceCampaign
    {
        return VoiceCampaign::query()->create($values + [
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'agent_id' => $this->agent()->id,
            'phone_number_id' => $this->number()->id, 'name' => 'Spring', 'status' => 'running', 'timezone' => 'UTC',
            'calling_hours_start' => '09:00', 'calling_hours_end' => '17:00', 'calling_days' => [1, 2, 3, 4, 5],
            'max_concurrent' => 5, 'max_attempts' => 2, 'retry_interval_minutes' => 60, 'daily_call_limit' => 50,
        ]);
    }

    private function enrol(VoiceCampaign $campaign, string $suffix, array $values = []): VoiceCampaignContact
    {
        $contact = VoiceContact::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'P'.$suffix,
            'phone_e164' => '+4477009'.str_pad($suffix, 5, '0', STR_PAD_LEFT), 'consent_status' => 'opted_in', 'consent_evidence' => 'Form',
        ]);

        return VoiceCampaignContact::query()->create($values + ['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'pending', 'attempts' => 0]);
    }

    private function act(VoiceCampaign $campaign, string $action, array $extra = [])
    {
        return $this->actingAs($this->user)->post("/ai-calling/campaigns/{$campaign->id}/status", ['action' => $action] + $extra);
    }

    /** Runs the calls the scheduler queued, as the queue worker would. */
    private function dialQueued(): void
    {
        VoiceCallSession::query()->where('status', 'queued')->pluck('id')
            ->each(fn (int $id) => app()->call([new PlaceVoiceCallJob($id), 'handle']));
    }

    public function test_a_call_cancelled_by_stopping_is_made_after_the_restart(): void
    {
        Queue::fake();
        $campaign = $this->campaign();
        $cc = $this->enrol($campaign, '1');
        app(VoiceCallScheduler::class)->dispatchDue();

        $this->act($campaign, 'stop')->assertSessionHas('success');
        $this->dialQueued();

        $this->assertSame('skipped', VoiceCallSession::query()->sole()->status);
        $this->assertSame(['pending', 0], [$cc->fresh()->status, $cc->fresh()->attempts]);
        Http::assertNothingSent();

        $this->act($campaign, 'restart')->assertSessionHas('success', 'Campaign restarted.');
        $this->assertSame(1, app(VoiceCallScheduler::class)->dispatchDue()['queued']);
        $this->dialQueued();

        $this->assertSame(['calling', 1], [$cc->fresh()->status, $cc->fresh()->attempts]);
        $this->assertSame(["vcc{$cc->id}-a1", "vcc{$cc->id}-a1-r1"], VoiceCallSession::query()->orderBy('id')->pluck('idempotency_key')->all());
        // The cancelled one is history, not a call that was made.
        $this->actingAs($this->user)->get('/ai-calling/campaigns')->assertInertia(fn ($p) => $p->where('campaigns.data.0.calls_total', 1));
    }

    public function test_stopping_twice_in_a_row_still_leaves_the_person_callable(): void
    {
        Queue::fake();
        $campaign = $this->campaign();
        $cc = $this->enrol($campaign, '1');

        foreach ([1, 2] as $round) {
            app(VoiceCallScheduler::class)->dispatchDue();
            $this->act($campaign, 'stop');
            $this->dialQueued();
            $this->act($campaign, 'restart');
        }
        app(VoiceCallScheduler::class)->dispatchDue();
        $this->dialQueued();

        $this->assertSame('calling', $cc->fresh()->status);
        $this->assertSame(3, VoiceCallSession::query()->count());
    }

    public function test_restart_calls_only_the_people_still_waiting(): void
    {
        Queue::fake();
        $campaign = $this->campaign(['status' => 'stopped']);
        $done = $this->enrol($campaign, '1', ['status' => 'completed', 'attempts' => 1]);
        $gaveUp = $this->enrol($campaign, '2', ['status' => 'failed', 'attempts' => 2]);
        $optedOut = $this->enrol($campaign, '3', ['status' => 'excluded', 'skip_reason' => 'opted_out', 'attempts' => 1]);
        $waiting = $this->enrol($campaign, '4');
        $retryLater = $this->enrol($campaign, '5', ['attempts' => 1, 'next_attempt_at' => now()->addHour()]);
        $askedSince = $this->enrol($campaign, '6');
        VoiceSuppression::query()->create(['organization_id' => $this->org->id, 'phone_e164' => $askedSince->contact->phone_e164, 'reason' => 'opted_out']);

        $this->act($campaign, 'restart')->assertSessionHas('success');
        $this->assertSame(1, app(VoiceCallScheduler::class)->dispatchDue()['queued']);

        $this->assertSame([$waiting->id], VoiceCallSession::query()->pluck('campaign_contact_id')->all());
        $this->assertSame(['completed', 'failed', 'excluded'], [$done->fresh()->status, $gaveUp->fresh()->status, $optedOut->fresh()->status]);
        $this->assertSame('excluded', $askedSince->fresh()->status);
        $this->assertSame(['pending', 1], [$retryLater->fresh()->status, $retryLater->fresh()->attempts]);

        // The retry happens when it is due, with the attempts already used still counted.
        Carbon::setTestNow(now()->addMinutes(61));
        app(VoiceCallScheduler::class)->dispatchDue();
        $this->assertSame(2, VoiceCallSession::query()->where('campaign_contact_id', $retryLater->id)->sole()->attempt_number);
    }

    public function test_a_restart_needs_someone_left_to_call(): void
    {
        $campaign = $this->campaign(['status' => 'stopped']);
        $this->act($campaign, 'restart')->assertSessionHas('error', 'Add people to call.');

        $this->enrol($campaign, '1', ['status' => 'completed', 'attempts' => 1]);
        $this->act($campaign, 'restart')->assertSessionHas('error', 'Nobody is left to call. Add more people first.');
        $this->assertSame('stopped', $campaign->fresh()->status);

        $this->enrol($campaign, '2');
        $this->act($campaign, 'restart')->assertSessionHas('success');
        $this->assertSame('running', $campaign->fresh()->status);
    }

    public function test_a_deleted_agent_or_lost_number_can_be_replaced_when_restarting(): void
    {
        $campaign = $this->campaign([
            'status' => 'stopped', 'agent_id' => $this->agent(VoiceAgent::STATUS_DELETED)->id, 'phone_number_id' => $this->number('released')->id,
        ]);
        $this->enrol($campaign, '1');

        $this->act($campaign, 'restart')->assertSessionHas('error', 'This voice agent was deleted. Choose another one.');

        $agent = $this->agent();
        $this->act($campaign, 'restart', ['agent_id' => $agent->id])->assertSessionHas('error', 'Connect an active phone number.');
        $this->assertNotSame($agent->id, $campaign->fresh()->agent_id); // nothing is changed by a refused restart

        $number = $this->number();
        $this->act($campaign, 'restart', ['agent_id' => $agent->id, 'phone_number_id' => $number->id])->assertSessionHas('success');

        $this->assertSame([$agent->id, $number->id, 'running'], [$campaign->fresh()->agent_id, $campaign->fresh()->phone_number_id, $campaign->fresh()->status]);
    }

    public function test_restarting_does_not_swap_a_working_agent_or_use_another_workspaces(): void
    {
        $campaign = $this->campaign(['status' => 'stopped']);
        $this->enrol($campaign, '1');
        $original = $campaign->agent_id;

        $this->act($campaign, 'restart', ['agent_id' => $this->agent()->id])->assertSessionHas('success');
        $this->assertSame($original, $campaign->fresh()->agent_id);

        $campaign->fresh()->forceFill(['status' => 'stopped', 'agent_id' => $this->agent(VoiceAgent::STATUS_DELETED)->id])->save();
        $other = V2Organization::query()->create(['name' => 'Other', 'slug' => 'other-'.$this->user->id, 'status' => 'active']);
        $theirs = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $other->id, 'name' => 'X', 'business_name' => 'X', 'status' => 'published']);

        $this->act($campaign, 'restart', ['agent_id' => $theirs->id])->assertNotFound();
        $this->assertSame('stopped', $campaign->fresh()->status);
    }

    public function test_actions_only_apply_to_the_status_they_belong_to(): void
    {
        $campaign = $this->campaign(['status' => 'stopped']);
        $this->enrol($campaign, '1');

        foreach (['start', 'resume', 'pause', 'stop'] as $action) {
            $this->act($campaign, $action)->assertSessionHas('error');
            $this->assertSame('stopped', $campaign->fresh()->status, $action);
        }

        $this->act($campaign, 'restart')->assertSessionHas('success');
        $this->act($campaign, 'restart')->assertSessionHas('error', 'This campaign is already running.');
    }

    public function test_soci_cannot_pause_or_start_a_stopped_campaign_back_to_life(): void
    {
        $campaign = $this->campaign(['status' => 'stopped']);
        $this->enrol($campaign, '1');
        $service = app(VoiceCampaignService::class);

        $this->assertFalse($service->setStatus($campaign, 'pause', $this->user, 'soci')['ok']);
        $this->assertFalse($service->setStatus($campaign, 'start', $this->user, 'soci')['ok']);
        $this->assertSame('stopped', $campaign->fresh()->status);
    }

    public function test_the_daily_limit_allows_exactly_that_many_calls(): void
    {
        Queue::fake();
        $campaign = $this->campaign(['daily_call_limit' => 2]);
        foreach (['1', '2', '3'] as $i) {
            $this->enrol($campaign, $i);
        }

        $this->assertSame(2, app(VoiceCallScheduler::class)->dispatchDue()['queued']);
        $this->dialQueued();

        $this->assertSame(2, VoiceCallSession::query()->where('status', 'dialing')->count());
    }

    public function test_calls_cancelled_before_dialing_do_not_use_up_the_daily_limit(): void
    {
        Queue::fake();
        $campaign = $this->campaign(['daily_call_limit' => 1]);
        $this->enrol($campaign, '1');
        app(VoiceCallScheduler::class)->dispatchDue();
        $this->act($campaign, 'stop');
        $this->dialQueued();
        $this->act($campaign, 'restart');

        $this->assertSame(1, app(VoiceCallScheduler::class)->dispatchDue()['queued']);
        $this->dialQueued();

        $this->assertSame(1, VoiceCallSession::query()->where('status', 'dialing')->count());
    }
}
