<?php

namespace Tests\Feature\V2;

use App\Models\User;
use App\Models\V2IntegrationAccount;
use App\V2\Enrichment\LeadEnrichmentInput;
use App\V2\Integrations\ProviderManager;
use App\V2\Integrations\Unipile\UnipileException;
use App\V2\Integrations\Unipile\UnipileProvider;
use App\V2\Services\FullEnrichClient;
use App\V2\Services\LeadEnrichmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EnrichmentLinkedInSignedOutTest extends TestCase
{
    use RefreshDatabase;

    private function signedOutProvider(): void
    {
        $provider = $this->createMock(UnipileProvider::class);
        $provider->method('getProfileByIdentifier')->willThrowException(new UnipileException(
            'LinkedIn session cookies are missing. Reconnect the account.',
            401,
            ['error_code' => 'provider/invalid_authorization'],
        ));

        $manager = $this->createMock(ProviderManager::class);
        $manager->method('get')->willReturn($provider);
        $this->app->instance(ProviderManager::class, $manager);
    }

    public function test_a_signed_out_linkedin_account_is_flagged_and_the_lookup_stays_open(): void
    {
        config(['services.fullenrich.api_key' => null]);
        Http::fake();
        FullEnrichClient::resetCreditsExhausted();

        $user = User::factory()->create();
        $account = V2IntegrationAccount::query()->create([
            'user_id' => $user->id,
            'provider' => 'linkedin',
            'provider_account_id' => 'acc_test123',
            'status' => 'active',
            'meta' => ['unipile_account_id' => 'acc_test123'],
        ]);
        $this->signedOutProvider();

        $result = app(LeadEnrichmentService::class)->enrich($user, new LeadEnrichmentInput(
            firstName: 'Jane',
            lastName: 'Doe',
            linkedinUrl: 'https://www.linkedin.com/in/janedoe',
        ));

        $this->assertNull($result->email);
        $this->assertFalse($result->emailLookupAttempted, 'a lookup that never ran must not count as "not found"');
        $this->assertSame('disconnected', $account->fresh()->status);
        $this->assertStringContainsString('Reconnect', $account->fresh()->meta['disconnect_reason']);
    }
}
