<?php

namespace Tests\Feature\AiCalling;

use App\Models\Audience;
use App\Models\AudienceList;
use App\Models\SnLead;
use App\Models\SnLeadList;
use App\Models\User;
use App\Models\V2LeadContactOverlay;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\V2OutreachImportLead;
use App\Models\V2OutreachImportList;
use App\Models\VoiceAgent;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSetting;
use App\Models\VoiceSuppression;
use App\V2\Voice\VoiceCredits;
use App\V2\Voice\VoiceOutcomeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Choosing who a campaign calls from the app's lead lists, and test calls. */
class AiCallingPeopleTest extends TestCase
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
        // Nothing here may reach a real service.
        Http::preventStrayRequests();

        [$this->user, $this->org] = $this->member('Owner');
    }

    /** @return array{User, V2Organization} */
    private function member(string $name): array
    {
        $user = User::factory()->create(['name' => $name]);
        $org = V2Organization::query()->create(['name' => $name, 'slug' => 'o-'.$user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $user->forceFill(['current_organization_id' => $org->id])->save();

        return [$user, $org];
    }

    private function audienceList(User $user, string $id = 'aud-1'): void
    {
        Audience::query()->forceCreate(['user_id' => $user->id, 'audience_id' => $id, 'audience_name' => 'Founders']);
        $row = fn (array $values) => AudienceList::query()->create(['audience_id' => $id] + $values);
        $row(['con_first_name' => 'Ada', 'con_last_name' => 'Obi', 'con_company_name' => 'Acme', 'con_phone' => '+44 (0)7700 900111']);
        $row(['con_first_name' => 'Ben', 'con_phone' => '07700 900222']);
        $row(['con_first_name' => 'Cy', 'con_public_identifier' => 'Cy-Found-Later']);
        $row(['con_first_name' => 'Dee']);
        V2LeadContactOverlay::query()->create(['user_id' => $user->id, 'linkedin_key' => 'cy-found-later', 'phone' => '+1 (415) 555-0133']);
    }

    private function otherLists(User $user): void
    {
        SnLeadList::query()->forceCreate(['user_id' => $user->id, 'name' => 'Navigator', 'list_hash' => 'sn-1']);
        SnLead::query()->create(['sn_list_id' => 'sn-1', 'first_name' => 'Sam', 'phone' => '0044 7700 900333']);

        $import = V2OutreachImportList::query()->forceCreate(['user_id' => $user->id, 'name' => 'IG: bakers', 'list_hash' => 'csv-1']);
        V2OutreachImportLead::query()->create(['import_list_id' => $import->id, 'full_name' => 'Ivy', 'phone' => '+447700900444']);
        // The same person as Ada, found a second way.
        V2OutreachImportLead::query()->create(['import_list_id' => $import->id, 'full_name' => 'Ada O', 'phone' => '+447700900111']);
    }

    private function campaign(string $status = 'draft'): VoiceCampaign
    {
        return VoiceCampaign::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'agent_id' => $this->agent()->id,
            'phone_number_id' => $this->number()->id, 'name' => 'Spring', 'status' => $status, 'timezone' => 'UTC',
            'calling_hours_start' => '09:00', 'calling_hours_end' => '17:00', 'calling_days' => [1, 2, 3, 4, 5],
        ]);
    }

    private function agent(array $values = []): VoiceAgent
    {
        return VoiceAgent::query()->create($values + [
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Sarah',
            'business_name' => 'ABC', 'status' => 'published', 'version' => 1, 'provider_agent_id' => 'agent_1',
        ]);
    }

    private function number(): VoicePhoneNumber
    {
        return VoicePhoneNumber::query()->firstOrCreate(['e164' => '+441234567890'], ['organization_id' => $this->org->id, 'status' => 'active']);
    }

    /** @return array<string, mixed> */
    private function choice(array $overrides = []): array
    {
        return $overrides + [
            'lists' => [['list_id' => 'aud-1', 'src' => 'aud', 'select_all' => true, 'lead_ids' => []]],
            'consent_status' => 'opted_in',
            'consent_evidence' => 'Website form, March 2026',
            'consent_confirmed' => true,
        ];
    }

    public function test_lead_lists_show_how_many_can_be_called_and_only_the_users_own(): void
    {
        $this->audienceList($this->user);
        $this->otherLists($this->user);
        [$stranger] = $this->member('Stranger');
        $this->audienceList($stranger, 'aud-other');

        $lists = collect($this->actingAs($this->user)->getJson('/ai-calling/lead-lists')->assertOk()->json('lists'))->keyBy('list_id');

        $this->assertEqualsCanonicalizing(['aud-1', 'sn-1', 'csv-1'], $lists->keys()->all());
        $this->assertSame(['total' => 4, 'ready' => 2, 'no_code' => 1], collect($lists['aud-1'])->only(['total', 'ready', 'no_code'])->all());
        $this->assertSame(1, $lists['sn-1']['ready']);
        $this->assertSame('Instagram', $lists['csv-1']['source']);
        $this->assertSame(2, $lists['csv-1']['ready']);

        $people = collect($this->actingAs($this->user)->getJson('/ai-calling/lead-lists/people?list_id=aud-1&src=aud')->assertOk()->json('people'))->keyBy('name');
        $this->assertSame(['Ada Obi', 'Ben', 'Cy'], $people->keys()->sort()->values()->all());
        $this->assertSame('+447700900111', $people['Ada Obi']['number']);
        $this->assertSame('+14155550133', $people['Cy']['number']);
        $this->assertFalse($people['Ben']['ready']);

        $this->actingAs($this->user)->getJson('/ai-calling/lead-lists/people?list_id=aud-other&src=aud')->assertNotFound();
        $this->actingAs($this->user)->post('/ai-calling/campaigns/'.$this->campaign()->id.'/leads', $this->choice([
            'lists' => [['list_id' => 'aud-other', 'src' => 'aud', 'select_all' => true]],
        ]))->assertNotFound();
        $this->assertSame(0, VoiceContact::query()->count());
    }

    public function test_people_are_added_only_with_a_record_of_consent(): void
    {
        $this->audienceList($this->user);
        $campaign = $this->campaign();
        $url = "/ai-calling/campaigns/{$campaign->id}/leads";

        $this->actingAs($this->user)->post($url, $this->choice(['consent_status' => '', 'consent_evidence' => '', 'consent_confirmed' => false]))
            ->assertSessionHasErrors(['consent_status', 'consent_evidence', 'consent_confirmed']);
        $this->actingAs($this->user)->post($url, $this->choice(['consent_status' => 'unknown']))->assertSessionHasErrors('consent_status');
        $this->assertSame(0, VoiceContact::query()->count());

        $this->actingAs($this->user)->post($url, $this->choice())->assertSessionHasNoErrors()
            ->assertSessionHas('success', '2 people added. 1 person skipped: no country code on the number.');

        $ada = VoiceContact::query()->where('phone_e164', '+447700900111')->firstOrFail();
        $this->assertSame('Ada Obi', $ada->name);
        $this->assertSame('Acme', $ada->company);
        $this->assertSame('opted_in', $ada->consent_status);
        $this->assertSame('Website form, March 2026', $ada->consent_evidence);
        $this->assertSame('Confirmed by Owner', $ada->consent_source);
        $this->assertSame(1, $ada->consentEvents()->count());
        $this->assertSame(2, VoiceCampaignContact::query()->where('campaign_id', $campaign->id)->where('status', 'pending')->count());

        $this->actingAs($this->user)->post($url, $this->choice())
            ->assertSessionHas('success', '0 people added. 2 people already on the list. 1 person skipped: no country code on the number.');
        $this->assertSame(2, VoiceCampaignContact::query()->count());
    }

    public function test_chosen_people_are_added_once_and_do_not_call_is_respected(): void
    {
        $this->audienceList($this->user);
        $this->otherLists($this->user);
        $campaign = $this->campaign();
        VoiceSuppression::query()->create(['organization_id' => $this->org->id, 'phone_e164' => '+447700900444', 'reason' => 'opted_out']);
        $ada = AudienceList::query()->where('con_first_name', 'Ada')->value('id');

        $this->actingAs($this->user)->post("/ai-calling/campaigns/{$campaign->id}/leads", $this->choice(['lists' => [
            ['list_id' => 'aud-1', 'src' => 'aud', 'select_all' => false, 'lead_ids' => [$ada]],
            ['list_id' => 'csv-1', 'src' => 'csv', 'select_all' => true],
        ]]))->assertSessionHasNoErrors()->assertSessionHas('success', '1 person added. 1 person left off: they asked not to be called.');

        $this->assertSame(['+447700900111'], VoiceCampaignContact::query()->with('contact')->get()->pluck('contact.phone_e164')->all());
    }

    public function test_campaign_can_be_created_with_people_and_is_not_created_when_the_choice_is_incomplete(): void
    {
        $this->audienceList($this->user);
        $form = [
            'name' => 'Founders', 'agent_id' => $this->agent()->id, 'phone_number_id' => $this->number()->id,
            'objective' => 'lead_qualification', 'timezone' => 'Africa/Lagos', 'calling_hours_start' => '09:00', 'calling_hours_end' => '17:00',
            'calling_days' => [1, 2], 'max_concurrent' => 1, 'daily_call_limit' => 10, 'max_attempts' => 2,
            'retry_interval_minutes' => 60, 'max_call_seconds' => 300,
        ];

        $this->actingAs($this->user)->post('/ai-calling/campaigns', $form + $this->choice(['consent_confirmed' => false]))
            ->assertSessionHasErrors('consent_confirmed');
        $this->assertSame(0, VoiceCampaign::query()->count());

        $this->actingAs($this->user)->post('/ai-calling/campaigns', $form + $this->choice())->assertSessionHasNoErrors();
        $this->assertSame(2, VoiceCampaign::query()->firstOrFail()->campaignContacts()->count());

        // Without people the form still works, and consent is not asked for.
        $this->actingAs($this->user)->post('/ai-calling/campaigns', ['name' => 'Empty', 'lists' => [], 'consent_status' => '', 'consent_confirmed' => false] + $form)
            ->assertSessionHasNoErrors();
        $this->assertSame(2, VoiceCampaign::query()->count());
    }

    public function test_people_cannot_be_added_to_a_stopped_campaign(): void
    {
        $this->audienceList($this->user);
        $campaign = $this->campaign('stopped');

        $this->actingAs($this->user)->post("/ai-calling/campaigns/{$campaign->id}/leads", $this->choice())->assertSessionHas('error');
        $this->assertSame(0, VoiceCampaignContact::query()->count());
    }

    /** @param array<string, mixed> $overrides */
    private function placeTestCall(array $overrides = [], ?VoiceAgent $agent = null)
    {
        $agent ??= VoiceAgent::query()->first() ?? $this->agent();

        return $this->actingAs($this->user)->postJson('/ai-calling/test-calls', $overrides + [
            'agent_id' => $agent->id, 'phone_number_id' => $this->number()->id,
            'to' => '+44 7700 900999', 'name' => 'Vic', 'confirmed' => true,
        ]);
    }

    private function fakeCarrier(bool $blocked = false): void
    {
        Http::fake([
            'zernio.example.test/v1/voice/calls/estimate*' => Http::response(['perMinuteUsd' => 0.02, 'trunk' => ['wouldBlock' => $blocked]]),
            'api.retellai.com/v2/create-phone-call' => Http::sequence()->push(['call_id' => 'call_1'])->push(['call_id' => 'call_2'])->push(['call_id' => 'call_3'])
                ->push(['call_id' => 'call_4'])->push(['call_id' => 'call_5'])->push(['call_id' => 'call_6']),
        ]);
    }

    public function test_a_test_call_is_placed_at_once_and_logged_like_any_call(): void
    {
        Mail::fake();
        $this->fakeCarrier();
        (new VoiceCredits)->grant($this->org->id, 100);

        $id = $this->placeTestCall()->assertOk()->assertJson(['status' => 'dialing', 'complete' => false])->json('id');

        $session = VoiceCallSession::query()->findOrFail($id);
        $this->assertTrue($session->isTest());
        $this->assertSame('+447700900999', $session->to_number);
        $this->assertSame($this->user->id, $session->ownerId());
        $this->assertNull($session->campaign_id);
        $this->assertSame(0, VoiceContact::query()->count());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v2/create-phone-call')
            && $r['to_number'] === '+447700900999'
            && $r['retell_llm_dynamic_variables']['contact_name'] === 'Vic'
            && $r['metadata']['session_id'] === $id);

        // The result is recorded and charged as for any call.
        $outcomes = app(VoiceOutcomeService::class);
        $call = ['call_id' => 'call_1', 'duration_ms' => 61000, 'transcript' => "Agent: Hi\nUser: Hello", 'disconnection_reason' => 'user_hangup'];
        $outcomes->handle(['event' => 'call_ended', 'call_id' => 'call_1', 'call' => $call]);
        $outcomes->handle(['event' => 'call_analyzed', 'call_id' => 'call_1', 'call' => $call + [
            'call_analysis' => ['call_summary' => 'Keen to meet.', 'custom_analysis_data' => ['interested' => true, 'interest_score' => 80]],
        ]]);

        $session->refresh();
        $this->assertSame('interested', $session->outcome);
        $this->assertLessThan(100, (new VoiceCredits)->balance($this->org->id));
        $this->assertArrayHasKey('owner_alert', (array) $session->followups);

        $this->actingAs($this->user)->getJson("/ai-calling/test-calls/{$id}")->assertOk()->assertJson(['complete' => true, 'summary' => 'Keen to meet.']);
        $this->actingAs($this->user)->get('/ai-calling/history')->assertOk()->assertInertia(fn ($p) => $p
            ->where('sessions.data.0.is_test', true)->where('sessions.data.0.contact', '+447700900999'));

        [$stranger] = $this->member('Stranger');
        $this->actingAs($stranger)->getJson("/ai-calling/test-calls/{$id}")->assertNotFound();
    }

    public function test_a_test_call_needs_a_full_number_confirmation_and_a_published_agent(): void
    {
        Http::fake();
        (new VoiceCredits)->grant($this->org->id, 100);

        $this->placeTestCall(['confirmed' => false])->assertStatus(422)->assertJsonValidationErrors('confirmed');
        $this->placeTestCall(['to' => '07700900999'])->assertStatus(422)->assertJsonValidationErrors('to');
        $this->placeTestCall([], $this->agent(['status' => 'draft']))->assertStatus(422)->assertJson(['message' => 'Publish this voice agent first.']);
        $this->placeTestCall(['to' => '+441234567890'])->assertStatus(422);

        $this->assertSame(0, VoiceCallSession::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_test_call_respects_stops_opt_outs_and_credits(): void
    {
        Http::fake();

        $this->placeTestCall()->assertStatus(422)->assertJson(['message' => 'You are out of calling credits.']);
        (new VoiceCredits)->grant($this->org->id, 100);

        VoiceSetting::query()->create(['organization_id' => $this->org->id, 'kill_switch' => true]);
        $this->placeTestCall()->assertStatus(422)->assertJson(['message' => 'The emergency stop is on. Release it first.']);
        VoiceSetting::query()->delete();

        VoiceSuppression::query()->create(['organization_id' => $this->org->id, 'phone_e164' => '+447700900999', 'reason' => 'opted_out', 'source' => 'ai_call']);
        $this->placeTestCall()->assertStatus(422)->assertJson(['message' => 'This number asked not to be called.']);

        $this->assertSame(0, VoiceCallSession::query()->count());
        Http::assertNothingSent();
    }

    public function test_an_opt_out_on_a_test_call_blocks_campaigns_but_not_the_next_test(): void
    {
        $this->fakeCarrier();
        (new VoiceCredits)->grant($this->org->id, 100);
        $this->placeTestCall()->assertOk();

        app(VoiceOutcomeService::class)->handle(['event' => 'call_ended', 'call_id' => 'call_1', 'call' => ['call_id' => 'call_1', 'duration_ms' => 5000]]);
        app(VoiceOutcomeService::class)->handle(['event' => 'call_analyzed', 'call_id' => 'call_1', 'call' => [
            'call_id' => 'call_1', 'call_analysis' => ['call_summary' => 'Asked to stop.', 'custom_analysis_data' => ['opted_out' => true]],
        ]]);

        $this->assertDatabaseHas('voice_suppressions', ['phone_e164' => '+447700900999', 'source' => 'ai_test_call']);
        $this->placeTestCall()->assertOk();
    }

    public function test_test_calls_are_one_at_a_time_and_limited_per_hour(): void
    {
        $this->fakeCarrier();
        (new VoiceCredits)->grant($this->org->id, 100);

        $this->placeTestCall()->assertOk();
        $this->placeTestCall()->assertStatus(422)->assertJson(['message' => 'A test call is still in progress. End it or wait for it to finish.']);

        for ($i = 0; $i < 4; $i++) {
            VoiceCallSession::query()->update(['status' => 'ended']);
            $this->placeTestCall()->assertOk();
        }
        VoiceCallSession::query()->update(['status' => 'ended']);
        $this->placeTestCall()->assertStatus(422)->assertJson(['message' => 'You have made 5 test calls in the last hour. Please try again later.']);
    }

    /** The call service as it behaves around a hang-up: the call is "ongoing" until stopped. */
    private function fakeHangUp(int $stopStatus = 204, string $afterStop = 'ongoing'): void
    {
        $stopped = false;
        Http::fake([
            'zernio.example.test/*' => Http::response(['perMinuteUsd' => 0.02]),
            'api.retellai.com/v2/create-phone-call' => Http::sequence()->push(['call_id' => 'call_1'])->push(['call_id' => 'call_2']),
            'api.retellai.com/v2/stop-call/*' => function () use (&$stopped, $stopStatus) {
                $stopped = true;

                return Http::response('', $stopStatus);
            },
            'api.retellai.com/v2/get-call/*' => function () use (&$stopped, $afterStop) {
                $status = $stopped ? $afterStop : 'ongoing';

                return Http::response(['call_id' => 'call_1', 'call_status' => $status] + ($status === 'ongoing' ? [] : ['duration_ms' => 0, 'disconnection_reason' => 'manual_stopped']));
            },
        ]);
    }

    public function test_a_test_call_can_be_ended_and_the_line_is_free_at_once(): void
    {
        $this->fakeHangUp();
        (new VoiceCredits)->grant($this->org->id, 100);
        $id = $this->placeTestCall()->json('id');

        $this->actingAs($this->user)->getJson('/ai-calling/test-calls/active')->assertOk()
            ->assertJson(['call' => ['id' => $id, 'to' => '+447700900999', 'status' => 'ongoing']]);

        // The result is not in yet, so the window keeps asking for it.
        $this->actingAs($this->user)->postJson("/ai-calling/test-calls/{$id}/end")->assertOk()
            ->assertJson(['status' => 'ended', 'complete' => false]);

        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v2/stop-call/call_1') && $r->body() === '');
        $this->actingAs($this->user)->getJson('/ai-calling/test-calls/active')->assertOk()->assertJson(['call' => null]);
        $this->assertDatabaseHas('voice_audit_logs', ['action' => 'test_call_ended']);
        $this->placeTestCall()->assertOk();
    }

    public function test_ending_a_call_nobody_answered_finishes_it(): void
    {
        $this->fakeHangUp(afterStop: 'not_connected');
        (new VoiceCredits)->grant($this->org->id, 100);
        $id = $this->placeTestCall()->json('id');

        $this->actingAs($this->user)->postJson("/ai-calling/test-calls/{$id}/end")->assertOk()
            ->assertJson(['status' => 'ended', 'outcome' => 'no_answer', 'complete' => true]);
        $this->assertSame(100.0, (new VoiceCredits)->balance($this->org->id));
    }

    public function test_a_hang_up_that_fails_is_explained_and_the_call_stays_open(): void
    {
        $this->fakeHangUp(stopStatus: 500);
        (new VoiceCredits)->grant($this->org->id, 100);
        $id = $this->placeTestCall()->json('id');

        $this->actingAs($this->user)->postJson("/ai-calling/test-calls/{$id}/end")->assertStatus(422)
            ->assertJson(['message' => 'We could not end the call from here. Please hang up on your phone.']);
        $this->assertSame('ongoing', VoiceCallSession::query()->findOrFail($id)->status);

        [$stranger] = $this->member('Stranger');
        $this->actingAs($stranger)->postJson("/ai-calling/test-calls/{$id}/end")->assertNotFound();
        $this->actingAs($stranger)->getJson('/ai-calling/test-calls/active')->assertOk()->assertJson(['call' => null]);
    }

    public function test_a_call_still_ringing_cannot_be_ended_yet_and_the_reason_is_plain(): void
    {
        // So the call's age comes out in whole seconds.
        $this->freezeSecond();
        Http::fake([
            'zernio.example.test/*' => Http::response(['perMinuteUsd' => 0.02]),
            'api.retellai.com/v2/create-phone-call' => Http::response(['call_id' => 'call_1']),
            'api.retellai.com/v2/stop-call/*' => Http::response(['status' => 'error', 'message' => 'Can only stop an ongoing call.'], 400),
            'api.retellai.com/v2/get-call/*' => Http::response(['call_id' => 'call_1', 'call_status' => 'registered']),
        ]);
        (new VoiceCredits)->grant($this->org->id, 100);
        $id = $this->placeTestCall()->assertJson(['age_seconds' => 0])->json('id');

        $this->actingAs($this->user)->postJson("/ai-calling/test-calls/{$id}/end")->assertStatus(422)
            ->assertJson(['message' => 'The call has not been answered yet. Decline it on your phone, or end it here once you answer.']);

        $this->assertSame('dialing', VoiceCallSession::query()->findOrFail($id)->status);
        // Expected while ringing, so it is not logged as a fault.
        $this->assertDatabaseMissing('voice_audit_logs', ['action' => 'call_end_failed']);

        $this->travel(7)->seconds();
        $this->actingAs($this->user)->getJson('/ai-calling/test-calls/active')->assertOk()->assertJson(['call' => ['age_seconds' => 7]]);
    }

    public function test_a_call_that_ended_by_itself_does_not_block_the_next_one(): void
    {
        $this->fakeCarrier();
        (new VoiceCredits)->grant($this->org->id, 100);
        $this->placeTestCall()->assertOk();
        // Nothing was pushed to us, but asking shows it is over.
        Http::fake(['api.retellai.com/v2/get-call/call_1' => Http::response(['call_id' => 'call_1', 'call_status' => 'ended', 'duration_ms' => 30000])]);

        $this->placeTestCall()->assertOk();
    }

    public function test_a_blocked_country_is_logged_and_explained(): void
    {
        $this->fakeCarrier(blocked: true);
        (new VoiceCredits)->grant($this->org->id, 100);

        $this->placeTestCall()->assertStatus(422)->assertJson(['message' => 'Calls to that country are not enabled yet. Contact support to turn them on.']);

        $this->assertDatabaseHas('voice_call_sessions', ['status' => 'skipped', 'outcome' => 'failed', 'error' => 'destination_not_allowed']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'create-phone-call'));
    }

    public function test_a_failed_test_call_is_logged_without_showing_provider_errors(): void
    {
        Http::fake([
            'zernio.example.test/*' => Http::response(['perMinuteUsd' => 0.02]),
            'api.retellai.com/*' => Http::response(['message' => 'Retell exploded'], 500),
        ]);
        (new VoiceCredits)->grant($this->org->id, 100);

        $message = $this->placeTestCall()->assertStatus(422)->json('message');

        $this->assertSame('The call could not be placed right now. Please try again, or contact support.', $message);
        $this->assertDatabaseHas('voice_call_sessions', ['status' => 'failed', 'outcome' => 'failed']);
    }
}
