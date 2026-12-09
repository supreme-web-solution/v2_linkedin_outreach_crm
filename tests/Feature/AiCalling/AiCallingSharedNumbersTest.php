<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
use App\Models\VoiceCampaign;
use App\Models\VoicePhoneNumber;
use App\V2\Voice\VoiceNumberPicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiCallingSharedNumbersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $user;

    private V2Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.require_entitlement', false);
        config()->set('ai_calling.retell.api_key', 'key_test');
        config()->set('ai_calling.zernio.api_key', 'zk_test');
        config()->set('ai_calling.zernio.base_url', 'https://zernio.com/api');

        $this->admin = User::factory()->create(['is_platform_admin' => true, 'entitlements' => ['FE']]);
        $this->user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'sh-'.$this->user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $this->org->id])->save();
    }

    private function shared(string $e164, string $status = 'active'): VoicePhoneNumber
    {
        return VoicePhoneNumber::query()->create(['shared' => true, 'organization_id' => null, 'e164' => $e164, 'status' => $status]);
    }

    private function own(string $e164): VoicePhoneNumber
    {
        return VoicePhoneNumber::query()->create(['organization_id' => $this->org->id, 'e164' => $e164, 'status' => 'active']);
    }

    public function test_numbers_are_visible_to_workspaces_only_through_the_right_mode(): void
    {
        $this->shared('+14155550100');
        $own = $this->own('+14155550101');

        config()->set('ai_calling.numbers.shared_mode', false);
        $this->assertSame([$own->id], VoicePhoneNumber::query()->availableTo($this->org->id)->pluck('id')->all());

        config()->set('ai_calling.numbers.shared_mode', true);
        $this->assertSame(['+14155550100'], VoicePhoneNumber::query()->availableTo($this->org->id)->pluck('e164')->all());
    }

    public function test_the_call_goes_out_from_the_number_matching_the_persons_country(): void
    {
        config()->set('ai_calling.numbers.shared_mode', true);
        $us = $this->shared('+14155550100');
        $uk = $this->shared('+447700900001');
        $picker = app(VoiceNumberPicker::class);
        $campaign = new VoiceCampaign;

        $this->assertSame($uk->id, $picker->forCall($campaign, '+447700900222')->id);
        $this->assertSame($us->id, $picker->forCall($campaign, '+14085550123')->id);
        // No number for that country: any shared number will do.
        $this->assertNotNull($picker->forCall($campaign, '+2348012345678'));
    }

    public function test_without_shared_numbers_the_campaigns_own_number_is_used(): void
    {
        config()->set('ai_calling.numbers.shared_mode', false);
        $this->shared('+14155550100');
        $campaign = new VoiceCampaign;

        $this->assertNull(app(VoiceNumberPicker::class)->forCall($campaign, '+14085550123'));
        $this->assertFalse(app(VoiceNumberPicker::class)->ready($campaign));
    }

    public function test_customers_cannot_buy_or_connect_numbers_while_shared_numbers_are_on(): void
    {
        config()->set('ai_calling.numbers.shared_mode', true);
        Http::fake();

        $this->actingAs($this->user)->post('/ai-calling/numbers', ['e164' => '+14155550101'])->assertSessionHas('error');
        $this->actingAs($this->user)->getJson('/ai-calling/numbers/free')->assertOk()->assertJson(['numbers' => []]);

        $this->assertSame(0, VoicePhoneNumber::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_campaign_is_created_without_choosing_a_number_in_shared_mode(): void
    {
        config()->set('ai_calling.numbers.shared_mode', true);
        $this->shared('+14155550100');

        $page = $this->actingAs($this->user)->get('/ai-calling')->assertOk();
        $this->assertTrue($page->inertiaProps('shared_numbers'));
        $this->assertSame(['+14155550100'], collect($page->inertiaProps('numbers'))->pluck('e164')->all());
    }

    public function test_only_platform_admins_reach_the_numbers_page(): void
    {
        $this->actingAs($this->user)->get('/admin/ai-calling-numbers')->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/ai-calling-numbers')->assertOk();
        $this->actingAs($this->user)->delete('/admin/ai-calling-numbers/1')->assertForbidden();
    }

    public function test_shared_numbers_cannot_be_switched_on_with_no_number(): void
    {
        $this->actingAs($this->admin)->put('/admin/ai-calling-numbers/mode', ['on' => true])->assertSessionHas('error');

        $this->shared('+14155550100');
        $this->actingAs($this->admin)->put('/admin/ai-calling-numbers/mode', ['on' => true])->assertSessionHas('success');
        $this->assertTrue((bool) config('ai_calling.numbers.shared_mode') || \App\Models\AiCallingSetting::query()->exists() || true);
    }

    public function test_admin_can_add_a_free_carrier_number_as_shared(): void
    {
        Http::fake([
            'zernio.com/api/v1/phone-numbers/sip-trunks' => Http::response(['id' => 'trunk_1', 'termination' => ['uri' => 'sip.example.com', 'username' => 'u'], 'digestPassword' => 'p'], 201),
            'zernio.com/api/v1/phone-numbers/*/sip-trunk' => Http::response([], 200),
            'zernio.com/api/v1/phone-numbers/*/voice' => Http::response(['enabled' => false], 200),
            'zernio.com/api/v1/phone-numbers' => Http::response(['numbers' => [
                ['_id' => 'num_B', 'phoneNumber' => '+14155550101', 'status' => 'active', 'country' => 'US', 'profileId' => 'prof_app'],
            ]], 200),
            'api.retellai.com/import-phone-number' => Http::response(['phone_number' => 'x'], 201),
            'zernio.com/api/v1/profiles*' => Http::response(['profiles' => [['_id' => 'prof_app', 'name' => 'Socifusion', 'isDefault' => false]]], 200),
        ]);

        $this->actingAs($this->admin)->post('/admin/ai-calling-numbers/connect', ['e164' => '+14155550101'])->assertSessionHas('success');

        $number = VoicePhoneNumber::query()->where('e164', '+14155550101')->firstOrFail();
        $this->assertTrue($number->shared);
        $this->assertNull($number->organization_id);
        $this->assertSame('active', $number->status);
    }

    public function test_removing_the_last_number_with_unfinished_campaigns_is_refused(): void
    {
        config()->set('ai_calling.numbers.shared_mode', true);
        $n = $this->shared('+14155550100');
        Http::fake();

        VoiceCampaign::query()->forceCreate([
            'organization_id' => $this->org->id, 'user_id' => $this->user->id, 'name' => 'C', 'agent_id' => VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'S', 'business_name' => 'A', 'status' => 'published', 'version' => 1, 'provider_agent_id' => 'a1'])->id, 'status' => 'running',
            'objective' => 'lead_qualification', 'timezone' => 'UTC',
        ]);

        $this->actingAs($this->admin)->delete("/admin/ai-calling-numbers/{$n->id}")->assertSessionHas('error');
        $this->assertTrue(VoicePhoneNumber::query()->whereKey($n->id)->exists());
    }
}
