<?php

namespace App\Jobs;

use App\Models\AudienceList;
use App\Models\SnLead;
use App\Models\User;
use App\Models\V2OutreachImportLead;
use App\V2\Enrichment\LeadEnrichmentInput;
use App\V2\Services\FullEnrichClient;
use App\V2\Services\LeadEnrichmentPersister;
use App\V2\Services\LeadEnrichmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Looks for phone numbers only, for people on one of the user's lists. Email is not looked up,
 * so a person who already has an email still gets a phone search.
 */
class FindLeadPhonesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    /** @param  list<int>  $recordIds  rows of the list: audience_lists, sn_leads or import leads */
    public function __construct(
        public readonly string $src,
        public readonly array $recordIds,
        public readonly int $userId,
    ) {
        $this->onQueue('enrichment');
    }

    public function handle(LeadEnrichmentService $enrichment, LeadEnrichmentPersister $persister): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        FullEnrichClient::resetCreditsExhausted();

        foreach ($this->recordIds as $id) {
            try {
                $this->findOne($user, (int) $id, $enrichment, $persister);
            } catch (\Throwable $e) {
                $this->releaseRow((int) $id);
                Log::warning('FindLeadPhonesJob: lookup failed', ['src' => $this->src, 'record' => $id, 'error' => $e->getMessage()]);
            }
        }
    }

    private function findOne(User $user, int $id, LeadEnrichmentService $enrichment, LeadEnrichmentPersister $persister): void
    {
        if ($this->src === 'sn') {
            $lead = SnLead::query()->with('company')->find($id);
            if (! $lead || filled($lead->phone)) {
                return;
            }
            $lead->update(['phone_fetch_status' => 'processing']);
            $result = $enrichment->enrich($user, $enrichment->inputFromSnLead($lead)->withPhoneOnly());
            $persister->persistSnLead($lead, $result, $user->id);
        } elseif ($this->src === 'csv') {
            $lead = V2OutreachImportLead::query()->find($id);
            if (! $lead || filled($lead->phone)) {
                return;
            }
            $lead->update(['phone_fetch_status' => 'processing']);
            $result = $enrichment->enrich($user, $this->inputFromImportLead($lead));
            $persister->persistImportLead($lead, $result);
        } else {
            $item = AudienceList::query()->find($id);
            if (! $item || filled($item->con_phone)) {
                return;
            }
            $item->update(['phone_fetch_status' => 'processing']);
            $result = $enrichment->enrich($user, $enrichment->inputFromAudienceList($item)->withPhoneOnly());
            $persister->persistAudienceLead($item, $result, $user->id);
        }

        // A search that did not run (no credits, not set up) leaves the person open to try again later.
        if (! $result->phoneLookupAttempted) {
            $this->releaseRow($id);

            return;
        }

        // Only a lookup that really ran uses up the daily allowance, and a timeout is retried for free.
        if (! $result->isSoftTimeout()) {
            $user->increment('daily_profile_email_scraping_count');
        }
    }

    private function inputFromImportLead(V2OutreachImportLead $lead): LeadEnrichmentInput
    {
        $parts = preg_split('/\s+/', trim((string) $lead->full_name), 2) ?: [];

        return new LeadEnrichmentInput(
            firstName: $parts[0] ?? null,
            lastName: $parts[1] ?? null,
            linkedinIdentifier: $lead->linkedin_id ?: null,
            existingEmail: $lead->email ?: null,
            phoneOnly: true,
        );
    }

    /** Give the row back so it can be tried again later. */
    private function releaseRow(int $id): void
    {
        $values = ['phone_fetch_status' => null, 'phone_fetch_attempted_at' => null];

        match ($this->src) {
            'sn' => SnLead::query()->whereKey($id)->update($values),
            'csv' => V2OutreachImportLead::query()->whereKey($id)->update($values),
            default => AudienceList::query()->whereKey($id)->update($values),
        };
    }
}
