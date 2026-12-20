<?php

namespace Tests\Feature;

use App\Models\ProviderIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProviderHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_an_out_of_credits_answer_opens_one_incident_and_counts_repeats(): void
    {
        Http::fake(['app.fullenrich.com/*' => Http::response(['message' => 'Not enough credits'], 402)]);

        Http::post('https://app.fullenrich.com/api/v2/contact/enrich/bulk', []);
        Http::post('https://app.fullenrich.com/api/v2/contact/enrich/bulk', []);
        Http::post('https://app.fullenrich.com/api/v2/contact/enrich/bulk', []);

        $incident = ProviderIncident::query()->open()->sole();
        $this->assertSame('FullEnrich', $incident->service);
        $this->assertSame('out_of_credits', $incident->kind);
        $this->assertSame(402, $incident->http_status);
        $this->assertNotNull($incident->notified_at);

        // Repeats inside the same moment are counted and added on the next write.
        Cache::forget('provider_health:seen:FullEnrich:out_of_credits');
        Http::post('https://app.fullenrich.com/api/v2/contact/enrich/bulk', []);
        $this->assertSame(4, $incident->fresh()->occurrences);
    }

    public function test_a_good_answer_closes_the_incident(): void
    {
        Http::fake(['app.fullenrich.com/*' => Http::sequence()
            ->push(['message' => 'Not enough credits'], 402)
            ->push(['enrichment_id' => 'x'], 200)]);

        Http::post('https://app.fullenrich.com/api/v2/contact/enrich/bulk', []);
        $this->assertSame(1, ProviderIncident::query()->open()->count());

        Http::post('https://app.fullenrich.com/api/v2/contact/enrich/bulk', []);
        $this->assertSame(0, ProviderIncident::query()->open()->count());
        $this->assertNotNull(ProviderIncident::query()->sole()->resolved_at);
    }

    public function test_short_throttling_and_customer_account_sign_outs_are_not_problems(): void
    {
        Http::fake([
            'api.unipile.com/v2/short' => Http::response(['title' => 'We only allow 1 requests. Retry in 1 second.'], 429),
            'api.unipile.com/v2/acc_123/users/x' => Http::response(['title' => 'Unauthorized'], 401),
        ]);

        Http::get('https://api.unipile.com/v2/short');
        Http::get('https://api.unipile.com/v2/acc_123/users/x');

        $this->assertSame(0, ProviderIncident::query()->count());
    }

    public function test_a_long_rate_limit_is_recorded_and_services_we_do_not_pay_for_are_ignored(): void
    {
        Http::fake([
            'api.unipile.com/*' => Http::response(['title' => 'We only allow 100 requests. Retry in 15 hours.'], 429),
            'api.hubapi.com/*' => Http::response(['message' => 'bad key'], 401),
        ]);

        // A limit on one customer's connected account is theirs alone.
        Http::get('https://api.unipile.com/v2/acc_1/users/y');
        $this->assertSame(0, ProviderIncident::query()->count());

        Http::get('https://api.unipile.com/v2/accounts');
        Http::get('https://api.hubapi.com/crm');

        $incident = ProviderIncident::query()->sole();
        $this->assertSame('Unipile', $incident->service);
        $this->assertSame('rate_limited', $incident->kind);
    }

    public function test_only_platform_admins_see_the_page_and_can_mark_a_problem_fixed(): void
    {
        $incident = ProviderIncident::create([
            'service' => 'FullEnrich', 'kind' => 'out_of_credits', 'status' => 'open', 'message' => 'Not enough credits',
            'occurrences' => 2, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        $this->actingAs(User::factory()->create())->get('/admin/provider-health')->assertForbidden();

        $admin = User::factory()->create(['is_platform_admin' => true]);
        $this->actingAs($admin)->get('/admin/provider-health')->assertOk();
        $this->actingAs($admin)->post("/admin/provider-health/{$incident->id}/resolve")->assertRedirect();

        $this->assertSame('resolved', $incident->fresh()->status);
    }

    public function test_admins_can_clear_all_open_problems_and_the_history(): void
    {
        foreach (['FullEnrich', 'Unipile'] as $service) {
            ProviderIncident::create([
                'service' => $service, 'kind' => 'out_of_credits', 'status' => 'open', 'message' => 'x',
                'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
        }
        $admin = User::factory()->create(['is_platform_admin' => true]);

        $this->actingAs($admin)->post('/admin/provider-health/resolve-all')->assertRedirect();
        $this->assertSame(0, ProviderIncident::query()->open()->count());
        $this->assertSame(2, ProviderIncident::query()->count());

        $this->actingAs($admin)->delete('/admin/provider-health/history')->assertRedirect();
        $this->assertSame(0, ProviderIncident::query()->count());
    }
}
