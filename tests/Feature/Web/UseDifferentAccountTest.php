<?php

namespace Tests\Feature\Web;

use App\Models\User;
use App\Models\V2IntegrationAccount;
use App\V2\Services\ChannelConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UseDifferentAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.unipile.base_url', 'https://unipile.test/v2');
        config()->set('services.unipile.api_key', 'test-key');
        config()->set('services.unipile.mock', false);

        $this->user = User::factory()->create();
        V2IntegrationAccount::query()->create([
            'user_id' => $this->user->id, 'provider' => 'whatsapp', 'provider_account_id' => 'acc_old',
            'status' => 'active', 'meta' => ['unipile_account_id' => 'acc_old'],
        ]);

        Http::fake([
            'unipile.test/v2/accounts/acc_old' => Http::response(['id' => 'acc_old', 'status' => 'running']),
            'unipile.test/v2/auth/link' => Http::response(['object' => 'HostedAuthLink', 'link' => 'https://hosted.test/x']),
        ]);
    }

    private function linkRequest(): array
    {
        $sent = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/auth/link'));

        return $sent->first()[0]->data();
    }

    public function test_connecting_again_reconnects_the_linked_account(): void
    {
        app(ChannelConnectionService::class)->createHostedAuthLink($this->user, 'whatsapp');

        $payload = $this->linkRequest();
        $this->assertSame('acc_old', $payload['account_id']);
        $this->assertArrayNotHasKey('providers', $payload);
    }

    public function test_a_different_account_starts_a_fresh_sign_in_for_any_channel(): void
    {
        app(ChannelConnectionService::class)->createHostedAuthLink($this->user, 'whatsapp', null, '/integrations?connected=1', '/integrations?error=1', true);

        $payload = $this->linkRequest();
        $this->assertArrayNotHasKey('account_id', $payload);
        $this->assertSame('whatsapp', $payload['providers']);
    }

    public function test_the_connect_button_passes_the_choice_on(): void
    {
        $this->actingAs($this->user)->post('/integrations/channels/whatsapp/connect', ['new_account' => true])
            ->assertRedirect('https://hosted.test/x');

        $this->assertArrayNotHasKey('account_id', $this->linkRequest());
    }

    public function test_signing_in_with_a_different_account_replaces_the_old_one(): void
    {
        Http::fake([
            'unipile.test/v2/accounts/acc_new' => Http::response(['id' => 'acc_new', 'provider' => 'whatsapp', 'status' => 'running']),
            'unipile.test/v2/accounts/acc_old' => Http::response([], 200),
        ]);

        app(ChannelConnectionService::class)->completeHostedConnection($this->user, 'acc_new', 'whatsapp');

        $this->assertSame(1, V2IntegrationAccount::query()->where('provider', 'whatsapp')->count());
        $this->assertSame('acc_new', V2IntegrationAccount::query()->where('provider', 'whatsapp')->value('provider_account_id'));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/accounts/acc_old'));
    }
}
