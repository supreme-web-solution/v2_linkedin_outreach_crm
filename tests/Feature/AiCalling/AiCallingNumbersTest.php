<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAuditLog;
use App\Models\VoicePhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiCallingNumbersTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.require_entitlement', false);
        config()->set('ai_calling.retell.api_key', 'key_test');
        config()->set('ai_calling.zernio.api_key', 'zk_test');
        config()->set('ai_calling.zernio.base_url', 'https://zernio.com/api');

        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'n-'.$this->user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();
    }

    private function fakeCarrier(array $extra = []): void
    {
        Http::fake($extra + [
            'zernio.com/api/v1/phone-numbers/sip-trunks' => Http::response(['id' => 'trunk_1', 'termination' => ['uri' => 'sip.example.com', 'username' => 'u'], 'digestPassword' => 'p'], 201),
            'zernio.com/api/v1/phone-numbers/*/sip-trunk' => Http::response([], 200),
            'zernio.com/api/v1/phone-numbers/*/voice' => Http::response(['enabled' => false], 200),
            'zernio.com/api/v1/phone-numbers' => Http::response(['numbers' => [
                ['_id' => 'num_A', 'phoneNumber' => '+14155550100', 'status' => 'active', 'country' => 'US'],
                ['_id' => 'num_B', 'phoneNumber' => '+14155550101', 'status' => 'active', 'country' => 'US'],
                ['_id' => 'num_C', 'phoneNumber' => '+14155550102', 'status' => 'releasing', 'country' => 'US'],
            ]], 200),
            'api.retellai.com/import-phone-number' => Http::response(['phone_number' => 'x'], 201),
            'zernio.com/api/v1/profiles' => Http::response(['profiles' => [
                ['_id' => 'prof_other', 'name' => 'Someone else', 'isDefault' => false],
                ['_id' => 'prof_default', 'name' => 'Default', 'isDefault' => true],
            ]], 200),
        ]);
    }

    public function test_free_numbers_exclude_used_and_inactive_ones(): void
    {
        $this->fakeCarrier();
        $other = V2Organization::query()->create(['name' => 'Other', 'slug' => 'o-x', 'status' => 'active']);
        VoicePhoneNumber::query()->create(['organization_id' => $other->id, 'e164' => '+14155550100', 'status' => 'active']);

        $res = $this->actingAs($this->user)->getJson('/ai-calling/numbers/free')->assertOk();

        $this->assertSame(['+14155550101'], collect($res->json('numbers'))->pluck('e164')->all());
    }

    public function test_picking_a_number_looks_up_the_carrier_id_itself(): void
    {
        $this->fakeCarrier();

        $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => '+14155550101'])->assertSessionHas('success');

        $number = VoicePhoneNumber::query()->where('e164', '+14155550101')->first();
        $this->assertSame('active', $number->status);
        $this->assertSame('num_B', $number->zernio_number_id);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/phone-numbers/num_B/sip-trunk'));

        // The carrier's own calling has to be off before the number can be attached.
        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->method().' '.$pair[0]->url())->values();
        $off = $sent->search(fn (string $s) => str_starts_with($s, 'DELETE') && str_ends_with($s, '/num_B/voice'));
        $attach = $sent->search(fn (string $s) => str_ends_with($s, '/num_B/sip-trunk'));
        $this->assertNotFalse($off);
        $this->assertTrue($off < $attach);
    }

    public function test_a_failed_setup_releases_the_number_so_it_can_be_retried(): void
    {
        $this->fakeCarrier(['api.retellai.com/import-phone-number' => Http::response(['message' => 'nope'], 400)]);

        $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => '+14155550101'])->assertSessionHas('error');

        $this->assertSame('error', VoicePhoneNumber::query()->where('e164', '+14155550101')->value('status'));
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/num_B/sip-trunk'));
    }

    public function test_a_number_used_elsewhere_or_unknown_is_refused_with_a_clear_message(): void
    {
        $this->fakeCarrier();
        $other = V2Organization::query()->create(['name' => 'Other', 'slug' => 'o-y', 'status' => 'active']);
        VoicePhoneNumber::query()->create(['organization_id' => $other->id, 'e164' => '+14155550100', 'status' => 'active']);

        $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => '+14155550100'])->assertSessionHas('error', 'That number is already in use.');
        $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => '+14155559999'])->assertSessionHas('error', 'That number is not available. Pick one from the list.');
        $this->assertSame(0, VoicePhoneNumber::query()->where('organization_id', $this->org->id)->count());
    }

    public function test_search_and_buy_connects_the_new_number(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers/available*' => Http::response(['numbers' => [['phoneNumber' => '+442071234567', 'locality' => 'London']]], 200),
            'zernio.com/api/v1/phone-numbers/purchase' => Http::response(['phoneNumber' => ['id' => 'num_NEW', 'phoneNumber' => '+442071234567', 'status' => 'active']], 200),
        ]);

        $found = $this->actingAs($this->user)->getJson('/ai-calling/numbers/search?country=GB&area_code=20')->assertOk()->json('numbers');
        $this->assertSame('London', $found[0]['locality']);

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB'])->assertSessionHas('success');

        $this->assertSame('num_NEW', VoicePhoneNumber::query()->where('e164', '+442071234567')->value('zernio_number_id'));
        $this->assertTrue(VoiceAuditLog::query()->where('action', 'number_connected')->exists());
        // The default profile is looked up and sent without anyone typing it.
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase') && $r['profileId'] === 'prof_default');
    }

    public function test_a_configured_profile_is_used_without_a_lookup(): void
    {
        config()->set('ai_calling.zernio.profile_id', 'prof_chosen');
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers/purchase' => Http::response(['phoneNumber' => ['id' => 'num_NEW', 'phoneNumber' => '+442071234567']], 200),
        ]);

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB'])->assertSessionHas('success');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase') && $r['profileId'] === 'prof_chosen');
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/v1/profiles'));
    }

    public function test_nothing_is_bought_without_a_profile(): void
    {
        $this->fakeCarrier(['zernio.com/api/v1/profiles' => Http::response(['profiles' => [['_id' => 'prof_x', 'isDefault' => false]]], 200)]);

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB'])
            ->assertSessionHas('error', 'We could not set up that number right now. Please try again, or contact support.');

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase'));
        $this->assertSame(0, VoicePhoneNumber::query()->count());
    }

    public function test_a_payment_setup_reply_connects_nothing_and_stays_vague(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers/purchase' => Http::response(['message' => 'Payment required', 'checkoutUrl' => 'https://pay.example.test/session'], 200),
        ]);

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB'])
            ->assertSessionHas('error', 'We could not set up that number right now. Please try again, or contact support.');

        $this->assertSame(0, VoicePhoneNumber::query()->count());
        // The admin sees where to finish the payment setup.
        $this->assertStringContainsString('https://pay.example.test/session', VoiceAuditLog::query()->where('action', 'number_connect_failed')->latest('id')->first()->meta['error']);
    }

    public function test_buying_can_be_switched_off_and_provider_errors_stay_vague(): void
    {
        $this->fakeCarrier();
        config()->set('ai_calling.numbers.allow_purchase', false);
        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB'])->assertSessionHas('error');
        $this->assertSame(0, VoicePhoneNumber::query()->count());

        config()->set('ai_calling.numbers.allow_purchase', true);
        Http::swap(new Factory);
        Http::fake(['zernio.com/*' => Http::response(['error' => 'Zernio internal boom'], 500)]);

        $res = $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB']);
        $msg = session('error');
        $this->assertStringNotContainsStringIgnoringCase('zernio', (string) $msg);
        $this->assertStringNotContainsStringIgnoringCase('retell', (string) $msg);
        $this->assertSame('error', VoiceAuditLog::query()->where('action', 'number_connect_failed')->latest('id')->value('severity'));
        $res->assertRedirect();
    }

    public function test_number_limit_per_workspace(): void
    {
        $this->fakeCarrier();
        config()->set('ai_calling.numbers.max_per_organization', 1);
        VoicePhoneNumber::query()->create(['organization_id' => $this->org->id, 'e164' => '+14155550199', 'status' => 'active']);

        $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => '+14155550101'])->assertSessionHas('error', 'You have reached the number limit for your plan.');
    }
}
