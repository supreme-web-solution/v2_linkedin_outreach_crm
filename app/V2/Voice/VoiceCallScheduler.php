<?php

namespace App\V2\Voice;

use App\Jobs\V2\PlaceVoiceCallJob;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Turns pending campaign contacts into queued calls while respecting
 * concurrency, daily limits, calling windows, credits and the kill switches.
 * It never fans out blindly: slots = max_concurrent - calls in flight.
 */
class VoiceCallScheduler
{
    public function __construct(private readonly VoiceComplianceGate $gate) {}

    /** @return array{queued: int, blocked: int, deferred: int} */
    public function dispatchDue(): array
    {
        $stats = ['queued' => 0, 'blocked' => 0, 'deferred' => 0];

        $this->reapStaleSessions();

        VoiceCampaign::query()
            ->where('status', 'running')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->with(['agent', 'phoneNumber'])
            ->each(function (VoiceCampaign $campaign) use (&$stats) {
                $r = $this->dispatchForCampaign($campaign);
                app(VoiceCampaignService::class)->completeIfDone($campaign);
                foreach ($r as $k => $v) {
                    $stats[$k] += $v;
                }
            });

        return $stats;
    }

    /**
     * A lost webhook must not hold a concurrency slot forever: fail sessions
     * stuck in flight well past any campaign's maximum call length.
     */
    public function reapStaleSessions(): int
    {
        $stale = VoiceCallSession::query()
            ->with(['campaignContact', 'campaign'])
            ->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)
            ->where('updated_at', '<', now()->subMinutes(30))
            ->get();

        foreach ($stale as $session) {
            // Never reached the provider (queue was down): the contact was not called, so no attempt is used.
            $neverDialed = $session->status === 'queued' && ! $session->provider_call_id;

            $session->forceFill([
                'status' => 'failed',
                'outcome' => 'failed',
                'error' => $neverDialed ? 'never_dispatched' : 'no_provider_event',
                'ended_at' => now(),
            ])->save();

            $cc = $session->campaignContact;
            if (! $cc || ! in_array($cc->status, ['queued', 'calling'], true)) {
                continue;
            }

            $attempts = $neverDialed ? $cc->attempts : $cc->attempts + 1;
            $retry = $session->campaign && $attempts < $session->campaign->max_attempts;
            app(VoiceAudit::class)->forSession($session, 'stale_call_recovered', $neverDialed ? 'Queued call never reached the provider; contact returned to the queue' : 'No result received for a call; marked failed', ['retry' => $retry], 'warning');
            $cc->forceFill([
                'attempts' => $attempts,
                'status' => $retry ? 'pending' : 'failed',
                'last_outcome' => 'failed',
                'next_attempt_at' => $retry ? now()->addMinutes((int) ($neverDialed ? 1 : $session->campaign->retry_interval_minutes)) : null,
            ])->save();
        }

        return $stale->count();
    }

    /** Calls in flight for an organization (null = across the whole platform). */
    private function inFlight(?int $organizationId = null): int
    {
        return VoiceCallSession::query()
            ->when($organizationId, fn ($q) => $q->where('organization_id', $organizationId))
            ->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)
            ->count();
    }

    /** @return array{queued: int, blocked: int, deferred: int} */
    public function dispatchForCampaign(VoiceCampaign $campaign): array
    {
        $stats = ['queued' => 0, 'blocked' => 0, 'deferred' => 0];

        if (! $campaign->agent || $campaign->agent->status !== 'published' || ! app(VoiceNumberPicker::class)->ready($campaign)) {
            $this->logWaiting($campaign, ['agent_or_number_not_ready' => 1]);

            return $stats;
        }

        $inFlight = VoiceCallSession::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)
            ->count();

        // Slots are limited by the campaign, the organization and the provider account (Zernio caps concurrent calls per team).
        $slots = min(
            $campaign->max_concurrent - $inFlight,
            (int) config('ai_calling.org_max_concurrent') - $this->inFlight((int) $campaign->organization_id),
            (int) config('ai_calling.provider_max_concurrent') - $this->inFlight(),
            (int) config('ai_calling.scheduler_batch_size'),
        );
        if ($slots <= 0) {
            return $stats;
        }

        $candidates = VoiceCampaignContact::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->with('contact')
            ->orderBy('id')
            ->limit($slots * 5)
            ->get();

        /** @var array<string, int> $waits people held back this pass, by reason */
        $waits = [];

        foreach ($candidates as $cc) {
            if ($stats['queued'] >= $slots) {
                break;
            }

            $contact = $cc->contact;
            if (! $contact) {
                continue;
            }

            $verdict = $this->gate->check($campaign, $cc, $contact);

            if ($verdict && $verdict['type'] === 'block') {
                $cc->forceFill(['status' => 'excluded', 'skip_reason' => $verdict['reason']])->save();
                $stats['blocked']++;
                Log::channel('ai_calling')->info('Contact excluded by compliance gate', [
                    'org' => $campaign->organization_id, 'campaign' => $campaign->id, 'contact' => $contact->id, 'reason' => $verdict['reason'],
                ]);

                continue;
            }

            if ($verdict) {
                $stats['deferred']++;
                $waits[$verdict['reason']] = ($waits[$verdict['reason']] ?? 0) + 1;
                // Campaign-wide conditions (limits, credits, kill switch) will not change per contact.
                if (in_array($verdict['reason'], ['global_kill_switch', 'org_kill_switch', 'insufficient_credits', 'daily_limit_reached', 'workspace_daily_limit', 'campaign_not_running'], true)) {
                    break;
                }

                continue;
            }

            $from = app(VoiceNumberPicker::class)->forCall($campaign, $contact->phone_e164);
            if (! $from) {
                // Nothing to call from (a number was removed meanwhile): the same for every other person too.
                $waits['no_number'] = ($waits['no_number'] ?? 0) + 1;
                break;
            }

            $attempt = $cc->attempts + 1;
            // A call cancelled before it was dialed (campaign paused or stopped, a stop switch...) has
            // used up its key without using up the attempt, so the next one takes a new key.
            $cancelled = VoiceCallSession::query()->where('campaign_contact_id', $cc->id)->where('attempt_number', $attempt)
                ->whereNull('provider_call_id')->whereIn('status', ['skipped', 'failed'])->count();
            $session = VoiceCallSession::query()->firstOrCreate(
                ['idempotency_key' => "vcc{$cc->id}-a{$attempt}".($cancelled ? "-r{$cancelled}" : '')],
                [
                    'organization_id' => $campaign->organization_id,
                    'campaign_id' => $campaign->id,
                    'campaign_contact_id' => $cc->id,
                    'contact_id' => $contact->id,
                    'agent_id' => $campaign->agent_id,
                    'agent_version' => $campaign->agent->version,
                    'provider' => 'retell',
                    'from_number' => $from->e164,
                    'to_number' => $contact->phone_e164,
                    'status' => 'queued',
                    'attempt_number' => $attempt,
                    'scheduled_at' => now(),
                ],
            );

            if (! $session->wasRecentlyCreated) {
                continue;
            }

            $cc->forceFill(['status' => 'queued'])->save();
            PlaceVoiceCallJob::dispatch($session->id);
            $stats['queued']++;
        }

        $this->logWaiting($campaign, $waits);

        return $stats;
    }

    /**
     * Say in the campaign's Activity log why people are waiting, so a running campaign is never a mystery.
     * Logged at most once an hour per campaign and set of reasons, so the scheduler does not repeat it every minute.
     *
     * @param  array<string, int>  $waits  people held back, by reason
     */
    private function logWaiting(VoiceCampaign $campaign, array $waits): void
    {
        if ($waits === []) {
            return;
        }

        ksort($waits);
        $key = 'voice-wait:'.$campaign->id.':'.implode(',', array_keys($waits));
        if (! Cache::add($key, true, now()->addHour())) {
            return;
        }

        $parts = [];
        foreach ($waits as $reason => $count) {
            $parts[] = self::waitLabel($reason, $count);
        }

        app(VoiceAudit::class)->system(
            (int) $campaign->organization_id,
            'campaign_waiting',
            "Campaign {$campaign->name} is waiting: ".implode('; ', $parts).'.',
            'voice_campaign',
            $campaign->id,
            ['reasons' => $waits],
        );
    }

    private static function waitLabel(string $reason, int $count): string
    {
        $people = $count === 1 ? '1 person' : "{$count} people";

        return match ($reason) {
            'timezone_unknown' => "{$people} has no time zone yet (add a timezone or a country code), so they cannot be called",
            'outside_calling_hours' => "{$people} outside calling hours in their local time",
            'daily_limit_reached' => 'daily call limit reached, resumes tomorrow',
            'workspace_daily_limit' => 'your daily calling limit is reached, calls resume tomorrow',
            'insufficient_credits' => 'no credits left (top up to continue)',
            'global_kill_switch', 'org_kill_switch' => 'the emergency stop is on',
            'addon_not_active' => 'AI Calling is not active on the owner\'s account',
            'campaign_not_running' => 'campaign is not running',
            'agent_or_number_not_ready' => 'the voice agent or phone number is not ready',
            default => "{$people} waiting ({$reason})",
        };
    }
}
