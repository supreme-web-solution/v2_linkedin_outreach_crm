<?php

namespace App\V2\Voice;

use App\Models\VoiceCallSession;
use App\Models\VoiceProviderEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Single entry point for call events, whether they were pushed to us or polled,
 * so each event is applied exactly once.
 */
class VoiceEventIngestor
{
    public function __construct(
        private readonly VoiceProviderInterface $provider,
        private readonly VoiceOutcomeService $outcomes,
    ) {}

    /**
     * @param  array{event_key: string, event: string, call_id: string, call: array<string, mixed>}  $parsed
     * @param  array<string, mixed>  $payload
     * @return bool false when this event was already applied
     *
     * @throws Throwable when processing fails (the event is released so it can be retried)
     */
    public function ingest(array $parsed, array $payload): bool
    {
        // Persist first (unique key = dedupe), then process.
        try {
            $event = VoiceProviderEvent::query()->create([
                'provider' => $this->provider->key(),
                'event_key' => $parsed['event_key'],
                'event_type' => $parsed['event'],
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        try {
            $this->outcomes->handle($parsed);
        } catch (Throwable $e) {
            $session = VoiceCallSession::query()->where('provider_call_id', $parsed['call_id'])->first();
            if ($session) {
                app(VoiceAudit::class)->forSession($session, 'webhook_failed', 'Processing a '.$parsed['event'].' event failed; it will be retried', ['error' => mb_substr($e->getMessage(), 0, 300)], 'error');
            }
            $event->delete();

            throw $e;
        }

        $event->forceFill(['status' => 'processed', 'processed_at' => now()])->save();

        return true;
    }
}
