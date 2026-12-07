<?php

namespace Tests\Feature\Billing;

use App\Mail\WelcomeLicenseMail;
use App\Models\User;
use App\Models\V2Product;
use Database\Seeders\ProductSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class JvzooProductAccessTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-jvzoo-secret';

    private const FULL = ['FE', 'Bundle', 'Reseller', 'AffiliateCampaignVault', 'ProfitMultiplier'];

    private const ENTERPRISE = ['FE', 'Reseller', 'WhiteLabel', 'WhiteLabelLicense', 'AffiliateOffers', 'FeatureRequest', 'VipSession', 'BlueprintVault'];

    private const PAGES = ['white-label-license', 'affiliate-offers', 'feature-requests', 'vip-activation-session', 'campaign-blueprint-vault'];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.jvzoo_secret', self::SECRET);
        config()->set('billing.require_entitlement', true);
        Mail::fake();
        $this->withoutVite();
    }

    public function test_seeder_syncs_new_products_and_removes_old_ones(): void
    {
        V2Product::query()->create(['product_id' => '455425', 'name' => 'Old FE', 'entitlements' => ['FE']]);

        $this->seed(ProductSeeder::class);

        $this->assertDatabaseMissing('v2_products', ['product_id' => '455425']);
        $this->assertEqualsCanonicalizing(
            ['466053', '466059', '467205', '467187', '467189', '467211'],
            V2Product::query()->pluck('product_id')->all()
        );
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function productProvider(): array
    {
        return [
            'FE' => ['466053', ['FE']],
            'FE + Reseller' => ['466059', ['FE', 'Reseller']],
            'Enterprise' => ['467205', self::ENTERPRISE],
            'Reseller 467187' => ['467187', ['Reseller']],
            'Reseller 467189' => ['467189', ['Reseller']],
            'DFY Agency Accelerator' => ['467211', ['DfyAgencyAccelerator']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('productProvider')]
    public function test_ipn_sale_grants_product_entitlements(string $productId, array $expected): void
    {
        $this->seed(ProductSeeder::class);

        $this->post('/webhooks/jvzoo', $this->ipn($productId, 'buyer@example.com', 'TX-'.$productId))
            ->assertOk();

        $user = User::query()->where('email', 'buyer@example.com')->firstOrFail();
        $this->assertEqualsCanonicalizing($expected, $user->entitlements);
        Mail::assertSent(WelcomeLicenseMail::class, fn ($mail) => $mail->hasTo('buyer@example.com'));
    }

    public function test_admin_can_assign_new_entitlements(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true, 'entitlements' => self::FULL]);
        $user = User::factory()->create(['entitlements' => ['FE']]);

        $this->actingAs($admin)->getJson("/admin/users/{$user->id}/permissions")
            ->assertOk()
            ->assertJsonPath('options', config('billing.entitlements'));

        $this->actingAs($admin)->put('/admin/users/entitlements', [
            'user_id' => $user->id,
            'entitlements' => ['FE', 'Reseller', 'AffiliateCampaignVault', 'ProfitMultiplier', 'OTO5'],
        ])->assertRedirect();

        $this->assertEqualsCanonicalizing(
            ['FE', 'Reseller', 'AffiliateCampaignVault', 'ProfitMultiplier'],
            $user->fresh()->entitlements
        );
    }

    public function test_addon_purchases_stack_on_existing_fe_access(): void
    {
        $this->seed(ProductSeeder::class);

        $this->post('/webhooks/jvzoo', $this->ipn('466053', 'stack@example.com', 'TX-1'))->assertOk();
        $this->post('/webhooks/jvzoo', $this->ipn('467187', 'stack@example.com', 'TX-2'))->assertOk();
        $this->post('/webhooks/jvzoo', $this->ipn('467211', 'stack@example.com', 'TX-3'))->assertOk();

        $user = User::query()->where('email', 'stack@example.com')->firstOrFail();
        $this->assertEqualsCanonicalizing(['FE', 'Reseller', 'DfyAgencyAccelerator'], $user->entitlements);

        $this->actingAs($user)->get('/reseller/users')->assertOk();
        $this->actingAs($user)->get('/upgrades/dfy-agency-accelerator')->assertOk();
        $this->actingAs($user)->get('/upgrades/affiliate-offers')->assertForbidden();
        $this->actingAs($user)->get('/bonus/dfy-campaign')->assertForbidden();
    }

    public function test_old_product_ids_are_rejected(): void
    {
        $this->seed(ProductSeeder::class);

        $this->post('/webhooks/jvzoo', $this->ipn('433885', 'old@example.com', 'TX-OLD'))
            ->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'old@example.com']);
    }

    public function test_fe_only_user_cannot_open_addon_or_bonus_pages(): void
    {
        $user = User::factory()->create(['entitlements' => ['FE']]);

        $this->actingAs($user)->get('/reseller/users')->assertForbidden();
        $this->actingAs($user)->get('/affiliate-campaign-vault')->assertForbidden();
        $this->actingAs($user)->get('/profit-multiplier')->assertForbidden();
        $this->actingAs($user)->get('/bonus/upsell-unlimited')->assertForbidden();
    }

    public function test_bundle_user_can_open_every_addon_and_bonus_page(): void
    {
        $user = User::factory()->create(['entitlements' => self::FULL]);

        foreach ([
            '/reseller/users',
            '/affiliate-campaign-vault',
            '/profit-multiplier',
            '/bonus/upsell-unlimited',
            '/bonus/market-agency-setup',
            '/bonus/dfy-campaign',
            '/bonus/coach-program',
            '/bonus/unlimited-traffic',
        ] as $url) {
            $this->actingAs($user)->get($url)->assertOk();
        }
    }

    public function test_enterprise_buyer_gets_the_five_pages_and_the_white_label_tool(): void
    {
        $this->seed(ProductSeeder::class);
        $this->post('/webhooks/jvzoo', $this->ipn('467205', 'vip@example.com', 'TX-VIP'))->assertOk();
        $buyer = User::query()->where('email', 'vip@example.com')->firstOrFail();
        Mail::assertSent(\App\Mail\WelcomeLicenseMail::class, fn ($mail) => str_contains($mail->render(), route('login')));

        $this->actingAs($buyer)->get('/dashboard')->assertInertia(fn ($page) => $page->has('upgradePages', 5));
        foreach (self::PAGES as $slug) {
            $this->actingAs($buyer)->get('/upgrades/'.$slug)->assertOk();
        }
        $this->actingAs($buyer)->get('/upgrades/dfy-agency-accelerator')->assertForbidden();
        $this->actingAs($buyer)->get('/reseller/white-label')->assertOk();

        $older = User::factory()->create(['entitlements' => self::FULL]);
        $this->actingAs($older)->get('/upgrades/affiliate-offers')->assertForbidden();
    }

    public function test_reset_to_fe_keeps_admins_switches_and_new_purchases(): void
    {
        $this->seed(ProductSeeder::class);
        $this->post('/webhooks/jvzoo', $this->ipn('467211', 'new@example.com', 'TX-NEW'))->assertOk();
        $old = User::factory()->create(['entitlements' => [...self::FULL, 'WhiteLabel']]);
        $none = User::factory()->create(['entitlements' => []]);
        $admin = User::factory()->create(['is_platform_admin' => true, 'entitlements' => self::FULL]);

        $this->artisan('billing:reset-to-fe')->assertSuccessful();
        $this->assertEqualsCanonicalizing([...self::FULL, 'WhiteLabel'], $old->fresh()->entitlements);

        $this->artisan('billing:reset-to-fe', ['--force' => true])->assertSuccessful();

        $this->assertEqualsCanonicalizing(['FE', 'WhiteLabel'], $old->fresh()->entitlements);
        $this->assertSame(['FE'], $none->fresh()->entitlements);
        $this->assertEqualsCanonicalizing(self::FULL, $admin->fresh()->entitlements);
        $this->assertEqualsCanonicalizing(['FE', 'DfyAgencyAccelerator'], User::query()->where('email', 'new@example.com')->firstOrFail()->entitlements);
    }

    public function test_legacy_oto_entitlements_are_migrated(): void
    {
        $legacyFull = User::factory()->create(['entitlements' => ['FE', 'OTO1', 'OTO2', 'OTO3', 'OTO4', 'OTO5', 'OTO6', 'OTO7', 'OTO8', 'Bundle']]);
        $legacyReseller = User::factory()->create(['entitlements' => ['FE', 'OTO5']]);
        $legacyOtos = User::factory()->create(['entitlements' => ['FE', 'OTO2', 'OTO7']]);
        $feOnly = User::factory()->create(['entitlements' => ['FE']]);

        $migration = require database_path('migrations/2026_10_09_080000_migrate_legacy_oto_entitlements.php');
        $migration->up();

        $this->assertEqualsCanonicalizing(self::FULL, $legacyFull->fresh()->entitlements);
        $this->assertEqualsCanonicalizing(['FE', 'Reseller'], $legacyReseller->fresh()->entitlements);
        $this->assertEqualsCanonicalizing(['FE'], $legacyOtos->fresh()->entitlements);
        $this->assertEqualsCanonicalizing(['FE'], $feOnly->fresh()->entitlements);
    }

    /**
     * @return array<string, string>
     */
    private function ipn(string $productId, string $email, string $transactionId): array
    {
        $fields = [
            'ccustemail' => $email,
            'ccustname' => 'Buyer',
            'cproditem' => $productId,
            'ctransaction' => 'SALE',
            'ctransreceipt' => $transactionId,
        ];

        $keys = array_keys($fields);
        sort($keys);
        $pop = '';
        foreach ($keys as $key) {
            $pop .= $fields[$key].'|';
        }
        $pop .= self::SECRET;

        $fields['cverify'] = strtoupper(substr(sha1($pop), 0, 8));

        return $fields;
    }
}
