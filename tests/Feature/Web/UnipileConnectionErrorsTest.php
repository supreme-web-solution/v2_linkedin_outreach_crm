<?php

namespace Tests\Feature\Web;

use App\Http\Controllers\Web\OnboardingWebController;
use App\Models\User;
use App\Models\V2IntegrationAccount;
use App\Models\V2ProviderEvent;
use App\V2\Ai\Services\OnboardingWizardService;
use App\V2\Integrations\Unipile\UnipileException;
use App\V2\Integrations\Unipile\UnipileProvider;
use App\V2\Services\ChannelConnectionService;
use App\V2\Services\LinkedInConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UnipileConnectionErrorsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.unipile.base_url', 'https://unipile.test/v2');
        config()->set('services.unipile.api_key', 'test-key');
        config()->set('services.unipile.mock', false);
        Mail::fake();

        $this->user = User::factory()->create();
    }

    public function test_a_locked_organization_leaves_connected_accounts_alone(): void
    {
        $account = $this->account();
        $this->fakeLocked();

        try {
            app(LinkedInConnectionService::class)->verifyAccount($account);
            $this->fail('The lookup should surface the error.');
        } catch (\Throwable) {
        }

        foreach (['linkedin', 'whatsapp'] as $channel) {
            try {
                app(ChannelConnectionService::class)->createHostedAuthLink($this->user, $channel === 'linkedin' ? 'linkedin' : $channel);
            } catch (\Throwable) {
            }
        }

        $account->refresh();
        $this->assertSame('active', $account->status);
        $this->assertSame('acc_1', $account->getUnipileAccountId());
    }

    public function test_the_connect_button_does_not_say_why_the_service_refused_us(): void
    {
        $this->fakeLocked();

        $this->actingAs($this->user)
            ->post('/integrations/channels/whatsapp/connect')
            ->assertRedirect('/integrations')
            ->assertSessionHas('error', 'Connection could not be completed. Please try again or contact your administrator.');
    }

    public function test_an_account_lookup_reports_why_the_service_refused_us(): void
    {
        $this->fakeLocked();

        try {
            app(UnipileProvider::class)->getAccount('acc_1');
            $this->fail('The lookup should surface the error.');
        } catch (UnipileException $e) {
            $this->assertSame('api/insufficient_permissions', $e->type());
            $this->assertStringContainsString('Organization locked', $e->getMessage());
        }
    }

    public function test_onboarding_connect_does_not_show_the_raw_service_error(): void
    {
        $this->fakeLocked();
        $this->user->forceFill(['current_organization_id' => 1])->save();

        $request = Request::create('/onboarding/connect/whatsapp', 'POST');
        $this->actingAs($this->user);

        $response = app(OnboardingWebController::class)
            ->connect($request, app(OnboardingWizardService::class), 'whatsapp');

        $data = $response->getData(true);
        $this->assertSame('Connection could not be completed. Please try again or contact your administrator.', $data['message']);
        $this->assertArrayNotHasKey('hint', $data);
    }

    public function test_an_account_cleared_by_the_old_bug_is_restored_when_it_still_exists(): void
    {
        $account = $this->account([
            'status' => 'disconnected',
            'meta' => ['cleared_stale_unipile_id' => 'acc_1', 'live_status' => 'disconnected'],
        ]);
        Http::fake(['unipile.test/v2/accounts/acc_1' => Http::response(['id' => 'acc_1', 'status' => 'running'])]);

        app(LinkedInConnectionService::class)->verifyAccount($account);

        $account->refresh();
        $this->assertSame('active', $account->status);
        $this->assertSame('acc_1', $account->getUnipileAccountId());
    }

    public function test_a_signed_out_account_is_marked_disconnected(): void
    {
        $account = $this->account();
        Http::fake(['unipile.test/v2/accounts/acc_1' => Http::response(['id' => 'acc_1', 'status' => 'disconnected'])]);

        app(LinkedInConnectionService::class)->verifyAccount($account);

        $this->assertSame('disconnected', $account->fresh()->status);
    }

    public function test_a_failed_sign_in_is_reported_to_the_user(): void
    {
        $this->actingAs($this->user)
            ->get('/integrations?connected=1&channel=whatsapp&error_type=api%2Ftimeout&error_title=Timed+out')
            ->assertRedirect('/integrations')
            ->assertSessionHas('error');
    }

    public function test_another_users_account_id_cannot_be_claimed(): void
    {
        $this->account();
        Http::fake();

        $this->actingAs(User::factory()->create())
            ->get('/integrations?connected=1&channel=linkedin&account_id=acc_1')
            ->assertSessionHas('error');

        $this->assertSame(1, V2IntegrationAccount::query()->count());
    }

    public function test_a_signed_webhook_links_a_new_account_through_state(): void
    {
        config()->set('services.unipile.webhook_secret', 'whsec');
        $body = json_encode([
            'id' => 'evt_1', 'type' => 'account.add', 'account_id' => 'acc_new', 'account_provider' => 'whatsapp',
            'payload' => ['account' => ['id' => 'acc_new'], 'state' => 'uid:'.$this->user->id.':channel:whatsapp'],
        ]);
        $time = (string) time();
        $signature = 't='.$time.',v0='.hash_hmac('sha256', $time.'.'.$body, 'whsec');

        $this->call('POST', '/unipile/callback', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_UNIPILE_SIGNATURE' => $signature,
        ], $body)->assertOk();

        $this->assertSame($this->user->id, (int) V2ProviderEvent::query()->value('user_id'));
        $this->assertSame('acc_new', V2IntegrationAccount::query()->where('provider', 'whatsapp')->value('provider_account_id'));
    }

    public function test_linkedin_first_messages_use_the_inbox_route_and_other_channels_do_not(): void
    {
        Http::fake(['*' => Http::response(['object' => 'ChatStarted', 'chat_id' => 'c1', 'message_id' => 'm1'])]);
        $provider = app(UnipileProvider::class);

        $provider->startChat(['attendee_ids' => ['ACoAAA1'], 'text' => 'Hi'], ['account_id' => 'acc_1']);
        $provider->startChat(['attendee_ids' => ['jane_doe'], 'text' => 'Hi'], ['account_id' => 'acc_1', 'channel' => 'instagram']);

        $urls = Http::recorded()->map(fn (array $pair) => $pair[0]->url())->all();
        $this->assertSame([
            'https://unipile.test/v2/acc_1/inboxes/CLASSIC_PRIMARY/chats/send',
            'https://unipile.test/v2/acc_1/chats/send',
        ], $urls);
    }

    public function test_sends_are_never_repeated_automatically(): void
    {
        Http::fake(['*' => Http::response(['title' => 'Server error'], 500)]);

        try {
            app(UnipileProvider::class)->sendMessage('c1', ['text' => 'Hi'], ['account_id' => 'acc_1']);
        } catch (\Throwable) {
        }

        Http::assertSentCount(1);
    }

    public function test_attachments_posts_events_and_sign_in_match_the_documented_shapes(): void
    {
        Http::fake(['*' => Http::response([])]);
        $provider = app(UnipileProvider::class);
        $file = tempnam(sys_get_temp_dir(), 'att');
        file_put_contents($file, 'hello');

        $provider->sendMessage('c1', ['_files' => [['path' => $file, 'filename' => 'a.txt', 'mime' => 'text/plain']]], ['account_id' => 'acc_1', 'owner_id' => '1']);
        $provider->createCalendarEvent('acc_1', 'cal', ['title' => 'Call', 'start' => ['date_time' => '2026-12-01T10:00:00', 'timezone' => 'UTC'], 'end' => ['date_time' => '2026-12-01T10:30:00', 'timezone' => 'UTC']]);
        $provider->connectWithCookie('cookie', 'agent', ['country' => 'NG']);

        [$message, $event, $auth] = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->all();
        unlink($file);

        $this->assertSame('', $message['text']);
        $this->assertSame(['filename' => 'a.txt', 'content_type' => 'text/plain', 'content' => base64_encode('hello')], $message['attachments'][0]);
        $this->assertArrayNotHasKey('owner_id', $message);
        $this->assertSame('datetime', $event['start']['type']);
        $this->assertSame([], $event['attendees']);
        $this->assertSame(['access_token' => 'cookie', 'user_agent' => 'agent'], $auth['credentials']);
        $this->assertSame('NG', $auth['config']['auto_proxy_config']['country']);
    }

    public function test_search_results_keep_the_persons_name(): void
    {
        Http::fake(['*' => Http::response(['data' => [['id' => 'ACoAAA1', 'display_name' => 'Jane Doe']]])]);

        $result = app(UnipileProvider::class)->searchPeople(['keywords' => 'founder', 'limit' => 1], ['account_id' => 'acc_1']);

        $this->assertSame('Jane Doe', UnipileProvider::extractListItems($result)[0]['full_name']);
    }

    private function account(array $attributes = []): V2IntegrationAccount
    {
        return V2IntegrationAccount::query()->create(array_merge([
            'user_id' => $this->user->id, 'provider' => 'linkedin', 'provider_account_id' => 'acc_1',
            'status' => 'active', 'meta' => ['unipile_account_id' => 'acc_1'],
        ], $attributes));
    }

    private function fakeLocked(): void
    {
        Http::fake([
            'unipile.test/v2/accounts/*' => Http::response(['type' => 'api/missing_authorization', 'title' => 'Hosted Auth Session is missing in the request'], 401),
            '*' => Http::response(['type' => 'api/insufficient_permissions', 'title' => 'Organization locked'], 403),
        ]);
    }
}
