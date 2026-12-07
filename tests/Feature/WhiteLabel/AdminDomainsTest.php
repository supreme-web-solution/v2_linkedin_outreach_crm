<?php

namespace Tests\Feature\WhiteLabel;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

class AdminDomainsTest extends WhiteLabelTestCase
{
    private function fakeCloudflare(): void
    {
        Http::fake(fn (Request $request) => Http::response(['success' => true, 'result' => $request->method() === 'GET' ? [
            ['id' => 'cf-1', 'hostname' => 'app.acme.com', 'status' => 'active', 'ssl' => ['status' => 'active']],
            ['id' => 'cf-old', 'hostname' => 'old.gone.com', 'status' => 'pending'],
        ] : ['id' => 'x']]));
    }

    private function admin(): \App\Models\User
    {
        return $this->account(['FE'], ['is_platform_admin' => true]);
    }

    public function test_admin_sees_each_domain_its_status_and_account(): void
    {
        $this->fakeCloudflare();
        $owner = $this->reseller();
        $this->brand($owner, attributes: ['cloudflare_hostname_id' => 'cf-1', 'cloudflare_status' => 'active', 'cloudflare_ssl_status' => 'active']);

        $this->actingAs($this->admin())->get('/admin/domains')
            ->assertInertia(fn (Assert $page) => $page->component('admin/Domains')
                ->where('domains.0.domain', 'app.acme.com')
                ->where('domains.0.status', 'live')
                ->where('domains.0.account.email', $owner->email)
                ->has('unlinked', 1)
                ->where('unlinked.0.hostname', 'old.gone.com'));
    }

    public function test_only_unlinked_hostnames_can_be_deleted_by_id(): void
    {
        $this->fakeCloudflare();
        $this->brand($this->reseller(), attributes: ['cloudflare_hostname_id' => 'cf-1']);
        $this->actingAs($this->admin());

        $this->delete('/admin/domains/unlinked/cf-1')->assertNotFound();
        $this->delete('/admin/domains/unlinked/cf-old')->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/cf-old'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/cf-1'));
    }

    public function test_admin_can_disconnect_a_domain(): void
    {
        $this->fakeCloudflare();
        $brand = $this->brand($this->reseller(), attributes: ['cloudflare_hostname_id' => 'cf-1']);

        $this->actingAs($this->admin())->delete("/admin/domains/{$brand->id}");

        $this->assertNull($brand->refresh()->domain);
    }

    public function test_others_cannot_open_the_list(): void
    {
        $this->actingAs($this->reseller())->get('/admin/domains')->assertForbidden();
    }
}
