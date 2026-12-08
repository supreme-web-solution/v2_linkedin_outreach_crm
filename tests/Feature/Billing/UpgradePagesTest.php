<?php

namespace Tests\Feature\Billing;

use App\Models\FeatureRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UpgradePagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.require_entitlement' => true, 'billing.platform_admin_emails' => [], 'mail.default' => 'array']);
        $this->withoutVite();
    }

    private const IDEA = ['type' => 'Integration', 'title' => 'Connect my CRM', 'details' => 'So leads sync.'];

    public function test_a_request_is_saved_and_sent_to_admins(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true, 'entitlements' => ['FE']]);
        $buyer = User::factory()->create(['entitlements' => ['FE', 'FeatureRequest']]);

        $this->actingAs($buyer)->post('/upgrades/feature-requests', self::IDEA)->assertSessionHas('success');

        $this->assertDatabaseHas('feature_requests', ['user_id' => $buyer->id, 'title' => 'Connect my CRM']);
        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertSame($admin->email, $messages->first()->getEnvelope()->getRecipients()[0]->getAddress());

        $this->actingAs($admin)->get('/admin/feature-requests')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('requests.data.0.email', $buyer->email));
        $this->actingAs($buyer)->get('/admin/feature-requests')->assertForbidden();
    }

    public function test_only_buyers_can_send_a_request_or_get_the_download(): void
    {
        $other = User::factory()->create(['entitlements' => ['FE']]);

        $this->actingAs($other)->post('/upgrades/feature-requests', self::IDEA)->assertForbidden();
        $this->actingAs($other)->get('/upgrades/campaign-blueprint-vault')->assertForbidden();
        $this->assertSame(0, FeatureRequest::query()->count());

        $buyer = User::factory()->create(['entitlements' => ['FE', 'BlueprintVault']]);
        $this->actingAs($buyer)->get('/upgrades/campaign-blueprint-vault')
            ->assertInertia(fn (Assert $page) => $page->where('downloadUrl', config('billing.upgrade_pages.BlueprintVault.props.downloadUrl')));
    }
}
