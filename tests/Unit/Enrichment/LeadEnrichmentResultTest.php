<?php

namespace Tests\Unit\Enrichment;

use App\V2\Enrichment\LeadEnrichmentResult;
use PHPUnit\Framework\TestCase;

class LeadEnrichmentResultTest extends TestCase
{
    public function test_a_lookup_that_ran_and_found_nothing_uses_the_allowance(): void
    {
        $result = new LeadEnrichmentResult(emailLookupAttempted: true, phoneLookupAttempted: true);

        $this->assertTrue($result->countsTowardAllowance());
    }

    public function test_a_lookup_that_never_ran_is_free(): void
    {
        $this->assertFalse((new LeadEnrichmentResult)->countsTowardAllowance());
    }

    public function test_a_timed_out_lookup_is_free(): void
    {
        $result = new LeadEnrichmentResult(emailLookupAttempted: true, timedOut: true);

        $this->assertFalse($result->countsTowardAllowance());
    }

    public function test_a_lookup_that_found_a_contact_uses_the_allowance(): void
    {
        $result = new LeadEnrichmentResult(email: 'a@b.com', emailLookupAttempted: true);

        $this->assertTrue($result->countsTowardAllowance());
    }

    public function test_a_search_that_could_not_run_is_free_even_if_the_profile_was_read(): void
    {
        $result = new LeadEnrichmentResult(emailLookupAttempted: true, phoneLookupAttempted: true, searchUnavailable: true);

        $this->assertFalse($result->countsTowardAllowance());
    }

    public function test_unavailable_flag_is_dropped_once_a_contact_is_found(): void
    {
        $merged = (new LeadEnrichmentResult(searchUnavailable: true))->merge(new LeadEnrichmentResult(email: 'a@b.com'));

        $this->assertFalse($merged->searchUnavailable);
    }
}
