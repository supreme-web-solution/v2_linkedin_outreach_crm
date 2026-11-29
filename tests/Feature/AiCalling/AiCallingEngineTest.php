<?php

namespace Tests\Feature\AiCalling;

use App\Jobs\V2\PlaceVoiceCallJob;
use App\Models\User;
use App\Models\V2Organization;
use App\Models\VoiceAgent;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSuppression;
use App\Models\VoiceUsageLedger;
use App\V2\Voice\VoiceCallScheduler;
use App\V2\Voice\VoiceCampaignService;
use App\V2\Voice\VoiceContactImporter;
use App\V2\Voice\VoiceCredits;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiCallingEngineTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai_calling.retell.api_key', 'key_test');
        config()->set('ai_calling.kill_switch', false);
        config()->set('ai_calling.enabled', true);

        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'org-'.$this->user->id, 'status' => 'active']);
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'UTC')); // Wednesday
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function campaign(array $overrides = []): VoiceCampaign
    {
        $agent = VoiceAgent::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id,
            'name' => 'Sarah', 'business_name' => 'ABC', 'status' => 'published',
            'version' => 1, 'provider_agent_id' => 'agent_1',
        ]);
        $number = VoicePhoneNumber::query()->create(['organization_id' => $this->org->id, 'e164' => '+441234567890', 'status' => 'active']);

        return VoiceCampaign::query()->create(array_merge([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id,
            'agent_id' => $agent->id, 'phone_number_id' => $number->id,
            'name' => 'Test', 'status' => 'running', 'timezone' => 'UTC',
            'calling_hours_start' => '09:00', 'calling_hours_end' => '17:00',
            'calling_days' => [1, 2, 3, 4, 5], 'max_concurrent' => 2,
            'daily_call_limit' => 100, 'max_attempts' => 2, 'retry_interval_minutes' => 60,
        ], $overrides));
    }

    private function enrol(VoiceCampaign $campaign, array $contact = []): VoiceCampaignContact
    {
        static $n = 0;
        $n++;
        $c = VoiceContact::query()->create(array_merge([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id,
            'name' => 'Pat '.$n, 'phone_e164' => '+4477009000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'consent_status' => 'opted_in', 'consent_evidence' => 'Web form 2026-11-01',
        ], $contact));

        return VoiceCampaignContact::query()->create(['campaign_id' => $campaign->id, 'contact_id' => $c->id]);
    }

    public function test_a_contact_is_queued_and_job_dispatched_once(): void
    {
        Queue::fake();
        (new VoiceCredits)->grant($this->org->id, 100);
        $campaign = $this->campaign();
        $this->enrol($campaign);

        $r = app(VoiceCallScheduler::class)->dispatchDue();
        $again = app(VoiceCallScheduler::class)->dispatchDue();

        $this->assertSame(1, $r['queued']);
        $this->assertSame(0, $again['queued']); // already queued, no duplicate
        $this->assertSame(1, VoiceCallSession::query()->count());
        Queue::assertPushed(PlaceVoiceCallJob::class, 1);
    }

    public function test_no_consent_record_is_needed_but_a_recorded_refusal_still_blocks(): void
    {
        Queue::fake();
        (new VoiceCredits)->grant($this->org->id, 100);
        $campaign = $this->campaign();
        $noRecord = $this->enrol($campaign, ['consent_status' => 'unknown', 'consent_evidence' => null]);
        $refused = $this->enrol($campaign, ['consent_status' => 'revoked']);

        $r = app(VoiceCallScheduler::class)->dispatchDue();

        $this->assertSame(1, $r['queued']);
        $this->assertSame('queued', $noRecord->fresh()->status);
        $this->assertSame(['excluded', 'opted_out'], [$refused->fresh()->status, $refused->fresh()->skip_reason]);
    }

    public function test_someone_left_out_for_want_of_consent_can_be_added_again(): void
    {
        $campaign = $this->campaign();
        $cc = $this->enrol($campaign, ['consent_status' => 'unknown']);
        $cc->forceFill(['status' => 'excluded', 'skip_reason' => 'no_consent'])->save();

        $result = app(VoiceCampaignService::class)->addPeople($campaign, [$cc->contact_id]);

        $this->assertSame(1, $result['added']);
        $this->assertSame(['pending', null], [$cc->fresh()->status, $cc->fresh()->skip_reason]);
    }

    public function test_suppressed_and_do_not_call_contacts_are_blocked(): void
    {
        Queue::fake();
        (new VoiceCredits)->grant($this->org->id, 100);
        $campaign = $this->campaign();
        $dnc = $this->enrol($campaign, ['do_not_call' => true]);
        $sup = $this->enrol($campaign);
        VoiceSuppression::query()->create([
            'organization_id' => $this->org->id, 'phone_e164' => $sup->contact->phone_e164, 'reason' => 'opted_out',
        ]);

        app(VoiceCallScheduler::class)->dispatchDue();

        $this->assertSame('do_not_call', $dnc->fresh()->skip_reason);
        $this->assertSame('suppressed', $sup->fresh()->skip_reason);
        Queue::assertNothingPushed();
    }

    public function test_outside_calling_hours_defers_without_excluding(): void
    {
        Queue::fake();
        (new VoiceCredits)->grant($this->org->id, 100);
        $campaign = $this->campaign();
        // 10:00 UTC is 05:00 in New York: outside 09-17 local.
        $cc = $this->enrol($campaign, ['timezone' => 'America/New_York']);

        $r = app(VoiceCallScheduler::class)->dispatchDue();

        $this->assertSame(0, $r['queued']);
        $this->assertSame('pending', $cc->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_no_credits_or_kill_switch_stops_dialing(): void
    {
        Queue::fake();
        $campaign = $this->campaign();
        $this->enrol($campaign);

        $this->assertSame(0, app(VoiceCallScheduler::class)->dispatchDue()['queued']); // zero credits

        (new VoiceCredits)->grant($this->org->id, 100);
        config()->set('ai_calling.kill_switch', true);
        $this->assertSame(0, app(VoiceCallScheduler::class)->dispatchDue()['queued']);

        config()->set('ai_calling.kill_switch', false);
        $this->assertSame(1, app(VoiceCallScheduler::class)->dispatchDue()['queued']);
    }

    public function test_concurrency_limit_is_respected(): void
    {
        Queue::fake();
        (new VoiceCredits)->grant($this->org->id, 100);
        $campaign = $this->campaign(['max_concurrent' => 2]);
        foreach (range(1, 5) as $i) {
            $this->enrol($campaign);
        }

        $first = app(VoiceCallScheduler::class)->dispatchDue();
        $second = app(VoiceCallScheduler::class)->dispatchDue();

        $this->assertSame(2, $first['queued']);
        $this->assertSame(0, $second['queued']); // both slots still in flight
    }

    public function test_import_needs_a_country_code_and_never_switches_calling_back_on(): void
    {
        $import = fn (array $rows) => app(VoiceContactImporter::class)->import($this->user->id, $this->org->id, $rows);
        $result = $import([
            ['name' => 'A', 'phone' => '+44 7700 900111'],
            ['name' => 'B', 'phone' => '+44 7700 900222', 'consent_status' => 'Opted_Out'],
            ['name' => 'C', 'phone' => '07700 900333'],
        ]);

        $this->assertSame(2, $result['created']);
        $this->assertSame(1, $result['invalid']);
        $contact = fn (string $phone) => VoiceContact::query()->where('phone_e164', $phone)->firstOrFail();
        $this->assertFalse((bool) $contact('+447700900111')->do_not_call);
        $this->assertTrue((bool) $contact('+447700900222')->do_not_call);

        $import([['name' => 'B', 'phone' => '+44 7700 900222', 'consent_status' => 'opted_in']]);
        $this->assertTrue((bool) $contact('+447700900222')->do_not_call);
        $this->assertSame('revoked', $contact('+447700900222')->consent_status);
    }

    private function signed(array $payload, string $key = 'key_test', ?int $ts = null): array
    {
        $raw = json_encode($payload);
        $ts ??= (int) (microtime(true) * 1000);

        return [$raw, ['X-Retell-Signature' => "v={$ts},d=".hash_hmac('sha256', $raw.$ts, $key), 'Content-Type' => 'application/json']];
    }

    public function test_webhook_rejects_bad_signature(): void
    {
        [$raw] = $this->signed(['event' => 'call_ended', 'call' => ['call_id' => 'c1']]);

        $this->call('POST', '/api/v2/provider-events/retell', [], [], [], [
            'HTTP_X_RETELL_SIGNATURE' => 'v=1,d=deadbeef', 'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertStatus(401);
    }

    private function postSigned(array $payload)
    {
        [$raw, $headers] = $this->signed($payload);

        return $this->call('POST', '/api/v2/provider-events/retell', [], [], [], [
            'HTTP_X_RETELL_SIGNATURE' => $headers['X-Retell-Signature'], 'CONTENT_TYPE' => 'application/json',
        ], $raw);
    }

    public function test_opt_out_suppresses_number_and_is_idempotent_and_charges_once(): void
    {
        Queue::fake();
        (new VoiceCredits)->grant($this->org->id, 100);
        $campaign = $this->campaign();
        $cc = $this->enrol($campaign);
        $other = $this->enrol($campaign); // same contact enrolled elsewhere stays untouched
        $session = VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'campaign_id' => $campaign->id, 'campaign_contact_id' => $cc->id,
            'contact_id' => $cc->contact_id, 'agent_id' => $campaign->agent_id, 'agent_version' => 1,
            'idempotency_key' => 'k1', 'provider_call_id' => 'call_1', 'to_number' => $cc->contact->phone_e164,
            'from_number' => '+441234567890', 'status' => 'dialing',
        ]);
        $cc->forceFill(['status' => 'calling', 'attempts' => 1])->save();

        $ended = ['event' => 'call_ended', 'call' => [
            'call_id' => 'call_1', 'disconnection_reason' => 'user_hangup', 'duration_ms' => 61000,
            'start_timestamp' => 1000, 'end_timestamp' => 62000, 'transcript' => 'Agent: Hi', 'call_cost' => ['combined_cost' => 12.5],
        ]];
        $analyzed = ['event' => 'call_analyzed', 'call' => [
            'call_id' => 'call_1', 'disconnection_reason' => 'user_hangup',
            'call_analysis' => ['call_summary' => 'Asked to stop.', 'custom_analysis_data' => ['opted_out' => true, 'interested' => true]],
        ]];

        $this->postSigned($ended)->assertOk();
        $this->postSigned($ended)->assertOk()->assertJson(['duplicate' => true]);
        $this->postSigned($analyzed)->assertOk();

        $session->refresh();
        $this->assertSame('opted_out', $session->outcome); // opt-out beats interest
        $this->assertSame(61, $session->duration_seconds);
        $this->assertTrue(VoiceSuppression::query()->where('phone_e164', $session->to_number)->exists());
        $this->assertTrue($cc->contact->fresh()->do_not_call);
        $this->assertSame('excluded', $cc->fresh()->status);
        $this->assertSame(1, VoiceUsageLedger::query()->where('type', 'call_charge')->count());
        $this->assertLessThan(100, (new VoiceCredits)->balance($this->org->id));
        $this->assertSame('pending', $other->fresh()->status);
    }

    public function test_no_answer_schedules_retry_until_attempts_exhausted(): void
    {
        $campaign = $this->campaign(['max_attempts' => 2, 'retry_interval_minutes' => 60]);
        $cc = $this->enrol($campaign);
        $session = VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'campaign_id' => $campaign->id, 'campaign_contact_id' => $cc->id,
            'contact_id' => $cc->contact_id, 'agent_id' => $campaign->agent_id, 'idempotency_key' => 'k2',
            'provider_call_id' => 'call_2', 'to_number' => $cc->contact->phone_e164, 'status' => 'dialing',
        ]);
        $cc->forceFill(['status' => 'calling', 'attempts' => 1])->save();

        $this->postSigned(['event' => 'call_ended', 'call' => ['call_id' => 'call_2', 'disconnection_reason' => 'dial_no_answer', 'duration_ms' => 0]])->assertOk();

        $cc->refresh();
        $this->assertSame('no_answer', $session->fresh()->outcome);
        $this->assertSame('pending', $cc->status);
        $this->assertTrue($cc->next_attempt_at->isFuture());

        $cc->forceFill(['attempts' => 2, 'status' => 'calling'])->save();
        $s2 = VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'campaign_id' => $campaign->id, 'campaign_contact_id' => $cc->id,
            'contact_id' => $cc->contact_id, 'idempotency_key' => 'k3', 'provider_call_id' => 'call_3',
            'to_number' => $cc->contact->phone_e164, 'status' => 'dialing',
        ]);
        $this->postSigned(['event' => 'call_ended', 'call' => ['call_id' => 'call_3', 'disconnection_reason' => 'dial_no_answer']])->assertOk();
        $this->assertSame('completed', $cc->fresh()->status);
        $this->assertSame('no_answer', $s2->fresh()->outcome);
    }
}
