<?php

namespace Tests\Feature\Web;

use App\Models\AppErrorLog;
use App\Models\SnLead;
use App\Models\SnLeadList;
use App\Models\User;
use App\Models\V2IntegrationAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LinkedInLeadSearchTest extends TestCase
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
    }

    public function test_the_leads_page_knows_whether_linkedin_is_connected(): void
    {
        $this->actingAs($this->user)->get('/leads')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('linkedinConnected', false));

        $this->connectLinkedIn();

        $this->actingAs($this->user)->get('/leads')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('linkedinConnected', true));
    }

    public function test_a_filter_search_saves_a_lead_list(): void
    {
        $this->connectLinkedIn();
        Http::fake(['unipile.test/v2/acc_li/linkedin/search/people*' => Http::response(['data' => [
            ['id' => 'ACoA1', 'public_identifier' => 'ada-obi', 'name' => 'Ada Obi', 'headline' => 'Founder', 'location' => 'Lagos'],
            ['id' => 'ACoA2', 'public_identifier' => 'tunde-a', 'name' => 'Tunde A', 'headline' => 'CEO'],
        ]])]);

        $response = $this->actingAs($this->user)->postJson('/leads/search-linkedin', [
            'audience_name' => 'Founders',
            'keywords' => 'founder',
            'title' => 'CEO',
            'location' => '105365761',
            'network_depths' => ['S'],
            'limit' => 10,
        ]);

        $hash = 'search-'.$this->user->id.'-founders';
        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('total_leads', 2)
            ->assertJsonPath('redirect', url('/leads/'.$hash.'?src=sn'));

        $this->assertSame('Founders', SnLeadList::query()->where('list_hash', $hash)->where('user_id', $this->user->id)->value('name'));
        $this->assertSame(['Ada', 'Tunde'], SnLead::query()->where('sn_list_id', $hash)->orderBy('id')->pluck('first_name')->all());

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['keywords'] === 'founder'
            && $request['advanced_keywords'] === ['title' => 'CEO']
            && $request['location'] === ['105365761']
            && $request['network_distance'] === [2]);

        $this->actingAs($this->user)->get('/leads/'.$hash.'?src=sn')->assertOk();
    }

    public function test_a_search_url_and_a_profile_url_can_be_imported(): void
    {
        $this->connectLinkedIn();
        Http::fake([
            'unipile.test/v2/acc_li/users/ada-obi*' => Http::response(['id' => 'ACoA1', 'public_identifier' => 'ada-obi', 'first_name' => 'Ada', 'last_name' => 'Obi']),
            'unipile.test/v2/acc_li/linkedin/search*' => Http::response(['data' => [
                ['id' => 'ACoA2', 'public_identifier' => 'tunde-a', 'name' => 'Tunde A'],
            ]]),
        ]);

        // Addresses pasted without https:// are accepted.
        $this->actingAs($this->user)->postJson('/leads/search-linkedin', [
            'audience_name' => 'From URL',
            'linkedin_url' => 'www.linkedin.com/search/results/people/?keywords=editor',
        ])->assertOk()->assertJsonPath('total_leads', 1);

        $this->actingAs($this->user)->postJson('/leads/search-linkedin', [
            'audience_name' => 'One person',
            'profile_url' => 'linkedin.com/in/ada-obi',
        ])->assertOk()->assertJsonPath('total_leads', 1);

        $this->assertSame(2, SnLead::query()->count());
    }

    public function test_missing_details_are_refused_before_anything_is_searched(): void
    {
        $this->connectLinkedIn();
        Http::fake();

        $this->search(['keywords' => 'founder'])->assertStatus(422)->assertJsonPath('message', 'Give this list a name.');
        $this->search(['audience_name' => 'A', 'limit' => 10])->assertStatus(422)
            ->assertJsonPath('message', 'Add at least one of keywords, job title, company, school or location.');
        $this->search(['audience_name' => 'A', 'profile_url' => 'https://example.com/ada'])->assertStatus(422);
        $this->search(['audience_name' => 'A', 'linkedin_url' => 'https://www.linkedin.com/feed/'])->assertStatus(422)
            ->assertJsonPath('error_code', 'invalid_search_url');

        Http::assertNothingSent();
    }

    public function test_it_asks_to_connect_linkedin_first(): void
    {
        Http::fake();

        $this->search(['audience_name' => 'A', 'keywords' => 'founder'])->assertStatus(422)
            ->assertJsonPath('error_code', 'no_linkedin_account')
            ->assertJsonPath('message', 'Connect your LinkedIn account on the Integrations page first.');
        $this->actingAs($this->user)->getJson('/leads/linkedin-locations?q=lagos')->assertStatus(422)
            ->assertJsonPath('error_code', 'no_linkedin_account');

        Http::assertNothingSent();
    }

    public function test_service_failures_are_not_explained_to_the_customer_but_reach_the_error_log(): void
    {
        $this->connectLinkedIn();
        Http::fake(['*' => Http::response(['type' => 'api/insufficient_permissions', 'title' => 'Organization locked'], 403)]);
        $generic = 'Connection could not be completed. Please try again or contact your administrator.';

        $this->search(['audience_name' => 'A', 'keywords' => 'founder'])->assertStatus(422)->assertJsonPath('message', $generic);
        $this->actingAs($this->user)->getJson('/leads/linkedin-locations?q=lagos')->assertStatus(422)->assertJsonPath('message', $generic);

        $this->assertTrue(AppErrorLog::query()->where('activity', 'Pull LinkedIn leads')->where('title', 'Organization locked')->exists());
        $this->assertTrue(AppErrorLog::query()->where('activity', 'Look up a LinkedIn search location')->exists());
    }

    public function test_other_failures_are_shown_in_plain_words(): void
    {
        $this->connectLinkedIn();
        Http::fake(['*' => Http::response(['type' => 'api/invalid_parameters', 'title' => 'Invalid parameters'], 400)]);

        $this->search(['audience_name' => 'A', 'keywords' => 'founder'])->assertStatus(422)
            ->assertJsonPath('message', 'The LinkedIn search could not be completed. Please try again in a few minutes.');
    }

    public function test_an_empty_result_does_not_pretend_to_have_saved_a_list(): void
    {
        $this->connectLinkedIn();
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->search(['audience_name' => 'A', 'keywords' => 'nobody'])->assertStatus(422)
            ->assertJsonPath('message', 'No leads were found. Try broader filters.');

        $this->assertSame(0, SnLeadList::query()->count());
    }

    public function test_locations_are_suggested_for_the_filter(): void
    {
        $this->connectLinkedIn();
        Http::fake(['unipile.test/v2/acc_li/linkedin/search/parameters*' => Http::response(['data' => [
            ['id' => '105365761', 'name' => 'Nigeria'],
        ]])]);

        $this->actingAs($this->user)->getJson('/leads/linkedin-locations?q=nig')
            ->assertOk()
            ->assertExactJson(['ok' => true, 'items' => [['id' => '105365761', 'label' => 'Nigeria']]]);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'type=LOCATION'));
    }

    private function search(array $body): TestResponse
    {
        return $this->actingAs($this->user)->postJson('/leads/search-linkedin', $body);
    }

    private function connectLinkedIn(): void
    {
        V2IntegrationAccount::query()->create([
            'user_id' => $this->user->id, 'provider' => 'linkedin', 'provider_account_id' => 'acc_li',
            'status' => 'active', 'meta' => ['unipile_account_id' => 'acc_li'],
        ]);
    }
}
