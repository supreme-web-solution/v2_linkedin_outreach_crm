<?php

namespace Tests\Feature\WhiteLabel;

use App\Models\WhiteLabel;
use App\V2\Services\UserDeletionService;
use App\V2\WhiteLabel\CloudflareCustomHostnames;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

class DomainSetupTest extends WhiteLabelTestCase
{
    private const API = 'https://api.cloudflare.com/client/v4/zones/zone-1/custom_hostnames';

    /** @var array<string, list<string>> TXT records the fake DNS answers with. */
    private array $dns = [];

    private string $cloudflareStatus = 'pending';

    private function fakeInternet(): void
    {
        Http::fake(function (Request $request) {
            if (str_starts_with($request->url(), 'https://cloudflare-dns.com/')) {
                $values = $this->dns[$request['name']] ?? [];

                return Http::response(['Answer' => array_map(fn ($v) => ['data' => '"'.$v.'"'], $values)]);
            }

            return Http::response(['success' => true, 'result' => [
                'id' => 'cf-1',
                'hostname' => 'app.acme.com',
                'status' => $this->cloudflareStatus,
                'ssl' => ['status' => $this->cloudflareStatus],
            ]]);
        });
    }

    private function cloudflareCalls(): int
    {
        return Http::recorded(fn (Request $r) => str_starts_with($r->url(), self::API))->count();
    }

    public static function badDomains(): array
    {
        return [
            'localhost' => ['localhost'],
            'ip address' => ['203.0.113.7'],
            'private ip' => ['10.0.0.1'],
            'ipv6' => ['[::1]'],
            'internal name' => ['app.corp.internal'],
            'local name' => ['printer.office.local'],
            'single label' => ['intranet'],
            'apex' => ['acme.com'],
            'compound apex' => ['acme.co.uk'],
            'with port' => ['app.acme.com:8080'],
            'with user' => ['user@app.acme.com'],
            'wildcard' => ['*.acme.com'],
            'platform app' => ['app.platform.com'],
            'platform subdomain' => ['evil.platform.com'],
            'the target' => ['connect.platform.com'],
            'newline' => ["app.acme.com\nevil.com"],
        ];
    }

    #[DataProvider('badDomains')]
    public function test_unusable_domains_are_refused(string $domain): void
    {
        $owner = $this->reseller();
        $this->brand($owner, attributes: ['domain' => null, 'verified_domain' => null]);

        $this->actingAs($owner)->post('/reseller/white-label/domain', ['domain' => $domain])
            ->assertSessionHasErrors('domain');
        $this->assertNull(WhiteLabel::query()->first()->domain);
    }

    public function test_a_pasted_address_is_cleaned_up_and_shows_the_records(): void
    {
        $owner = $this->reseller();
        $brand = $this->brand($owner, attributes: ['domain' => null, 'verified_domain' => null]);

        $this->actingAs($owner)->post('/reseller/white-label/domain', ['domain' => 'https://App.Acme.com/login?x=1'])
            ->assertSessionHasNoErrors();

        $brand->refresh();
        $this->assertSame('app.acme.com', $brand->domain);
        $this->assertNull($brand->verified_domain);

        $this->get('/reseller/white-label')->assertInertia(fn ($page) => $page
            ->where('domain.records.0.name', '_app-verify.app.acme.com')
            ->where('domain.records.0.value', $brand->verification_token)
            ->where('domain.records.1.value', 'connect.platform.com'));
    }

    public function test_nothing_is_registered_until_ownership_is_proven(): void
    {
        $this->fakeInternet();
        $owner = $this->reseller();
        $brand = $this->brand($owner, attributes: ['verified_domain' => null, 'verification_token' => 'secret-1']);
        $this->dns['_app-verify.app.acme.com'] = ['someone-elses-token'];

        $this->actingAs($owner)->post('/reseller/white-label/domain/check');

        $this->assertNull($brand->refresh()->verified_domain);
        $this->assertSame(0, $this->cloudflareCalls());
    }

    public function test_proven_domain_is_registered_and_goes_live(): void
    {
        $this->fakeInternet();
        $owner = $this->reseller();
        $brand = $this->brand($owner, attributes: ['verified_domain' => null, 'verification_token' => 'secret-1']);
        $this->dns['_app-verify.app.acme.com'] = ['secret-1'];

        $this->actingAs($owner)->post('/reseller/white-label/domain/check');

        $brand->refresh();
        $this->assertSame('app.acme.com', $brand->verified_domain);
        $this->assertSame('cf-1', $brand->cloudflare_hostname_id);
        $this->assertFalse($brand->isLive());
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === self::API
            && $r['hostname'] === 'app.acme.com' && $r['ssl']['method'] === 'http'
            && $r->hasHeader('Authorization', 'Bearer test-token'));

        $this->cloudflareStatus = 'active';
        $this->artisan('whitelabel:refresh-domains')->assertSuccessful();

        $this->assertTrue($brand->refresh()->isLive());
        $this->assertNull($brand->domain_message);
    }

    public function test_a_verified_domain_cannot_be_taken_by_another_account(): void
    {
        $this->fakeInternet();
        $this->brand($this->reseller());
        $intruder = $this->reseller();
        $theirs = $this->brand($intruder, 'app.other.com', ['verified_domain' => null]);

        $this->actingAs($intruder)->post('/reseller/white-label/domain', ['domain' => 'app.acme.com'])
            ->assertSessionHasErrors('domain');

        // A claim made before the owner verified cannot be completed afterwards either.
        $theirs->forceFill(['domain' => 'app.acme.com', 'verification_token' => 'theirs'])->save();
        $this->dns['_app-verify.app.acme.com'] = ['theirs'];
        $this->actingAs($intruder)->post('/reseller/white-label/domain/check');

        $this->assertNull($theirs->refresh()->verified_domain);
        $this->assertSame(0, $this->cloudflareCalls());

        // Nor can removing the claim delete the real owner's hostname.
        $this->actingAs($intruder)->delete('/reseller/white-label/domain');
        $this->assertSame(0, $this->cloudflareCalls());
    }

    public function test_disconnecting_removes_the_hostname_and_stops_serving_it(): void
    {
        $this->fakeInternet();
        $owner = $this->reseller();
        $brand = $this->brand($owner, attributes: ['cloudflare_hostname_id' => 'cf-1']);
        $this->get('https://app.acme.com/login')->assertSee('data-app-name="Acme"', false);

        $this->actingAs($owner)->delete('https://app.platform.com/reseller/white-label/domain');

        $this->assertNull($brand->refresh()->verified_domain);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === self::API.'/cf-1');
        // The cached lookup is dropped at once.
        auth()->logout();
        $this->get('https://app.acme.com/login')->assertSee('data-app-name="Platform"', false);
    }

    public function test_cloudflare_errors_are_not_shown_to_customers(): void
    {
        Http::fake([
            'cloudflare-dns.com/*' => Http::response(['Answer' => [['data' => '"secret-1"']]]),
            'api.cloudflare.com/*' => Http::response(['success' => false, 'errors' => [['message' => 'zone quota 1456']]], 403),
        ]);
        $owner = $this->reseller();
        $brand = $this->brand($owner, attributes: ['verified_domain' => null, 'verification_token' => 'secret-1']);

        $this->actingAs($owner)->post('/reseller/white-label/domain/check')->assertRedirect();

        $this->assertStringNotContainsString('1456', $brand->refresh()->domain_message);
        $this->assertStringNotContainsString('Cloudflare', $brand->domain_message);
    }

    public function test_client_adopts_an_existing_hostname_and_tolerates_missing_ones(): void
    {
        Http::fake(function (Request $request) {
            if ($request->method() === 'POST') {
                return Http::response(['success' => false, 'errors' => [['message' => 'Duplicate']]], 409);
            }

            if (str_contains($request->url(), 'hostname=')) {
                return Http::response(['success' => true, 'result' => [['id' => 'old', 'hostname' => 'app.acme.com']]]);
            }

            return Http::response(['success' => false, 'errors' => []], 404);
        });
        $client = app(CloudflareCustomHostnames::class);

        $this->assertSame('old', $client->create('app.acme.com')['id']);
        $this->assertNull($client->get('gone'));
        $client->delete('gone');
    }

    public function test_domains_are_off_until_the_platform_is_configured(): void
    {
        config(['whitelabel.cloudflare.api_token' => null]);
        $owner = $this->reseller();
        $this->brand($owner, attributes: ['domain' => null, 'verified_domain' => null]);

        $this->actingAs($owner)->get('/reseller/white-label')
            ->assertInertia(fn ($page) => $page->where('domainsAvailable', false));
        $this->post('/reseller/white-label/domain', ['domain' => 'app.acme.com'])->assertNotFound();
    }

    public function test_only_enabled_accounts_manage_a_brand_and_only_their_own(): void
    {
        $this->actingAs($this->account())->get('/reseller/white-label')->assertForbidden();

        $first = $this->reseller();
        $this->brand($first);
        $second = $this->reseller();

        $this->actingAs($second)->get('/reseller/white-label')
            ->assertInertia(fn ($page) => $page->where('settings.brand_name', '')->where('domain', null));
        $this->post('/reseller/white-label', ['brand_name' => 'Second', 'appearance' => 'light']);

        $this->assertSame('Acme', WhiteLabel::query()->where('owner_user_id', $first->id)->value('brand_name'));
        $this->assertSame('Second', WhiteLabel::query()->where('owner_user_id', $second->id)->value('brand_name'));
    }

    public function test_only_the_enterprise_product_includes_white_label(): void
    {
        foreach ([['FE'], ['FE', 'Reseller'], ['FE', 'Bundle', 'Reseller']] as $entitlements) {
            $this->actingAs($this->account($entitlements))->get('/reseller/white-label')->assertForbidden();
        }

        $this->assertSame(['enterprise'], array_keys(array_filter(
            config('billing.bundles'),
            fn (array $bundle) => in_array('WhiteLabel', $bundle, true),
        )));
    }

    public function test_admin_switches_white_label_on_and_off_for_many_accounts(): void
    {
        $admin = $this->account(['FE'], ['is_platform_admin' => true]);
        $first = $this->account(['FE', 'Reseller']);
        $second = $this->account();
        $ids = [$first->id, $second->id];

        $this->actingAs($first)->put('/admin/users/licenses', ['license' => 'WhiteLabel', 'user_ids' => $ids, 'enabled' => true])->assertForbidden();

        $this->actingAs($admin)->put('/admin/users/licenses', ['license' => 'WhiteLabel', 'user_ids' => $ids, 'enabled' => true])->assertSessionHasNoErrors();
        $this->assertSame(['FE', 'Reseller', 'WhiteLabel'], $first->refresh()->entitlements);
        $this->assertSame(['FE', 'WhiteLabel'], $second->refresh()->entitlements);

        // Switching it off stops a live domain at once, cached or not.
        $this->brand($first);
        auth()->logout();
        $this->get('https://app.acme.com/login')->assertSee('data-app-name="Acme"', false);
        $this->actingAs($admin)->put('https://app.platform.com/admin/users/licenses', ['license' => 'WhiteLabel', 'user_ids' => [$first->id], 'enabled' => false]);
        auth()->logout();

        $this->assertSame(['FE', 'Reseller'], $first->refresh()->entitlements);
        $this->get('https://app.acme.com/login')->assertSee('data-app-name="Platform"', false);
    }

    public function test_admin_switches_every_account_at_once(): void
    {
        $admin = $this->account(['FE'], ['is_platform_admin' => true]);
        $others = [$this->account(), $this->reseller()];

        $this->actingAs($admin)->put('/admin/users/licenses', ['license' => 'WhiteLabel', 'all' => true, 'enabled' => true])->assertSessionHasNoErrors();
        foreach ($others as $user) {
            $this->assertContains('WhiteLabel', $user->refresh()->entitlements);
        }

        $this->put('/admin/users/licenses', ['license' => 'WhiteLabel', 'all' => true, 'enabled' => false]);
        foreach ($others as $user) {
            $this->assertNotContains('WhiteLabel', $user->refresh()->entitlements);
        }
        $this->get('/admin/users')->assertInertia(fn ($page) => $page->where('licenseCounts.WhiteLabel', 0)->where('userCount', 3));

        // Without "all", a list of accounts is still required.
        $this->put('/admin/users/licenses', ['license' => 'WhiteLabel', 'enabled' => true])->assertSessionHasErrors('user_ids');
    }

    public function test_admin_can_switch_it_on_from_the_licence_dialog(): void
    {
        $user = $this->account();

        $this->actingAs($this->account(['FE'], ['is_platform_admin' => true]))
            ->put('/admin/users/entitlements', ['user_id' => $user->id, 'entitlements' => ['FE', 'WhiteLabel']]);

        $this->actingAs($user->refresh())->get('/reseller/white-label')->assertOk();
    }

    public function test_brand_settings_and_images_are_saved_and_checked(): void
    {
        Storage::fake('local');
        $owner = $this->reseller();
        $this->actingAs($owner);

        $this->post('/reseller/white-label', ['brand_name' => 'Acme', 'appearance' => 'system', 'primary_color' => '#ffee88'])
            ->assertSessionHasErrors('primary_color');
        $this->post('/reseller/white-label', ['brand_name' => '<script>', 'appearance' => 'system'])
            ->assertSessionHasErrors('brand_name');
        $this->post('/reseller/white-label', [
            'brand_name' => 'Acme', 'appearance' => 'system',
            'logo' => UploadedFile::fake()->create('logo.svg', 2, 'image/svg+xml'),
        ])->assertSessionHasErrors('logo');

        $this->post('/reseller/white-label', [
            'brand_name' => 'Acme', 'appearance' => 'system', 'primary_color' => '#AA1155',
            'logo' => UploadedFile::fake()->image('logo.png', 64, 64),
        ])->assertSessionHasNoErrors();

        $brand = WhiteLabel::query()->firstOrFail();
        $this->assertSame('#aa1155', $brand->primary_color);
        $this->get($brand->assetUrl('logo'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get("/brand-assets/{$brand->id}/favicon")->assertNotFound();
    }

    public function test_deleting_the_owner_releases_the_domain(): void
    {
        $this->fakeInternet();
        $owner = $this->reseller();
        $this->brand($owner, attributes: ['cloudflare_hostname_id' => 'cf-1']);

        app(UserDeletionService::class)->delete($owner);

        $this->assertDatabaseCount('white_labels', 0);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE');
    }

    public function test_an_admin_gives_and_removes_ai_calling_in_bulk_but_never_the_app_itself(): void
    {
        $admin = $this->account(['FE'], ['is_platform_admin' => true]);
        $buyer = $this->account(['FE']);

        $this->actingAs($admin)->put('/admin/users/licenses', ['license' => 'AiCalling', 'all' => true, 'enabled' => true])->assertSessionHasNoErrors();
        $this->assertSame(['FE', 'AiCalling'], $buyer->refresh()->entitlements);

        $this->put('/admin/users/licenses', ['license' => 'AiCalling', 'user_ids' => [$buyer->id], 'enabled' => false]);
        $this->assertSame(['FE'], $buyer->refresh()->entitlements);

        $this->put('/admin/users/licenses', ['license' => 'FE', 'all' => true, 'enabled' => false])->assertSessionHasErrors('license');
    }
}
