<?php

namespace Tests\Feature\Web;

use App\Mail\CallBookedOwnerMail;
use App\Mail\VoiceFollowUpMail;
use App\Models\User;
use App\Models\V2Call;
use App\Models\V2IntegrationAccount;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\V2Reminder;
use App\Models\V2UserActivity;
use App\Models\VoiceAgent;
use App\Models\VoiceAppointment;
use App\Models\VoiceCallSession;
use App\V2\Integrations\Unipile\UnipileException;
use App\V2\Integrations\Unipile\UnipileProvider;
use App\V2\Services\CallCalendarService;
use App\V2\Services\CallOrchestrationService;
use App\V2\Voice\VoiceBookingService;
use App\V2\Voice\VoiceFollowUpService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/** A meeting is booked only once the calendar accepts it, at the time that was picked. */
class BookingCalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** @var list<array<string, mixed>> events asked of the calendar */
    private array $events = [];

    private bool $calendarWorks = true;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.require_entitlement', false);
        // A Monday morning, so there are slots the same day.
        $this->travelTo(Carbon::parse('2027-03-01 06:00:00', 'UTC'));
        Mail::fake();

        $this->user = User::factory()->create(['timezone' => 'Africa/Lagos']);
        $org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'bk-'.$this->user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        // "UTC" is what saving any call setting used to store.
        $this->user->forceFill(['current_organization_id' => $org->id, 'call_settings' => ['calendar_id' => 'cal1', 'calendar_timezone' => 'UTC']])->save();
        V2IntegrationAccount::query()->create([
            'user_id' => $this->user->id, 'provider' => 'google_calendar', 'provider_account_id' => 'uni', 'status' => 'active',
            'meta' => ['unipile_account_id' => 'uni'],
        ]);

        $unipile = Mockery::mock(UnipileProvider::class);
        $unipile->shouldReceive('listCalendars')->andReturn(['items' => [['id' => 'cal1', 'name' => 'Primary', 'primary' => true]]]);
        $unipile->shouldReceive('listCalendarEvents')->andReturn(['items' => []]);
        $unipile->shouldReceive('getCalendarEvent')->andReturn([]);
        $create = function (string $account, string $calendar, array $body) {
            if (! $this->calendarWorks) {
                throw new UnipileException('Unipile says the organization is locked', 403);
            }
            $this->events[] = $body;

            return ['id' => 'evt_'.count($this->events), 'conference' => ['url' => 'https://meet.google.com/abc-defg-hij']];
        };
        $unipile->shouldReceive('createCalendarEvent')->andReturnUsing($create);
        $unipile->shouldReceive('updateCalendarEvent')->andReturnUsing(fn ($a, $c, $id, array $body) => $create($a, $c, $body));
        $this->app->instance(UnipileProvider::class, $unipile);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function newCall(): V2Call
    {
        return V2Call::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->user->current_organization_id,
            'prospect_name' => 'Jane Doe', 'status' => 'scheduling', 'meta' => ['booking_token' => 'token-123'],
        ]);
    }

    private function slots(): array
    {
        return app(CallCalendarService::class)->availableSlotsForUser($this->user->fresh());
    }

    private function aiSession(): VoiceCallSession
    {
        $agent = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->user->current_organization_id, 'name' => 'Sarah', 'business_name' => 'ABC']);

        return VoiceCallSession::query()->create([
            'organization_id' => $this->user->current_organization_id, 'agent_id' => $agent->id, 'started_by_user_id' => $this->user->id,
            'idempotency_key' => 'ai-1', 'to_number' => '+447700900123', 'status' => 'ongoing',
        ]);
    }

    public function test_booking_hours_are_in_the_persons_own_time_zone(): void
    {
        $slots = $this->slots();

        // 9 in Lagos, even after asking the calendar what is busy.
        $this->assertSame('2027-03-01T09:00:00+01:00', $slots[0]['start']);
        $this->assertSame('Mon, Mar 1 · 9:00 AM', $slots[0]['label']);
        $this->assertStringEndsWith('+01:00', $slots[1]['start']);
    }

    public function test_a_booked_time_is_the_same_moment_everywhere(): void
    {
        $call = $this->newCall();

        $this->post(route('book.store', ['token' => 'token-123']), ['slot_start' => $this->slots()[1]['start'], 'prospect_email' => 'jane@example.com'])
            ->assertSessionHas('success');

        $call->refresh();
        $this->assertSame('booked', $call->status);
        // 9:30 in Lagos is 8:30 UTC.
        $this->assertSame('2027-03-01 08:30:00', $call->getRawOriginal('scheduled_call_at'));
        $this->assertSame(['date_time' => '2027-03-01T09:30:00', 'timezone' => 'Africa/Lagos'], $this->events[0]['start']);
        $this->assertCount(1, $this->events);
        $this->assertSame('2027-03-01 07:30:00', V2Reminder::query()->where('call_id', $call->id)->firstOrFail()->getRawOriginal('send_at'));
        Mail::assertSent(CallBookedOwnerMail::class, fn (CallBookedOwnerMail $m) => str_contains($m->render(), '9:30 AM WAT'));
    }

    public function test_a_booking_the_calendar_rejects_books_nothing(): void
    {
        $this->calendarWorks = false;
        $call = $this->newCall();
        $slot = $this->slots()[0]['start'];

        foreach ([1, 2] as $attempt) {
            $this->post(route('book.store', ['token' => 'token-123']), ['slot_start' => $slot, 'prospect_email' => 'jane@example.com'])
                ->assertSessionHas('error', 'We could not book your call just now, so nothing is booked. Please try again in a few minutes.');
        }

        $call->refresh();
        $this->assertSame('scheduling', $call->status);
        $this->assertNull($call->scheduled_call_at);
        $this->assertSame('2027-03-01T08:00:00+00:00', $call->meta['requested_call_at']);
        $this->assertArrayNotHasKey('booked_at', $call->meta);
        $this->assertSame(0, V2Reminder::query()->count());
        Mail::assertNothingSent();
        // The owner is told once, not that someone booked.
        $this->assertSame(['call_booking_failed'], V2UserActivity::query()->where('module', 'calls')->get()->map(fn ($a) => $a->meta['type'])->all());

        // The call page says so without naming the reason.
        $props = $this->actingAs($this->user)->get("/calls/{$call->id}")->viewData('page')['props']['call'];
        $this->assertTrue($props['calendar_sync_error']);
        $this->assertSame('2027-03-01T08:00:00+00:00', $props['requested_call_at']);

        // Once the calendar is back, the same link books normally.
        $this->calendarWorks = true;
        $this->post(route('book.store', ['token' => 'token-123']), ['slot_start' => $slot, 'prospect_email' => 'jane@example.com'])->assertSessionHas('success');
        $this->assertSame('booked', $call->refresh()->status);
        $this->assertArrayNotHasKey('requested_call_at', $call->meta);
        $this->assertArrayNotHasKey('calendar_sync_error', $call->meta);
    }

    public function test_an_ai_call_booking_the_calendar_rejects_waits_to_be_confirmed(): void
    {
        $this->calendarWorks = false;
        $this->user->forceFill(['ai_call_emails' => true])->save();
        $session = $this->aiSession();

        $result = app(VoiceBookingService::class)->book($session, $this->slots()[0]['start'], 'jane@example.com', 'Jane Doe');

        $this->assertFalse($result['booked']);
        $this->assertStringContainsString('Do NOT say', $result['message']);
        $appointment = VoiceAppointment::query()->firstOrFail();
        $this->assertSame('unconfirmed', $appointment->status);
        $this->assertSame('2027-03-01 08:00:00', $appointment->getRawOriginal('starts_at'));
        $call = V2Call::query()->firstOrFail();
        $this->assertSame('scheduling', $call->status);
        $this->assertNull($call->scheduled_call_at);
        $this->assertSame(0, V2Reminder::query()->count());
        // Neither "booked" email nor activity: the AI call's own notification asks the owner to confirm.
        Mail::assertNothingSent();
        $this->assertSame(0, V2UserActivity::query()->where('module', 'calls')->count());
    }

    public function test_an_ai_call_booking_is_confirmed_in_the_owners_time(): void
    {
        $session = $this->aiSession();
        $voice = app(VoiceBookingService::class);

        $this->assertStringContainsString('Africa/Lagos time', $voice->availability($session)['message']);
        $result = $voice->book($session, $this->slots()[0]['start'], 'jane@example.com', 'Jane Doe');

        $this->assertTrue($result['booked']);
        $this->assertSame('booked', V2Call::query()->firstOrFail()->status);
        // Asked again, with no slot label to hand.
        $this->assertSame('Mon, Mar 1 9:00 AM WAT', $voice->book($session, 'ignored', null, null)['when']);

        $session->forceFill(['status' => 'ended', 'outcome' => 'appointment_booked'])->save();
        app(VoiceFollowUpService::class)->run($session->fresh());
        Mail::assertSent(VoiceFollowUpMail::class, fn (VoiceFollowUpMail $m) => str_contains($m->render(), 'Monday, March 1 at 9:00 AM WAT'));
    }

    public function test_times_typed_or_dragged_with_a_zone_are_saved_as_that_moment(): void
    {
        $call = $this->newCall();

        $this->actingAs($this->user)->put("/calls/{$call->id}", ['scheduled_call_at' => '2027-03-03T10:00:00+01:00'])
            ->assertSessionHas('success');
        $this->assertSame('2027-03-03 09:00:00', $call->refresh()->getRawOriginal('scheduled_call_at'));

        $this->actingAs($this->user)->patchJson(route('calendar.events.reschedule', ['type' => 'call', 'id' => $call->id]), ['start' => '2027-03-04T15:00:00+01:00'])
            ->assertOk();
        $this->assertSame('2027-03-04 14:00:00', $call->refresh()->getRawOriginal('scheduled_call_at'));

        $reminder = V2Reminder::query()->where('call_id', $call->id)->where('status', 'pending')->orderBy('send_at')->firstOrFail();
        $this->actingAs($this->user)->patchJson(route('calendar.events.reschedule', ['type' => 'reminder', 'id' => $reminder->id]), ['start' => '2027-03-02T09:00:00+01:00'])
            ->assertOk();
        $this->assertSame('2027-03-02 08:00:00', $reminder->refresh()->getRawOriginal('send_at'));
    }

    public function test_saving_a_time_by_hand_says_when_the_calendar_was_not_updated(): void
    {
        $this->calendarWorks = false;
        $call = $this->newCall();

        $this->actingAs($this->user)->put("/calls/{$call->id}", ['scheduled_call_at' => '2027-03-03T10:00:00+01:00'])
            ->assertSessionHas('error', 'Call saved, but your calendar could not be updated. Check your calendar connection.');

        // Their own decision stands.
        $this->assertSame('booked', $call->refresh()->status);
    }

    public function test_the_time_zone_follows_the_profile_unless_one_was_chosen(): void
    {
        $calls = app(CallOrchestrationService::class);

        $calls->saveSettings($this->user, ['booking_hours_start' => 10]);
        $this->user->forceFill(['timezone' => 'Europe/London'])->save();
        $this->assertSame('Europe/London', $calls->timezoneFor($this->user->fresh()));

        $calls->saveSettings($this->user->fresh(), ['calendar_timezone' => 'Asia/Dubai']);
        $this->assertSame('Asia/Dubai', $calls->timezoneFor($this->user->fresh()));

        $this->user->forceFill(['timezone' => null, 'call_settings' => ['calendar_timezone' => 'Not/AZone']])->save();
        $this->assertSame('UTC', $calls->timezoneFor($this->user->fresh()));
    }
}
