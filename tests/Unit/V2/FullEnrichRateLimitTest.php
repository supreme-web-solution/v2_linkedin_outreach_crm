<?php

namespace Tests\Unit\V2;

use App\V2\Enrichment\LeadEnrichmentInput;
use App\V2\Services\FullEnrichClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FullEnrichRateLimitTest extends TestCase
{
    public function test_a_too_many_requests_answer_is_waited_out_and_the_lookup_still_finishes(): void
    {
        FullEnrichClient::resetCreditsExhausted();
        config(['services.fullenrich.api_key' => 'test-key', 'services.fullenrich.poll_interval_seconds' => 0]);

        Http::fake([
            'app.fullenrich.com/api/v2/contact/enrich/bulk' => Http::response(['enrichment_id' => 'abc']),
            'app.fullenrich.com/api/v2/contact/enrich/bulk/abc' => Http::sequence()
                ->push([], 429, ['Retry-After' => '1'])
                ->push([], 429, ['Retry-After' => '1'])
                ->push(['status' => 'FINISHED', 'data' => [['contact_info' => [
                    'most_probable_work_email' => ['email' => 'jane@acme.com'],
                ]]]]),
        ]);

        $result = (new FullEnrichClient)->enrich(new LeadEnrichmentInput(
            firstName: 'Jane',
            lastName: 'Doe',
            linkedinUrl: 'https://www.linkedin.com/in/janedoe',
        ));

        $this->assertSame('jane@acme.com', $result->email);
        $this->assertFalse($result->isSoftTimeout());
    }
}
