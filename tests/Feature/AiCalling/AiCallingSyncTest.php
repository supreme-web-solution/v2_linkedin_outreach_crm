<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\VoiceAgent;
use App\Models\VoiceCallSession;
use App\Models\VoiceUsageLedger;
use App\V2\Voice\PublicUrl;
use App\V2\Voice\VoiceAgentService;
use App\V2\Voice\VoiceCallSync;
use App\V2\Voice\VoiceCredits;
use App\V2\Voice\ZernioVoiceClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiCallingSyncTest extends TestCase
{
    use RefreshDatabase;

    private V2Organization $org;

    private VoiceAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai_calling.retell.api_key', 'key_test');
        config()->set('ai_calling.retell.base_url', 'https://api.retellai.com');
        config()->set('ai_calling.billing.unlimited', false);

        $user = User::factory()->create();
        $this->org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'o-'.$user->id, 'status' => 'active']);
        $this->agent = VoiceAgent::query()->create([
            'user_id' => $user->id, 'organization_id' => $this->org->id, 'name' => 'Sarah', 'business_name' => 'ABC', 'template' => 'lead_qualifier',
        ]);
    }

    public function test_only_public_addresses_are_treated_as_reachable(): void
    {
        foreach (['http://localhost:8000', 'http://127.0.0.1:8000', 'http://192.168.1.4', 'http://crm.test', 'http://[::1]', ''] as $url) {
            config()->set('app.url', $url);
            $this->assertFalse(PublicUrl::reachable(), $url);
        }

        config()->set('app.url', 'https://app.example.com/');
        $this->assertSame('https://app.example.com', PublicUrl::base());
    }

    public function test_publishing_from_a_local_address_leaves_out_callbacks(): void
    {
        config()->set('app.url', 'http://127.0.0.1:8000');
        $this->fakePublish();

        app(VoiceAgentService::class)->publish($this->agent);

        Http::assertSent(fn ($r) => ! str_ends_with($r->url(), '/create-retell-llm')
            || (collect($r['general_tools'])->pluck('name')->all() === ['end_call']
                && str_contains($r['general_prompt'], 'team will confirm by email')
                && ! str_contains($r['general_prompt'], 'check_availability')));
        Http::assertSent(fn ($r) => ! str_ends_with($r->url(), '/create-agent') || $r['webhook_url'] === null);
    }

    public function test_publishing_from_a_public_address_includes_booking_and_webhook(): void
    {
        config()->set('app.url', 'https://app.example.com');
        $this->fakePublish();

        app(VoiceAgentService::class)->publish($this->agent);

        Http::assertSent(fn ($r) => ! str_ends_with($r->url(), '/create-retell-llm')
            || collect($r['general_tools'])->pluck('name')->contains('book_appointment'));
        Http::assertSent(fn ($r) => ! str_ends_with($r->url(), '/create-agent')
            || $r['webhook_url'] === 'https://app.example.com/api/v2/provider-events/retell');
    }

    public function test_polled_results_are_applied_and_charged_once(): void
    {
        config()->set('app.url', 'http://localhost:8000');
        $session = VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'agent_id' => $this->agent->id, 'idempotency_key' => 'k1',
            'provider' => 'retell', 'provider_call_id' => 'call_1', 'from_number' => '+14155550100',
            'to_number' => '+447700900001', 'status' => 'queued', 'attempt_number' => 1,
        ]);
        Http::fake(['api.retellai.com/v2/get-call/call_1' => Http::response([
            'call_id' => 'call_1', 'call_status' => 'ended', 'disconnection_reason' => 'user_hangup', 'duration_ms' => 65000,
            'transcript' => 'Agent: Hi', 'call_cost' => ['combined_cost' => 14],
            'call_analysis' => ['call_summary' => 'Keen to talk', 'custom_analysis_data' => ['interested' => true, 'interest_score' => 80]],
        ])]);

        $this->assertSame(2, app(VoiceCallSync::class)->syncPending());
        $this->assertSame(0, app(VoiceCallSync::class)->syncPending());
        $this->assertSame(0, app(VoiceCallSync::class)->sync($session->fresh()), 'events already applied');

        $session->refresh();
        $this->assertSame('ended', $session->status);
        $this->assertSame('interested', $session->outcome);
        $this->assertSame('Keen to talk', $session->summary);
        $this->assertSame(65, (int) $session->duration_seconds);
        $this->assertSame(1, VoiceUsageLedger::query()->where('type', 'call_charge')->count());
    }

    public function test_a_provider_error_leaves_the_call_to_be_checked_again(): void
    {
        config()->set('app.url', 'http://localhost:8000');
        VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'agent_id' => $this->agent->id, 'idempotency_key' => 'k2',
            'provider' => 'retell', 'provider_call_id' => 'call_2', 'from_number' => '+14155550100',
            'to_number' => '+447700900001', 'status' => 'queued', 'attempt_number' => 1,
        ]);
        Http::fake(['*' => Http::response('nope', 500)]);

        $this->assertSame(0, app(VoiceCallSync::class)->syncPending());
        $this->assertSame('queued', VoiceCallSession::query()->value('status'));
    }

    public function test_a_call_is_charged_at_the_destination_carrier_rate(): void
    {
        config()->set('ai_calling.billing.estimated_carrier_cents_per_minute', 9);
        config()->set('ai_calling.billing.markup', 1);
        config()->set('ai_calling.billing.credit_value_cents', 1);
        config()->set('ai_calling.zernio.api_key', 'z');
        Http::fake(['zernio.com/api/v1/voice/calls/estimate*' => Http::response(['perMinuteUsd' => 0.386])]);

        $rate = app(ZernioVoiceClient::class)->quote('+14155550100', '+2348000000000')['cents'];
        $this->assertSame(38.6, $rate);

        $session = VoiceCallSession::query()->create([
            'organization_id' => $this->org->id, 'agent_id' => $this->agent->id, 'idempotency_key' => 'k3',
            'provider' => 'retell', 'from_number' => '+14155550100', 'to_number' => '+2348000000000',
            'status' => 'ended', 'attempt_number' => 1, 'carrier_cents_per_minute' => $rate,
        ]);

        // 61 seconds is billed as two minutes.
        $this->assertSame(87.2, app(VoiceCredits::class)->chargeCall($session, 10, 61));
    }

    public function test_a_refused_destination_is_reported_and_not_remembered(): void
    {
        config()->set('ai_calling.zernio.api_key', 'z');
        Http::fake(['zernio.com/api/v1/voice/calls/estimate*' => Http::sequence()
            ->push(['perMinuteUsd' => 0.386, 'trunk' => ['wouldBlock' => true, 'blockReasons' => ['destination_not_whitelisted']]])
            ->push(['perMinuteUsd' => 0.386, 'trunk' => ['wouldBlock' => false]])]);
        $client = app(ZernioVoiceClient::class);

        $this->assertTrue($client->quote('+14155550100', '+2348000000001')['blocked']);
        $this->assertFalse($client->quote('+14155550100', '+2348000000001')['blocked'], 'asked again once enabled');
    }

    private function fakePublish(): void
    {
        Http::fake([
            'api.retellai.com/create-retell-llm' => Http::response(['llm_id' => 'llm_1']),
            'api.retellai.com/create-agent' => Http::response(['agent_id' => 'agent_1']),
        ]);
    }
}
