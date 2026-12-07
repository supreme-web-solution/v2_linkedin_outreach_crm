<?php

namespace Tests\Feature\WhiteLabel;

use App\Models\User;
use App\Models\WhiteLabel;
use App\V2\Services\UserBootstrapService;
use App\V2\WhiteLabel\BrandContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class WhiteLabelTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach Cloudflare or a resolver for real.
        Http::preventStrayRequests();

        config([
            'app.url' => 'https://app.platform.com',
            'app.name' => 'Platform',
            'billing.require_entitlement' => true,
            'billing.platform_admin_emails' => [],
            'whitelabel.cname_target' => 'connect.platform.com',
            'whitelabel.app_hosts' => [],
            'whitelabel.reserved_domains' => [],
            'whitelabel.strict_hosts' => null,
            'whitelabel.cloudflare.api_token' => 'test-token',
            'whitelabel.cloudflare.zone_id' => 'zone-1',
        ]);

        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        app(BrandContext::class)->clear();

        parent::tearDown();
    }

    protected function account(array $entitlements = ['FE'], array $attributes = []): User
    {
        $user = User::factory()->create(['entitlements' => $entitlements, ...$attributes]);
        app(UserBootstrapService::class)->ensurePersonalOrganization($user);

        return $user->fresh();
    }

    protected function reseller(array $attributes = []): User
    {
        return $this->account(['FE', 'WhiteLabel'], $attributes);
    }

    protected function brand(User $owner, string $domain = 'app.acme.com', array $attributes = []): WhiteLabel
    {
        return WhiteLabel::query()->create([
            'owner_user_id' => $owner->id,
            'brand_name' => 'Acme',
            'primary_color' => '#aa1155',
            'domain' => $domain,
            'verified_domain' => $domain,
            ...$attributes,
        ]);
    }
}
