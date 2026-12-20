<?php

namespace Tests\Feature;

use App\Models\User;
use App\V2\Enrichment\LeadEnrichmentInput;
use App\V2\Enrichment\LeadEnrichmentResult;
use App\V2\Services\FullEnrichClient;
use App\V2\Services\LeadEnrichmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadEnrichmentProviderUnavailableTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_provider_without_credits_is_reported_as_unavailable_not_as_not_found(): void
    {
        $fullEnrich = \Mockery::mock(FullEnrichClient::class);
        $fullEnrich->shouldReceive('isConfigured')->andReturn(true);
        $fullEnrich->shouldReceive('enrich')->andReturn(new LeadEnrichmentResult);
        $fullEnrich->shouldReceive('creditsExhausted')->andReturn(true);
        $this->app->instance(FullEnrichClient::class, $fullEnrich);

        $result = app(LeadEnrichmentService::class)->enrich(
            User::factory()->create(),
            new LeadEnrichmentInput(firstName: 'Ada', lastName: 'Lovelace', linkedinIdentifier: 'ada-lovelace'),
        );

        $this->assertTrue($result->searchUnavailable);
        $this->assertFalse($result->emailLookupAttempted);
        $this->assertFalse($result->countsTowardAllowance());
    }

    public function test_a_provider_that_ran_and_found_nothing_is_a_real_not_found(): void
    {
        $fullEnrich = \Mockery::mock(FullEnrichClient::class);
        $fullEnrich->shouldReceive('isConfigured')->andReturn(true);
        $fullEnrich->shouldReceive('enrich')->andReturn(new LeadEnrichmentResult(emailLookupAttempted: true, phoneLookupAttempted: true));
        $fullEnrich->shouldReceive('creditsExhausted')->andReturn(false);
        $this->app->instance(FullEnrichClient::class, $fullEnrich);

        $result = app(LeadEnrichmentService::class)->enrich(
            User::factory()->create(),
            new LeadEnrichmentInput(firstName: 'Ada', lastName: 'Lovelace', linkedinIdentifier: 'ada-lovelace'),
        );

        $this->assertFalse($result->searchUnavailable);
        $this->assertTrue($result->countsTowardAllowance());
    }
}
