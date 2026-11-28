<?php

namespace Tests\Feature\Web;

use App\Models\AppErrorLog;
use App\Models\User;
use App\Models\V2IntegrationAccount;
use App\V2\Integrations\Unipile\UnipileProvider;
use App\V2\Services\AppErrorRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

class ErrorLogTest extends TestCase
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

        $this->user = User::factory()->create(['name' => 'Ada Customer']);
    }

    public function test_a_failed_connect_is_one_entry_saying_who_did_what_and_why(): void
    {
        $this->fakeLocked();

        $this->actingAs($this->user)->post('/integrations/channels/whatsapp/connect');
        $this->actingAs($this->user)->post('/integrations/channels/whatsapp/connect');

        // The app also logs the same failure; it must not appear twice.
        $this->assertSame(1, AppErrorLog::query()->count());
        $log = AppErrorLog::query()->firstOrFail();
        $this->assertSame('Unipile', $log->source);
        $this->assertSame($this->user->id, $log->user_id);
        $this->assertSame('Connect a channel', $log->activity);
        $this->assertSame('POST /integrations/channels/whatsapp/connect', $log->page);
        $this->assertSame('whatsapp', $log->channel);
        $this->assertSame(403, $log->status);
        $this->assertSame('Organization locked', $log->title);
        $this->assertSame('POST unipile.test/v2/auth/link', $log->endpoint);
        $this->assertSame(2, $log->occurrences);
    }

    public function test_a_background_error_is_tied_to_the_owner_of_the_connected_account(): void
    {
        V2IntegrationAccount::query()->create([
            'user_id' => $this->user->id, 'provider' => 'linkedin', 'provider_account_id' => 'acc_1',
            'status' => 'active', 'meta' => ['unipile_account_id' => 'acc_1'],
        ]);
        $this->fakeLocked();

        try {
            app(UnipileProvider::class)->sendMessage('c1', ['text' => 'Private words'], ['account_id' => 'acc_1']);
        } catch (\Throwable) {
        }

        $log = AppErrorLog::query()->firstOrFail();
        $this->assertSame($this->user->id, $log->user_id);
        $this->assertSame('linkedin', $log->channel);
        $this->assertSame('acc_1', $log->account_id);
        $this->assertStringNotContainsString('Private words', $this->stored());
    }

    public function test_every_outside_service_is_covered_without_keeping_secrets(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['error' => ['message' => 'Incorrect API key provided: sk-proj-abcdefghijklmnop1234', 'type' => 'invalid_request_error']], 401),
            'api.telegram.org/*' => Http::response('Bad gateway', 502),
        ]);

        Http::post('https://api.openai.com/v1/chat/completions', ['prompt' => 'Private words']);
        Http::get('https://api.telegram.org/bot12345:AAHsecretsecretsecret/getMe?token=query-secret');

        $openai = AppErrorLog::query()->where('source', 'OpenAI')->firstOrFail();
        $this->assertSame('invalid_request_error', $openai->error_type);
        $this->assertStringContainsString('Incorrect API key provided: [hidden]', $openai->title);

        $other = AppErrorLog::query()->where('source', 'api.telegram.org')->firstOrFail();
        $this->assertSame(502, $other->status);
        $this->assertSame('GET api.telegram.org/{hidden}/getMe', $other->endpoint);

        foreach (['sk-proj', 'AAHsecret', 'query-secret', 'Private words'] as $secret) {
            $this->assertStringNotContainsString($secret, $this->stored());
        }
    }

    public function test_an_unreachable_service_is_recorded(): void
    {
        Http::fake(['*' => Http::failedConnection('cURL error 28: timed out')]);

        try {
            Http::get('https://api.retellai.com/list-agents');
        } catch (\Throwable $e) {
            report($e);
        }

        $this->assertSame(1, AppErrorLog::query()->count());
        $this->assertSame('Could not reach Retell', AppErrorLog::query()->value('title'));
    }

    public function test_logged_errors_are_recorded_and_ordinary_lines_are_not(): void
    {
        Log::info('Started', ['error' => 'not an error line']);
        Log::warning('Quota is getting low');
        Log::warning('[Media] upload failed', ['error' => 'Disk full', 'user_id' => $this->user->id]);
        report(new RuntimeException('Something broke'));

        $this->assertSame(['Disk full', 'Something broke'], AppErrorLog::query()->orderBy('id')->pluck('title')->all());
        $first = AppErrorLog::query()->orderBy('id')->firstOrFail();
        $this->assertSame('App', $first->source);
        $this->assertSame($this->user->id, $first->user_id);
        $this->assertStringContainsString('[Media] upload failed', (string) $first->detail);
        $this->assertStringContainsString('ErrorLogTest.php', (string) AppErrorLog::query()->latest('id')->value('detail'));
    }

    public function test_database_errors_do_not_keep_the_values_in_the_statement(): void
    {
        try {
            DB::insert('insert into missing_table (password) values (?)', ['hunter2-value']);
        } catch (\Throwable $e) {
            report($e);
        }

        $this->assertSame(1, AppErrorLog::query()->count());
        $this->assertStringNotContainsString('hunter2-value', $this->stored());
    }

    public function test_sign_in_secrets_are_neither_stored_nor_logged(): void
    {
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });
        Http::fake(['*' => Http::response(['type' => 'api/invalid_parameters', 'title' => 'Invalid parameters', 'detail' => 'bad value secret-cookie'], 400)]);

        try {
            app(UnipileProvider::class)->connectWithCookie('secret-cookie', 'agent');
        } catch (\Throwable) {
        }

        $this->assertNull(AppErrorLog::query()->firstOrFail()->detail);
        $this->assertStringNotContainsString('secret-cookie', $this->stored());
        // The provider's own reply is logged; what we sent must not be.
        $this->assertStringNotContainsString('"access_token":"secret-cookie"', implode("\n", $logged));
    }

    public function test_expected_lookup_misses_are_left_out(): void
    {
        Http::fake(['*' => Http::response([], 404)]);

        AppErrorRecorder::ignoring([404], fn () => Http::get('https://api.skrapp.io/find'));
        $this->assertSame(0, AppErrorLog::query()->count());

        Http::get('https://api.skrapp.io/find');
        $this->assertSame(1, AppErrorLog::query()->count());
    }

    public function test_a_sign_in_that_failed_on_the_provider_page_is_recorded(): void
    {
        $this->actingAs($this->user)
            ->get('/integrations?connected=1&channel=telegram&error_type=api%2Ftimeout&error_title=Timed+out');

        $log = AppErrorLog::query()->firstOrFail();
        $this->assertSame($this->user->id, $log->user_id);
        $this->assertSame('telegram', $log->channel);
        $this->assertSame('Timed out', $log->title);
    }

    public function test_only_platform_admins_can_read_or_clear_the_log(): void
    {
        $this->fakeLocked();
        $this->actingAs($this->user)->post('/integrations/channels/whatsapp/connect');

        $this->actingAs($this->user)->get('/admin/error-log')->assertForbidden();
        $this->actingAs($this->user)->delete('/admin/error-log')->assertForbidden();
        $this->assertSame(1, AppErrorLog::query()->count());

        $admin = User::factory()->create(['is_platform_admin' => true]);

        $this->actingAs($admin)
            ->get('/admin/error-log?q=Ada')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/ErrorLog')
                ->where('logs.total', 1)
                ->where('logs.data.0.user.name', 'Ada Customer')
                ->where('sources', ['Unipile']));

        $this->actingAs($admin)
            ->get('/admin/error-log?source=OpenAI')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('logs.total', 0));

        $this->actingAs($admin)->delete('/admin/error-log')->assertRedirect('/admin/error-log');
        $this->assertSame(0, AppErrorLog::query()->count());
    }

    private function stored(): string
    {
        return (string) json_encode(AppErrorLog::query()->get()->toArray());
    }

    private function fakeLocked(): void
    {
        Http::fake([
            '*' => Http::response(['type' => 'api/insufficient_permissions', 'title' => 'Organization locked'], 403),
        ]);
    }
}
