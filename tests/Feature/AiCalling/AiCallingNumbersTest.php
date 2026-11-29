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
            'zernio.com/api/v1/phone-numbers/countries' => Http::response(['countries' => [
                ['code' => 'GB', 'needsKyc' => false], ['code' => 'AU', 'needsKyc' => true],
            ]], 200),
            'zernio.com/api/v1/phone-numbers' => Http::response(['numbers' => [
                ['_id' => 'num_A', 'phoneNumber' => '+14155550100', 'status' => 'active', 'country' => 'US', 'profileId' => ['_id' => 'prof_app', 'name' => 'Socifusion']],
                ['_id' => 'num_B', 'phoneNumber' => '+14155550101', 'status' => 'active', 'country' => 'US', 'profileId' => 'prof_app'],
                ['_id' => 'num_C', 'phoneNumber' => '+14155550102', 'status' => 'releasing', 'country' => 'US', 'profileId' => 'prof_app'],
                // Other products on the same account.
                ['_id' => 'num_X', 'phoneNumber' => '+14155550103', 'status' => 'active', 'country' => 'US', 'profileId' => ['_id' => 'prof_other', 'name' => 'Someone else']],
                ['_id' => 'num_Y', 'phoneNumber' => '+14155550104', 'status' => 'active', 'country' => 'US', 'profileId' => 'prof_default'],
                ['_id' => 'num_Z', 'phoneNumber' => '+14155550105', 'status' => 'active', 'country' => 'US'],
            ]], 200),
            'api.retellai.com/import-phone-number' => Http::response(['phone_number' => 'x'], 201),
            'zernio.com/api/v1/profiles*' => Http::response(['profiles' => [
                ['_id' => 'prof_default', 'name' => 'Default', 'isDefault' => true],
                ['_id' => 'prof_other', 'name' => 'Someone else', 'isDefault' => false],
                ['_id' => 'prof_app', 'name' => 'Socifusion', 'isDefault' => false],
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
        // This app's profile is looked up and sent without anyone typing it.
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase') && $r['profileId'] === 'prof_app');
        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/v1/profiles'));
    }

    public function test_a_purchase_that_times_out_but_went_through_is_still_connected(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers/purchase' => Http::failedConnection('cURL error 28: Operation timed out'),
            'zernio.com/api/v1/phone-numbers' => Http::response(['numbers' => [
                ['_id' => 'num_NEW', 'phoneNumber' => '+442071234567', 'status' => 'active', 'country' => 'GB', 'profileId' => 'prof_app'],
            ]], 200),
        ]);

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB'])->assertSessionHas('success');

        $number = VoicePhoneNumber::query()->where('e164', '+442071234567')->first();
        $this->assertSame('active', $number->status);
        $this->assertSame('num_NEW', $number->zernio_number_id);
    }

    public function test_a_purchase_that_times_out_with_no_number_yet_says_to_check_before_retrying(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers/purchase' => Http::failedConnection('cURL error 28: Operation timed out'),
        ]);

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB']);

        $this->assertStringContainsString('before getting another one', (string) session('error'));
        $this->assertSame(0, VoicePhoneNumber::query()->count());
    }

    public function test_a_configured_profile_is_used_without_a_lookup(): void
    {
        config()->set('ai_calling.zernio.profile_id', 'prof_chosen');
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers/purchase' => Http::response(['phoneNumber' => ['id' => 'num_NEW', 'phoneNumber' => '+442071234567']], 200),
        ]);

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB'])->assertSessionHas('success');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase') && $r['profileId'] === 'prof_chosen');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/v1/profiles'));
    }

    public function test_another_products_number_cannot_be_picked(): void
    {
        $this->fakeCarrier();

        foreach (['+14155550103', '+14155550104', '+14155550105'] as $notOurs) {
            $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => $notOurs])
                ->assertSessionHas('error', 'That number is not available. Pick one from the list.');
        }

        // Nothing on the carrier account was changed.
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
        $this->assertSame(0, VoicePhoneNumber::query()->count());
    }

    public function test_a_number_this_app_already_has_on_record_stays_available(): void
    {
        $this->fakeCarrier();
        VoicePhoneNumber::query()->create(['organization_id' => $this->org->id, 'e164' => '+14155550104', 'zernio_number_id' => 'num_Y', 'status' => 'error']);

        $res = $this->actingAs($this->user)->getJson('/ai-calling/numbers/free')->assertOk();

        $this->assertSame(['+14155550100', '+14155550101', '+14155550104'], collect($res->json('numbers'))->pluck('e164')->all());
    }

    public function test_before_the_profile_exists_the_list_is_empty_and_nothing_is_created(): void
    {
        $this->fakeCarrier(['zernio.com/api/v1/profiles*' => Http::response(['profiles' => [['_id' => 'prof_default', 'name' => 'Default', 'isDefault' => true]]], 200)]);

        $this->actingAs($this->user)->getJson('/ai-calling/numbers/free')->assertOk()->assertJson(['numbers' => []]);

        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_the_first_purchase_creates_this_apps_profile(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/profiles*' => fn ($r) => $r->method() === 'POST'
                ? Http::response(['message' => 'ok', 'profile' => ['_id' => 'prof_new', 'name' => 'Socifusion']], 201)
                : Http::response(['profiles' => [['_id' => 'prof_default', 'name' => 'Default', 'isDefault' => true]]], 200),
            'zernio.com/api/v1/phone-numbers/purchase' => Http::response(['phoneNumber' => ['id' => 'num_NEW', 'phoneNumber' => '+442071234567']], 200),
        ]);

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB'])->assertSessionHas('success');

        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/profiles') && $r['name'] === 'Socifusion');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase') && $r['profileId'] === 'prof_new');
    }

    public function test_a_profile_created_in_the_meantime_is_reused(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/profiles*' => fn ($r) => $r->method() === 'POST'
                ? Http::response(['code' => 'profile_name_conflict', 'details' => ['existingProfileId' => 'prof_raced']], 409)
                : Http::response(['profiles' => []], 200),
            'zernio.com/api/v1/phone-numbers/purchase' => Http::response(['phoneNumber' => ['id' => 'num_NEW', 'phoneNumber' => '+442071234567']], 200),
        ]);

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+442071234567', 'country' => 'GB'])->assertSessionHas('success');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase') && $r['profileId'] === 'prof_raced');
    }

    public function test_nothing_is_bought_when_the_profile_cannot_be_created(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/profiles*' => fn ($r) => $r->method() === 'POST'
                ? Http::response(['error' => 'Profile limit exceeded'], 403)
                : Http::response(['profiles' => []], 200),
        ]);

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

    public function test_a_second_purchase_within_minutes_is_made_only_once_confirmed(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers/purchase' => fn ($r) => ($r['allowMultiple'] ?? false) === true
                ? Http::response(['phoneNumber' => ['id' => 'num_NEW', 'phoneNumber' => '+442071234567']], 200)
                : Http::response(['error' => 'You already purchased a number in the last few minutes.', 'code' => 'PURCHASE_VELOCITY'], 409),
        ]);
        $form = ['e164' => '+442071234567', 'country' => 'GB'];

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', $form)->assertSessionHasErrors('another_number')->assertSessionMissing('error');
        $this->assertSame(0, VoicePhoneNumber::query()->count());
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase') && isset($r['allowMultiple']));

        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', $form + ['another' => true])->assertSessionHas('success');
        $this->assertSame('active', VoicePhoneNumber::query()->where('e164', '+442071234567')->value('status'));
    }

    public function test_a_country_needing_an_identity_check_is_never_bought_outright(): void
    {
        $this->fakeCarrier();

        $this->actingAs($this->user)->getJson('/ai-calling/numbers/free')->assertOk()->assertJson(['id_check' => ['AU']]);
        $this->actingAs($this->user)->post('/ai-calling/numbers/buy', ['e164' => '+61420170967', 'country' => 'AU'])
            ->assertSessionHas('error', 'Numbers in that country need an identity check first. Choose the country and verify your identity to get one.');

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase'));
    }

    public function test_verifying_identity_sends_the_user_to_the_hosted_page_for_their_workspace(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers/kyc/share' => Http::response(['url' => 'https://verify.example.test/k/abc', 'token' => 'abc'], 200),
        ]);

        $this->actingAs($this->user)->post('/ai-calling/numbers/id-check', ['country' => 'au'])->assertRedirect('https://verify.example.test/k/abc');
        // Inside the app the browser is told to leave for that page.
        $this->actingAs($this->user)->post('/ai-calling/numbers/id-check', ['country' => 'AU'], ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://verify.example.test/k/abc');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/kyc/share')
            && $r['country'] === 'AU' && $r['profileId'] === 'prof_app'
            && str_starts_with($r['purchaseIntentId'], 'org'.$this->org->id.'-id-')
            && $r['redirect_url'] === route('ai-calling.index'));
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/purchase'));
        $this->assertTrue(VoiceAuditLog::query()->where('action', 'number_check_started')->exists());
    }

    public function test_no_identity_check_is_started_when_it_is_not_needed_or_there_is_no_room(): void
    {
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers' => Http::response(['numbers' => [
                ['_id' => 'num_P', 'phoneNumber' => '+61420170001', 'status' => 'pending_regulatory', 'country' => 'AU', 'profileId' => 'prof_app', 'purchaseIntentId' => 'org'.$this->org->id.'-id-x'],
            ]], 200),
        ]);
        config()->set('ai_calling.numbers.max_per_organization', 1);

        $this->actingAs($this->user)->post('/ai-calling/numbers/id-check', ['country' => 'GB'])
            ->assertSessionHas('error', 'Numbers in that country need no identity check. Search for one instead.');
        // The one still being approved already fills the plan.
        $this->actingAs($this->user)->post('/ai-calling/numbers/id-check', ['country' => 'AU'])
            ->assertSessionHas('error', 'You have reached the number limit for your plan.');

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/phone-numbers/kyc/share'));
    }

    public function test_a_number_ordered_by_one_workspace_is_never_shown_to_or_taken_by_another(): void
    {
        $mine = 'org'.$this->org->id.'-id-mine';
        $theirs = 'org'.($this->org->id + 50).'-id-theirs';
        $row = fn (string $id, string $number, string $status, string $intent, array $more = []) => $more + [
            '_id' => $id, 'phoneNumber' => $number, 'status' => $status, 'country' => 'AU', 'profileId' => 'prof_app', 'purchaseIntentId' => $intent,
        ];
        $this->fakeCarrier([
            'zernio.com/api/v1/phone-numbers' => Http::response(['numbers' => [
                $row('num_1', '+61400000001', 'active', $mine),
                $row('num_2', '+61400000002', 'active', $theirs),
                $row('num_3', '+61400000003', 'pending_regulatory', $mine, ['verifyUrl' => 'https://verify.example.test/photo']),
                $row('num_4', '+61400000004', 'regulatory_declined', $mine, ['regulatoryDeclineReason' => 'The proof of address is too old.']),
                $row('num_5', '+61400000005', 'regulatory_declined', $mine, ['regulatoryDeclineReason' => 'Telnyx rejected the order.']),
                $row('num_6', '+61400000006', 'pending_regulatory', $theirs),
                $row('num_7', '+61400000007', 'verifying', $mine, ['verifyUrl' => 'https://verify.example.test/done']),
            ]], 200),
        ]);

        $res = $this->actingAs($this->user)->getJson('/ai-calling/numbers/free')->assertOk();

        $this->assertSame(['+61400000001'], array_column($res->json('numbers'), 'e164'));
        $this->assertSame(
            [['+61400000003', 'waiting', null], ['+61400000004', 'declined', 'The proof of address is too old.'], ['+61400000005', 'declined', null], ['+61400000007', 'setup', null]],
            array_map(fn ($p) => [$p['e164'], $p['state'], $p['reason']], $res->json('pending')),
        );
        $this->assertSame('https://verify.example.test/photo', $res->json('pending.0.verify_url'));
        // Nothing left to verify once it is approved.
        $this->assertNull($res->json('pending.3.verify_url'));

        $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => '+61400000002'])
            ->assertSessionHas('error', 'That number is not available. Pick one from the list.');
        $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => '+61400000001'])->assertSessionHas('success');
    }

    public function test_number_limit_per_workspace(): void
    {
        $this->fakeCarrier();
        config()->set('ai_calling.numbers.max_per_organization', 1);
        VoicePhoneNumber::query()->create(['organization_id' => $this->org->id, 'e164' => '+14155550199', 'status' => 'active']);

        $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => '+14155550101'])->assertSessionHas('error', 'You have reached the number limit for your plan.');
    }
}
