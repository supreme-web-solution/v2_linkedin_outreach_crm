<?php

namespace Tests\Feature\AiCalling;

use App\Http\Controllers\V2\RetellToolsController;
use App\Mail\VoiceFollowUpMail;
use App\Models\User;
use App\Models\V2Call;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
use App\Models\VoiceAppointment;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\V2\Services\CallCalendarService;
use App\V2\Voice\VoiceFollowUpService;
use App\V2\Voice\VoiceOutcomeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

class AiCallingBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private VoiceCallSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai_calling.retell.api_key', 'key_test');

        $this->owner = User::factory()->create();
        $org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'o-'.$this->owner->id, 'status' => 'active']);
        $agent = VoiceAgent::query()->create(['user_id' => $this->owner->id, 'organization_id' => $org->id, 'name' => 'Sarah', 'business_name' => 'ABC', 'status' => 'published', 'version' => 1]);
        $number = VoicePhoneNumber::query()->create(['organization_id' => $org->id, 'e164' => '+441234567890', 'status' => 'active']);
        $campaign = VoiceCampaign::query()->create(['user_id' => $this->owner->id, 'organization_id' => $org->id, 'agent_id' => $agent->id, 'phone_number_id' => $number->id, 'name' => 'C', 'status' => 'running']);
        $contact = VoiceContact::query()->create(['user_id' => $this->owner->id, 'organization_id' => $org->id, 'name' => 'Pat', 'phone_e164' => '+447700900123', 'consent_status' => 'opted_in', 'consent_evidence' => 'Form']);
        $cc = VoiceCampaignContact::query()->create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'calling', 'attempts' => 1]);
        $this->session = VoiceCallSession::query()->create([
            'organization_id' => $org->id, 'campaign_id' => $campaign->id, 'campaign_contact_id' => $cc->id, 'contact_id' => $contact->id,
            'agent_id' => $agent->id, 'agent_version' => 1, 'idempotency_key' => 'b1', 'provider_call_id' => 'call_b1',
            'to_number' => $contact->phone_e164, 'status' => 'ongoing',
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function mockCalendar(bool $confirmEvent): void
    {
        $slotStart = now()->addDays(2)->startOfHour()->toIso8601String();
        $mock = Mockery::mock(CallCalendarService::class);
        $mock->shouldReceive('isAvailable')->andReturn(true);
        $mock->shouldReceive('availableSlotsForUser')->andReturn([
            ['start' => $slotStart, 'end' => $slotStart, 'label' => 'Fri 10:00'],
            ['start' => now()->addDays(3)->startOfHour()->toIso8601String(), 'end' => $slotStart, 'label' => 'Sat 10:00'],
        ]);
        $mock->shouldReceive('bookCallAt')->andReturnUsing(function (V2Call $call, $user, $start) use ($confirmEvent) {
            $call->forceFill([
                'status' => 'booked', 'scheduled_call_at' => $start,
                'meta' => array_merge((array) $call->meta, $confirmEvent ? ['calendar_event_id' => 'evt_1', 'meeting_url' => 'https://meet.example/x'] : []),
            ])->save();

            return $call->fresh();
        });
        $this->app->instance(CallCalendarService::class, $mock);
        $this->slotStart = $slotStart;
    }

    private string $slotStart = '';

    private function tool(string $tool, array $args = [], ?string $token = null)
    {
        return $this->postJson('/api/v2/provider-events/retell-tools/'.$tool, ['call' => ['call_id' => 'call_b1'], 'args' => $args], [
            'X-Socifusion-Tool-Token' => $token ?? RetellToolsController::token(),
        ]);
    }

    public function test_tools_reject_missing_token(): void
    {
        $this->tool('check_availability', [], 'wrong')->assertStatus(401);
    }

    public function test_availability_offers_real_slots(): void
    {
        $this->mockCalendar(true);

        $res = $this->tool('check_availability')->assertOk()->json();

        $this->assertTrue($res['available']);
        $this->assertCount(2, $res['slots']);
    }

    public function test_booking_confirmed_only_when_calendar_returns_event(): void
    {
        $this->mockCalendar(true);

        $res = $this->tool('book_appointment', ['start' => $this->slotStart, 'email' => 'pat@example.com', 'name' => 'Pat'])->assertOk()->json();

        $this->assertTrue($res['booked']);
        $appt = VoiceAppointment::query()->firstOrFail();
        $this->assertSame('confirmed', $appt->status);
        $this->assertSame('https://meet.example/x', $appt->meeting_url);

        // Repeating the tool call (agent retry) must not book twice.
        $this->tool('book_appointment', ['start' => $this->slotStart])->assertOk();
        $this->assertSame(1, VoiceAppointment::query()->count());
        $this->assertSame(1, V2Call::query()->count());
    }

    public function test_unconfirmed_calendar_never_reported_as_booked(): void
    {
        $this->mockCalendar(false);

        $res = $this->tool('book_appointment', ['start' => $this->slotStart, 'email' => 'pat@example.com'])->assertOk()->json();

        $this->assertFalse($res['booked']);
        $this->assertStringContainsString('Do NOT say', $res['message']);
        $this->assertSame('unconfirmed', VoiceAppointment::query()->firstOrFail()->status);
    }

    public function test_slot_that_was_not_offered_is_rejected(): void
    {
        $this->mockCalendar(true);

        $res = $this->tool('book_appointment', ['start' => now()->addDays(9)->toIso8601String()])->assertOk()->json();

        $this->assertFalse($res['booked']);
        $this->assertSame(0, VoiceAppointment::query()->count());
    }

    public function test_follow_ups_send_once_after_a_confirmed_booking(): void
    {
        Mail::fake();
        $this->owner->forceFill(['ai_call_emails' => true])->save();
        $this->mockCalendar(true);
        $this->tool('book_appointment', ['start' => $this->slotStart, 'email' => 'pat@example.com', 'name' => 'Pat'])->assertOk();

        $analyzed = ['event' => 'call_analyzed', 'call' => [
            'call_id' => 'call_b1', 'disconnection_reason' => 'agent_hangup', 'duration_ms' => 90000,
            'call_analysis' => ['call_summary' => 'Wants SEO help.', 'custom_analysis_data' => ['interested' => true, 'interest_score' => 85, 'next_action' => 'Send proposal']],
        ]];
        $this->session->forceFill(['duration_seconds' => 90, 'status' => 'ended'])->save();

        $raw = json_encode($analyzed);
        $send = function () use ($raw) {
            $ts = (int) (microtime(true) * 1000);

            // Different timestamps, same event: webhook dedupe on event key stops the second, so call the service directly too.
            return $this->call('POST', '/api/v2/provider-events/retell', [], [], [], [
                'HTTP_X_RETELL_SIGNATURE' => "v={$ts},d=".hash_hmac('sha256', $raw.$ts, 'key_test'), 'CONTENT_TYPE' => 'application/json',
            ], $raw);
        };
        $send()->assertOk();
        $send()->assertOk();
        app(VoiceFollowUpService::class)->run($this->session->fresh()->load(['campaign', 'contact']));

        $this->session->refresh();
        $this->assertSame('appointment_booked', $this->session->outcome);
        Mail::assertSent(VoiceFollowUpMail::class, 2); // one to the prospect, one to the owner, never repeated
        Mail::assertSent(VoiceFollowUpMail::class, fn ($m) => $m->hasTo('pat@example.com'));
        Mail::assertSent(VoiceFollowUpMail::class, fn ($m) => $m->hasTo($this->owner->email));
    }

    public function test_the_owner_is_not_emailed_unless_they_turned_it_on(): void
    {
        Mail::fake();
        VoiceAppointment::query()->create([
            'organization_id' => $this->session->organization_id, 'call_session_id' => $this->session->id,
            'prospect_email' => 'pat@example.com', 'starts_at' => now()->addDay(), 'status' => 'confirmed',
        ]);
        $this->session->forceFill(['status' => 'ended', 'outcome' => 'appointment_booked'])->save();

        app(VoiceFollowUpService::class)->run($this->session->fresh());

        // The person who booked still gets their confirmation; the owner hears through the bell only.
        Mail::assertSent(VoiceFollowUpMail::class, 1);
        Mail::assertSent(VoiceFollowUpMail::class, fn ($m) => $m->hasTo('pat@example.com'));
        $this->assertArrayHasKey('bell_appointment_booked', (array) $this->session->fresh()->followups);
    }

    public function test_once_turned_on_the_owner_is_emailed_after_every_call(): void
    {
        Mail::fake();
        $this->owner->forceFill(['ai_call_emails' => true])->save();
        $ended = ['event' => 'call_ended', 'call_id' => 'call_b1', 'call' => ['call_id' => 'call_b1', 'duration_ms' => 0, 'disconnection_reason' => 'dial_no_answer']];

        app(VoiceOutcomeService::class)->handle($ended);
        app(VoiceOutcomeService::class)->handle($ended);

        Mail::assertSent(VoiceFollowUpMail::class, 1);
        Mail::assertSent(VoiceFollowUpMail::class, fn ($m) => $m->hasTo($this->owner->email) && $m->subjectLine === 'AI call: no answer');
    }

    public function test_an_answered_call_is_emailed_once_the_summary_is_ready(): void
    {
        Mail::fake();
        $this->owner->forceFill(['ai_call_emails' => true])->save();
        $call = ['call_id' => 'call_b1', 'duration_ms' => 40000, 'disconnection_reason' => 'user_hangup'];
        $outcomes = app(VoiceOutcomeService::class);

        $outcomes->handle(['event' => 'call_ended', 'call_id' => 'call_b1', 'call' => $call]);
        Mail::assertNothingSent();

        $outcomes->handle(['event' => 'call_analyzed', 'call_id' => 'call_b1', 'call' => $call + [
            'call_analysis' => ['call_summary' => 'Not for them.', 'custom_analysis_data' => ['interested' => false]],
        ]]);

        Mail::assertSent(VoiceFollowUpMail::class, fn ($m) => $m->subjectLine === 'AI call finished: not interested' && in_array('Summary: Not for them.', $m->lines, true));
    }

    public function test_the_email_switch_belongs_to_each_person_and_starts_off(): void
    {
        config()->set('billing.require_entitlement', false);
        $org = V2Organization::query()->findOrFail($this->session->organization_id);
        V2OrganizationUser::query()->create(['organization_id' => $org->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $this->owner->forceFill(['current_organization_id' => $org->id])->save();
        $teammate = User::factory()->create();

        $this->actingAs($this->owner)->get('/ai-calling')->assertInertia(fn ($p) => $p->where('call_emails', false));
        $this->actingAs($this->owner)->post('/ai-calling/call-emails', ['on' => true])->assertSessionHas('success');
        $this->actingAs($this->owner)->get('/ai-calling')->assertInertia(fn ($p) => $p->where('call_emails', true));
        $this->assertFalse((bool) $teammate->fresh()->ai_call_emails);

        $this->actingAs($this->owner)->post('/ai-calling/call-emails', ['on' => false])->assertSessionHas('success');
        $this->assertFalse($this->owner->fresh()->ai_call_emails);
    }
}
