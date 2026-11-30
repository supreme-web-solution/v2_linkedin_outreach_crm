<?php

namespace Tests\Feature\Leads;

use App\Jobs\FindLeadPhonesJob;
use App\Models\Audience;
use App\Models\AudienceList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FindLeadPhonesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private AudienceList $person;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('billing.require_entitlement', false);
        Config::set('services.fullenrich.api_key', 'test-key');
        Config::set('services.fullenrich.poll_timeout_seconds', 30);
        Config::set('services.fullenrich.poll_interval_seconds', 1);

        $this->user = User::factory()->create();
        Audience::create([
            'audience_name' => 'Founders',
            'audience_id' => 'aud-1',
            'audience_type' => 'people',
            'user_id' => $this->user->id,
        ]);
        // Already has an email, so the old email-only lookup skipped them.
        $this->person = AudienceList::create([
            'audience_id' => 'aud-1',
            'con_first_name' => 'Jane',
            'con_last_name' => 'Doe',
            'con_company_name' => 'Acme',
            'con_email' => 'jane@acme.com',
            'con_public_identifier' => 'jane-doe',
        ]);
    }

    protected function tearDown(): void
    {
        // The "out of credits" flag is static: clear it so it cannot leak into other tests.
        \App\V2\Services\FullEnrichClient::resetCreditsExhausted();
        parent::tearDown();
    }

    public function test_find_phones_queues_a_person_who_already_has_an_email(): void
    {
        Bus::fake();

        $this->actingAs($this->user)
            ->postJson('/leads/aud-1/find-phones?src=aud')
            ->assertOk()
            ->assertJsonPath('queued', 1);

        Bus::assertDispatched(FindLeadPhonesJob::class);
        $this->assertSame('pending', $this->person->fresh()->phone_fetch_status);
    }

    public function test_phone_search_saves_the_number_and_does_not_ask_for_an_email(): void
    {
        Http::fake([
            'https://app.fullenrich.com/api/v2/contact/enrich/bulk' => Http::response(['enrichment_id' => 'job-1'], 200),
            'https://app.fullenrich.com/api/v2/contact/enrich/bulk/job-1' => Http::response([
                'status' => 'FINISHED',
                'data' => [[
                    'contact_info' => ['most_probable_phone' => ['number' => '+15551234567']],
                ]],
            ], 200),
        ]);

        (new FindLeadPhonesJob('aud', [$this->person->id], $this->user->id))->handle(
            app(\App\V2\Services\LeadEnrichmentService::class),
            app(\App\V2\Services\LeadEnrichmentPersister::class),
        );

        $this->person->refresh();
        $this->assertSame('+15551234567', $this->person->con_phone);
        $this->assertSame('completed', $this->person->phone_fetch_status);
        $this->assertSame('jane@acme.com', $this->person->con_email);

        Http::assertSent(function ($request) {
            return str_ends_with($request->url(), '/contact/enrich/bulk')
                && $request->data()['data'][0]['enrich_fields'] === ['contact.phones'];
        });
    }

    public function test_skipped_search_is_not_marked_as_searched_when_credits_run_out(): void
    {
        Http::fake([
            'https://app.fullenrich.com/api/v2/contact/enrich/bulk' => Http::response(['status' => 'CREDITS_INSUFFICIENT'], 402),
        ]);

        (new FindLeadPhonesJob('aud', [$this->person->id], $this->user->id))->handle(
            app(\App\V2\Services\LeadEnrichmentService::class),
            app(\App\V2\Services\LeadEnrichmentPersister::class),
        );

        $this->person->refresh();
        $this->assertNull($this->person->con_phone);
        $this->assertNull($this->person->phone_fetch_attempted_at);
        $this->assertNull($this->person->phone_fetch_status);
    }
}
