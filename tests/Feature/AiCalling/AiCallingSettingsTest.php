<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAuditLog;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSetting;
use App\Models\VoiceUsageLedger;
use App\V2\Voice\AiCallingSettings;
use App\V2\Voice\NumberSetupException;
use App\V2\Voice\VoiceCredits;
use App\V2\Voice\VoiceNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiCallingSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_platform_admin' => true, 'entitlements' => ['FE']]);
    }

    private function orgWithOwner(): array
    {
        $user = User::factory()->create(['entitlements' => ['FE']]);
        $org = V2Organization::query()->create(['name' => 'Org '.$user->id, 'slug' => 's-'.$user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $user->forceFill(['current_organization_id' => $org->id])->save();

        return [$user->fresh(), $org];
    }

    public function test_only_platform_admins_can_open_or_change_settings(): void
    {
        [$user] = $this->orgWithOwner();

        $this->actingAs($user)->get('/admin/ai-calling-settings')->assertForbidden();
        $this->actingAs($user)->put('/admin/ai-calling-settings', ['unlimited' => true])->assertForbidden();
        $this->actingAs($this->admin())->get('/admin/ai-calling-settings')->assertOk()
            ->assertInertia(fn ($p) => $p->has('settings', count(AiCallingSettings::definitions())));
    }

    public function test_saved_values_override_the_defaults_and_can_be_reset(): void
    {
        $admin = $this->admin();
        config()->set('ai_calling.billing.unlimited', false);

        $this->actingAs($admin)->put('/admin/ai-calling-settings', [
            'unlimited' => true, 'max_numbers' => 7, 'number_monthly_fee_credits' => 12.5, 'support_email' => 'help@example.com',
        ])->assertSessionHas('success');

        $this->assertTrue(config('ai_calling.billing.unlimited'));
        $this->assertSame(7, config('ai_calling.numbers.max_per_organization'));
        $this->assertSame(12.5, config('ai_calling.numbers.monthly_fee_credits'));
        $this->assertSame('help@example.com', config('ai_calling.billing.support_email'));

        // The overrides are stored, so a fresh request (boot) applies them again.
        config()->set('ai_calling.numbers.max_per_organization', 3);
        app(AiCallingSettings::class)->applyToConfig();
        $this->assertSame(7, config('ai_calling.numbers.max_per_organization'));

        $this->actingAs($admin)->put('/admin/ai-calling-settings', ['max_numbers' => null])->assertSessionHas('success');
        $this->assertDatabaseMissing('ai_calling_settings', ['key' => 'max_numbers']);
        $this->assertDatabaseHas('ai_calling_settings', ['key' => 'unlimited']);
    }

    public function test_invalid_values_are_rejected(): void
    {
        $this->actingAs($this->admin())->put('/admin/ai-calling-settings', ['max_numbers' => -4, 'support_email' => 'nope'])
            ->assertSessionHasErrors(['max_numbers', 'support_email']);
    }

    public function test_workspaces_show_emails_and_can_be_searched_by_them(): void
    {
        [$owner, $org] = $this->orgWithOwner();
        [, $other] = $this->orgWithOwner();
        $owner->forceFill(['email' => 'owner@acme.test'])->save();
        $member = User::factory()->create(['email' => 'zed.member@acme.test']);
        $removed = User::factory()->create(['email' => 'gone@acme.test']);
        V2OrganizationUser::query()->create(['organization_id' => $org->id, 'user_id' => $member->id, 'role' => 'member', 'capabilities' => ['*'], 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $org->id, 'user_id' => $removed->id, 'role' => 'member', 'capabilities' => ['*'], 'status' => 'inactive']);
        $admin = $this->admin();

        $search = fn (string $q) => $this->actingAs($admin)->get('/admin/ai-calling-settings?q='.urlencode($q))->assertOk();

        // By the owner's email: the owner is listed first, removed members not at all.
        $search('owner@acme')->assertInertia(fn ($p) => $p->has('orgs', 1)
            ->where('orgs.0.id', $org->id)
            ->where('orgs.0.emails', ['owner@acme.test', 'zed.member@acme.test']));
        // By a team member's email: the one that matched is shown first.
        $search('zed.member')->assertInertia(fn ($p) => $p->has('orgs', 1)
            ->where('orgs.0.emails.0', 'zed.member@acme.test'));
        $search('gone@acme')->assertInertia(fn ($p) => $p->has('orgs', 0));
        // Searching by name still works.
        $search($other->name)->assertInertia(fn ($p) => $p->has('orgs', 1)->where('orgs.0.id', $other->id));

        // The credits page searches the same way.
        $this->actingAs($admin)->get('/admin/ai-calling-credits?q=zed.member')->assertOk()
            ->assertInertia(fn ($p) => $p->has('orgs', 1)
                ->where('orgs.0.id', $org->id)
                ->where('orgs.0.emails', ['zed.member@acme.test', 'owner@acme.test']));
        $this->actingAs($admin)->get('/admin/ai-calling-credits?q=gone%40acme')
            ->assertInertia(fn ($p) => $p->has('orgs', 0));
    }

    public function test_a_workspace_can_be_unlimited_while_the_platform_uses_credits(): void
    {
        config()->set('ai_calling.billing.unlimited', false);
        [, $vip] = $this->orgWithOwner();
        [, $normal] = $this->orgWithOwner();

        $this->actingAs($this->admin())->put('/admin/ai-calling-settings/organization', ['organization_id' => $vip->id, 'unlimited' => 'on', 'max_numbers' => 10])->assertSessionHas('success');

        $credits = app(VoiceCredits::class);
        $this->assertTrue($credits->unlimited($vip->id));
        $this->assertFalse($credits->unlimited($normal->id));
        $this->assertSame(10, app(AiCallingSettings::class)->forOrganization($vip->id)['max_numbers']);
        $this->assertTrue(VoiceAuditLog::query()->where('organization_id', $vip->id)->where('action', 'org_settings_changed')->exists());

        $this->actingAs($this->admin())->put('/admin/ai-calling-settings/organization', ['organization_id' => $vip->id, 'unlimited' => 'default', 'max_numbers' => null]);
        $this->assertFalse($credits->unlimited($vip->id));
        $this->assertNull(VoiceSetting::query()->where('organization_id', $vip->id)->value('unlimited'));
    }

    public function test_number_fee_is_charged_once_a_month_skipped_when_unlimited_and_needs_credits_first(): void
    {
        config()->set('ai_calling.billing.unlimited', false);
        config()->set('ai_calling.numbers.monthly_fee_credits', 25);
        [, $org] = $this->orgWithOwner();
        $credits = app(VoiceCredits::class);
        $number = VoicePhoneNumber::query()->create(['organization_id' => $org->id, 'e164' => '+14155550100', 'status' => 'active']);

        // Not enough credits to take a new number.
        config()->set('ai_calling.retell.api_key', 'k');
        config()->set('ai_calling.zernio.api_key', 'z');
        Http::fake(['zernio.com/api/v1/phone-numbers' => Http::response(['numbers' => [['_id' => 'n1', 'phoneNumber' => '+14155550199', 'status' => 'active', 'country' => 'US']]])]);
        try {
            app(VoiceNumberService::class)->connectFree($org->id, '+14155550199');
            $this->fail('Expected a credits message');
        } catch (NumberSetupException $e) {
            $this->assertStringContainsString('Add credits first', $e->getMessage());
        }

        $credits->grant($org->id, 100);
        $this->assertSame(25.0, $credits->chargeNumberFee($number));
        $this->assertSame(0.0, $credits->chargeNumberFee($number->fresh()), 'only once per month');
        $this->assertSame(75.0, $credits->balance($org->id));
        $this->assertSame('number_fee', VoiceUsageLedger::query()->where('type', 'number_fee')->value('type'));

        $this->travel(32)->days();
        $this->assertSame(25.0, $credits->chargeNumberFee($number->fresh()), 'renews after a month');

        config()->set('ai_calling.billing.unlimited', true);
        $this->travel(32)->days();
        $this->assertSame(0.0, $credits->chargeNumberFee($number->fresh()), 'free in unlimited mode');
    }

    public function test_workspace_number_limit_uses_the_override(): void
    {
        config()->set('ai_calling.numbers.max_per_organization', 1);
        config()->set('ai_calling.retell.api_key', 'k');
        config()->set('ai_calling.zernio.api_key', 'z');
        [, $org] = $this->orgWithOwner();
        VoicePhoneNumber::query()->create(['organization_id' => $org->id, 'e164' => '+14155550100', 'status' => 'active']);
        VoiceSetting::query()->create(['organization_id' => $org->id, 'max_numbers' => 5]);
        Http::fake(['zernio.com/api/v1/phone-numbers' => Http::response(['numbers' => [['_id' => 'n1', 'phoneNumber' => '+14155550199', 'status' => 'active', 'profileId' => 'prof_app']]]),
            'zernio.com/api/v1/profiles*' => Http::response(['profiles' => [['_id' => 'prof_app', 'name' => 'Socifusion']]]),
            'zernio.com/api/v1/phone-numbers/sip-trunks' => Http::response(['id' => 't1', 'termination' => ['uri' => 'x', 'username' => 'u'], 'digestPassword' => 'p']),
            'zernio.com/api/v1/phone-numbers/*/sip-trunk' => Http::response([]),
            'zernio.com/api/v1/phone-numbers/*/voice' => Http::response([]),
            'api.retellai.com/*' => Http::response([])]);

        $number = app(VoiceNumberService::class)->connectFree($org->id, '+14155550199');

        $this->assertSame('active', $number->status);
    }
}
