<?php

namespace App\V2\Voice;

use App\Models\VoiceCallSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the provider for call results. This is the only source of results when
 * the app is not publicly reachable, and a safety net for lost webhooks.
 */
class VoiceCallSync
{
    public function __construct(
        private readonly VoiceProviderInterface $provider,
        private readonly VoiceEventIngestor $events,
    ) {}

    /** @return int number of events applied */
    public function syncPending(?int $organizationId = null): int
    {
        if (! $this->provider->configured()) {
            return 0;
        }

        $sessions = VoiceCallSession::query()
            ->when($organizationId, fn ($q) => $q->where('organization_id', $organizationId))
            ->whereNotNull('provider_call_id')
            ->where('created_at', '>', now()->subDay())
            ->where(fn ($q) => $q
                ->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)
                // Analysis arrives a little after the call ends.
                ->orWhere(fn ($q) => $q->where('status', 'ended')->whereNull('analysis')->where('ended_at', '>', now()->subHour())))
            // When events are pushed to us, give them a head start.
            ->when(PublicUrl::reachable(), fn ($q) => $q->where('updated_at', '<', now()->subMinutes(3)))
            ->orderBy('id')
            ->limit(50)
            ->get();

        return $sessions->sum(fn (VoiceCallSession $s) => $this->sync($s));
    }

    public function sync(VoiceCallSession $session): int
    {
        $applied = 0;

        try {
            $call = $this->provider->getCall((string) $session->provider_call_id);
            $status = (string) ($call['call_status'] ?? '');

            $events = [];
            if ($status === 'ongoing') {
                $events[] = 'call_started';
            }
            if (in_array($status, ['ended', 'error', 'not_connected'], true)) {
                $events[] = 'call_ended';
                $analysis = $call['call_analysis'] ?? null;
                if (is_array($analysis) && (filled($analysis['call_summary'] ?? null) || filled($analysis['custom_analysis_data'] ?? null))) {
                    $events[] = 'call_analyzed';
                }
            }

            foreach ($events as $event) {
                $payload = ['event' => $event, 'call' => ['call_id' => $session->provider_call_id] + $call];
                $applied += (int) $this->events->ingest($this->provider->parseWebhook($payload), $payload);
            }
        } catch (Throwable $e) {
            Log::channel('ai_calling')->warning('Could not sync a call result', ['session' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }

        return $applied;
    }
}
