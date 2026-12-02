<?php

namespace Tests\Feature\V2;

use App\Models\SnLead;
use App\Models\User;
use App\V2\Enrichment\LeadEnrichmentResult;
use App\V2\Services\LeadEnrichmentPersister;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class EnrichmentNeverSticksOnSearchingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_lookup_that_could_not_run_puts_the_person_back_to_open(): void
    {
        $user = User::factory()->create();
        $lead = SnLead::query()->create(['sn_list_id' => 'sn-1', 'email_fetch_status' => 'processing', 'phone_fetch_status' => 'processing']);

        app(LeadEnrichmentPersister::class)->persistSnLead($lead, new LeadEnrichmentResult, $user->id);

        $lead->refresh();
        $this->assertNull($lead->email_fetch_status);
        $this->assertNull($lead->phone_fetch_status);
    }

    public function test_a_finished_lookup_is_still_marked_completed(): void
    {
        $user = User::factory()->create();
        $lead = SnLead::query()->create(['sn_list_id' => 'sn-1', 'email_fetch_status' => 'processing']);

        app(LeadEnrichmentPersister::class)->persistSnLead($lead, new LeadEnrichmentResult(emailLookupAttempted: true), $user->id);

        $this->assertSame('completed', $lead->fresh()->email_fetch_status);
    }

    public function test_the_release_command_frees_old_stuck_rows_only(): void
    {
        $old = SnLead::query()->create(['sn_list_id' => 'sn-1', 'email_fetch_status' => 'processing']);
        $fresh = SnLead::query()->create(['sn_list_id' => 'sn-1', 'email_fetch_status' => 'processing']);
        SnLead::query()->whereKey($old->id)->update(['updated_at' => now()->subHour()]);

        Artisan::call('enrichment:release-stuck');

        $this->assertNull($old->fresh()->email_fetch_status);
        $this->assertSame('processing', $fresh->fresh()->email_fetch_status);
    }
}
