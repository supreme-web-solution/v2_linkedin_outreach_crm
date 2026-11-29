<?php

namespace Tests\Feature\AiCalling;

use App\Models\AppErrorLog;
use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
use App\Models\VoiceAuditLog;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoicePhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiCallingNumberRemovalTest extends TestCase
{
    use RefreshDatabase;

    private const MINE = '+447700900001';

    private User $user;

    private V2Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.require_entitlement', false);
        config()->set('ai_calling.retell.api_key', 'key_test');
        config()->set('ai_calling.zernio.api_key', 'zk_test');
        config()->set('ai_calling.zernio.base_url', 'https://zernio.com/api');
        config()->set('ai_calling.zernio.profile_id', 'prof_app');
        Http::preventStrayRequests();

        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'r-'.$this->user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();
    }

    /** @param  array<string, mixed>  $extra */
    private function fakeProviders(?string $intent = null, array $extra = []): void
    {
        Http::fake($extra + [
            'zernio.com/api/v1/phone-numbers' => Http::response(['numbers' => [
                ['_id' => 'num_A', 'phoneNumber' => self::MINE, 'status' => 'active', 'country' => 'GB', 'profileId' => 'prof_app',
                    'purchaseIntentId' => $intent ?? 'org'.$this->org->id.'-abc'],
            ]]),
            'zernio.com/api/v1/phone-numbers/sip-trunks/*' => Http::response([]),
            'zernio.com/api/v1/phone-numbers/num_A/sip-trunk' => Http::response([]),
            'zernio.com/api/v1/phone-numbers/num_A' => Http::response([]),
            'zernio.com/api/v1/voice/calls/estimate*' => Http::response(['perMinuteUsd' => 0.05]),
            'api.retellai.com/delete-phone-number/*' => Http::response(null, 204),
            'api.retellai.com/update-phone-number/*' => Http::response(['phone_number' => self::MINE]),
        ]);
    }

    /** @param  array<string, mixed>  $with */
    private function number(array $with = []): VoicePhoneNumber
    {
        return VoicePhoneNumber::query()->create($with + [
            'organization_id' => $this->org->id, 'e164' => self::MINE, 'status' => 'active',
            'zernio_number_id' => 'num_A', 'zernio_trunk_id' => 'trunk_1',
        ]);
    }

    private function campaign(VoicePhoneNumber $number, string $status): VoiceCampaign
    {
        $agent = VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Sarah', 'business_name' => 'Acme']);

        return VoiceCampaign::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Spring',
            'agent_id' => $agent->id, 'phone_number_id' => $number->id, 'status' => $status,
        ]);
    }

    /** @return list<string> every change asked of a provider, in order */
    private function changes(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0])
            ->reject(fn ($r) => $r->method() === 'GET')
            ->map(fn ($r) => $r->method().' '.preg_replace('#^https://[^/]+(/api)?#', '', $r->url()))
            ->values()->all();
    }

    private function remove(VoicePhoneNumber $number)
    {
        return $this->actingAs($this->user)->from('/ai-calling')->delete("/ai-calling/numbers/{$number->id}");
    }

    private function forward(VoicePhoneNumber $number, ?string $to)
    {
        return $this->actingAs($this->user)->from('/ai-calling')->put("/ai-calling/numbers/{$number->id}/forwarding", ['forward_to' => $to]);
    }

    public function test_removing_an_ordered_number_releases_it_for_good(): void
    {
        $this->fakeProviders();
        $number = $this->number();
        $campaign = $this->campaign($number, 'stopped');

        $this->remove($number)->assertRedirect('/ai-calling')->assertSessionHas('success', 'Number removed.');

        $this->assertDatabaseMissing('voice_phone_numbers', ['id' => $number->id]);
        $this->assertNull($campaign->refresh()->phone_number_id);
        // Off the trunk before the carrier will take it back.
        $this->assertSame([
            'DELETE /delete-phone-number/'.self::MINE,
            'DELETE /v1/phone-numbers/num_A/sip-trunk',
            'DELETE /v1/phone-numbers/sip-trunks/trunk_1',
            'DELETE /v1/phone-numbers/num_A',
        ], $this->changes());
        $this->assertSame('Removed the number '.self::MINE, VoiceAuditLog::query()->where('action', 'number_removed')->value('summary'));
    }

    public function test_a_number_the_workspace_did_not_order_is_only_disconnected(): void
    {
        foreach (['', 'org999999-abc'] as $intent) {
            VoicePhoneNumber::query()->delete();
            Http::swap(new Factory);
            Http::preventStrayRequests();
            $this->fakeProviders($intent);

            $this->remove($this->number())->assertSessionHas('success');

            $this->assertNotContains('DELETE /v1/phone-numbers/num_A', $this->changes(), $intent);
            $this->assertContains('DELETE /v1/phone-numbers/num_A/sip-trunk', $this->changes(), $intent);
            $this->assertSame(0, VoicePhoneNumber::query()->count());
        }
    }

    public function test_a_number_a_campaign_or_call_still_needs_stays(): void
    {
        $this->fakeProviders();
        $number = $this->number();
        $campaign = $this->campaign($number, 'paused');

        foreach (['draft', 'running', 'paused'] as $status) {
            $campaign->forceFill(['status' => $status])->save();
            $this->remove($number)->assertSessionHasErrors(['remove_number' => self::MINE.' is used by the campaign "Spring". Stop that campaign first, then remove the number.']);
        }

        $campaign->forceFill(['status' => 'stopped'])->save();
        VoiceCallSession::query()->create(['organization_id' => $this->org->id, 'agent_id' => $campaign->agent_id, 'idempotency_key' => 'live-1', 'from_number' => self::MINE, 'to_number' => '+447700900999', 'status' => 'ongoing']);
        $this->remove($number)->assertSessionHasErrors(['remove_number' => 'A call from this number is still going. Try again when it ends.']);

        $this->assertSame('active', $number->refresh()->status);
        $this->assertSame([], $this->changes());
    }

    public function test_things_already_gone_do_not_stop_a_removal(): void
    {
        $this->fakeProviders(null, [
            'api.retellai.com/delete-phone-number/*' => Http::response(['message' => 'Cannot find requested asset under given api key.'], 422),
            'zernio.com/api/v1/phone-numbers/sip-trunks/*' => Http::response(['error' => 'Not found'], 404),
            'zernio.com/api/v1/phone-numbers/num_A/sip-trunk' => Http::response(['error' => 'Not found'], 404),
            'zernio.com/api/v1/phone-numbers/num_A' => Http::response(['error' => 'Number already released'], 400),
        ]);

        $this->remove($this->number(['status' => 'error']))->assertSessionHas('success');

        $this->assertSame(0, VoicePhoneNumber::query()->count());
    }

    public function test_a_failed_removal_keeps_the_number_so_it_can_be_tried_again(): void
    {
        $this->fakeProviders(null, ['zernio.com/api/v1/phone-numbers/num_A' => Http::sequence()->push(['error' => 'Carrier is down'], 503)->push([], 200)]);
        $number = $this->number(['forward_to' => '+447700900555']);

        $this->remove($number)->assertSessionHasErrors(['remove_number' => 'We could not remove that number right now. Please try again, or contact support.']);

        $this->assertSame('error', $number->refresh()->status);
        $this->assertNull($number->forward_to);
        $this->assertStringContainsString('Carrier is down', AppErrorLog::query()->get()->map(fn ($e) => $e->title.' '.$e->detail)->implode("\n"));
        // The customer's activity says nothing about it.
        $logs = collect($this->actingAs($this->user)->get('/ai-calling/activity')->viewData('page')['props']['logs']['data']);
        $this->assertNotContains('number_remove_failed', $logs->pluck('action')->all());

        $this->remove($number)->assertSessionHas('success');
        $this->assertSame(0, VoicePhoneNumber::query()->count());
    }

    public function test_nothing_changes_when_the_carrier_cannot_say_whose_the_number_is(): void
    {
        $this->fakeProviders(null, ['zernio.com/api/v1/phone-numbers' => Http::response(['error' => 'down'], 500)]);
        $number = $this->number();

        $this->remove($number)->assertSessionHasErrors('remove_number');

        $this->assertSame('active', $number->refresh()->status);
        $this->assertSame([], $this->changes());
    }

    public function test_an_unfinished_setup_is_dropped_without_touching_the_number_in_use_elsewhere(): void
    {
        $this->fakeProviders('');
        $other = V2Organization::query()->create(['name' => 'Other', 'slug' => 'r-other', 'status' => 'active']);
        $theirs = $this->number(['organization_id' => $other->id]);

        $this->remove($this->number(['status' => 'error', 'zernio_trunk_id' => null]))->assertSessionHas('success');

        $this->assertSame([$theirs->id], VoicePhoneNumber::query()->pluck('id')->all());
        Http::assertNothingSent();
    }

    public function test_another_workspaces_number_cannot_be_removed_or_forwarded(): void
    {
        $this->fakeProviders();
        $other = V2Organization::query()->create(['name' => 'Other', 'slug' => 'r-not-mine', 'status' => 'active']);
        $theirs = $this->number(['organization_id' => $other->id]);

        $this->remove($theirs)->assertNotFound();
        $this->forward($theirs, '+447700900555')->assertNotFound();

        $this->assertNull($theirs->refresh()->forward_to);
        Http::assertNothingSent();
    }

    public function test_callbacks_can_be_forwarded_to_a_phone_and_switched_off(): void
    {
        $this->fakeProviders();
        $number = $this->number();

        $this->forward($number, '+234 (903) 680-2000')->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('+2349036802000', $number->refresh()->forward_to);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/update-phone-number/'.self::MINE)
            && $r['fallback_number'] === '+2349036802000' && $r['inbound_fallback_enabled'] === true);
        $props = $this->actingAs($this->user)->get('/ai-calling')->viewData('page')['props'];
        $this->assertSame('+2349036802000', $props['numbers'][0]['forward_to']);
        // Why a setup failed is for us, not the customer.
        $this->assertArrayNotHasKey('last_error', $props['numbers'][0]);

        $this->forward($number, null)->assertSessionHas('success', 'Forwarding is off.');

        $this->assertNull($number->refresh()->forward_to);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r['fallback_number'] === null && $r['inbound_fallback_enabled'] === false);
    }

    public function test_forwarding_is_refused_for_numbers_that_cannot_take_the_call(): void
    {
        $this->fakeProviders(null, ['zernio.com/api/v1/voice/calls/estimate*' => Http::response(['perMinuteUsd' => 1.2, 'trunk' => ['wouldBlock' => true]])]);
        $number = $this->number();
        $this->number(['e164' => '+447700900002', 'zernio_number_id' => 'num_B']);

        $this->forward($number, '07700 900555')->assertSessionHasErrors(['forward_to' => 'Enter the full number, starting with + and the country code.']);
        $this->forward($number, self::MINE)->assertSessionHasErrors(['forward_to' => 'Enter a phone you can answer, not one of your calling numbers.']);
        $this->forward($number, '+447700900002')->assertSessionHasErrors('forward_to');
        $this->forward($number, '+8816000000000')->assertSessionHasErrors(['forward_to' => 'Calls to that country are not enabled yet. Contact support to turn them on.']);
        $number->forceFill(['status' => 'error'])->save();
        $this->forward($number, '+447700900555')->assertSessionHasErrors(['forward_to' => 'This number is not ready yet.']);

        $this->assertNull($number->refresh()->forward_to);
        $this->assertSame([], $this->changes());
    }

    public function test_a_forwarding_change_the_provider_rejects_is_not_saved(): void
    {
        $this->fakeProviders(null, ['api.retellai.com/update-phone-number/*' => Http::response(['message' => 'Retell says no'], 400)]);
        $number = $this->number();

        $this->forward($number, '+447700900555')->assertSessionHasErrors(['forward_to' => 'We could not save that right now. Please try again, or contact support.']);

        $this->assertNull($number->refresh()->forward_to);
        $this->assertStringContainsString('Retell says no', AppErrorLog::query()->get()->map(fn ($e) => $e->title.' '.$e->detail)->implode("\n"));
    }
}
