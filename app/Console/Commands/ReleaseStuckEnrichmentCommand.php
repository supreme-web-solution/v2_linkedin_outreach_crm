<?php

namespace App\Console\Commands;

use App\Http\Controllers\Web\AdminWebhookEventsWebController;
use App\Models\AudienceList;
use App\Models\SnLead;
use App\Models\V2OutreachImportLead;
use App\Models\V2ProviderEvent;
use Illuminate\Console\Command;

/** Puts people stuck on "Searching" back to open, and trims old webhook events. */
class ReleaseStuckEnrichmentCommand extends Command
{
    protected $signature = 'enrichment:release-stuck {--minutes=20 : How long a lookup may run before it counts as stuck}';

    protected $description = 'Release enrichment lookups stuck on Searching and delete old webhook events';

    public function handle(): int
    {
        $cutoff = now()->subMinutes(max(5, (int) $this->option('minutes')));
        $released = 0;

        foreach ([SnLead::class, AudienceList::class] as $model) {
            $released += $model::query()->whereIn('email_fetch_status', ['processing', 'pending'])
                ->where('updated_at', '<', $cutoff)->update(['email_fetch_status' => null]);
            $released += $model::query()->whereIn('phone_fetch_status', ['processing', 'pending'])
                ->where('updated_at', '<', $cutoff)->update(['phone_fetch_status' => null]);
        }
        $released += V2OutreachImportLead::query()->whereIn('phone_fetch_status', ['processing', 'pending'])
            ->where('updated_at', '<', $cutoff)->update(['phone_fetch_status' => null]);

        $deleted = V2ProviderEvent::query()
            ->whereNotNull('processed_at')
            ->where('created_at', '<', now()->subDays(AdminWebhookEventsWebController::KEEP_DAYS))
            ->delete();

        $this->info("Released {$released} stuck lookups; removed {$deleted} old webhook events.");

        return self::SUCCESS;
    }
}
