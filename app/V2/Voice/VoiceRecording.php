<?php

namespace App\V2\Voice;

use App\Models\VoiceCallSession;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Call audio, fetched on the server so the address where it is stored never reaches the browser.
 * A call has audio here only if recording was on when it ended.
 */
class VoiceRecording
{
    public function __construct(private readonly VoiceProviderInterface $provider) {}

    /** The audio, or the part of it asked for, still to be read. Null if it cannot be fetched. */
    public function open(VoiceCallSession $session, ?string $range = null): ?Response
    {
        if (blank($session->recording_url)) {
            return null;
        }
        if ($audio = $this->fetch((string) $session->recording_url, $range)) {
            return $audio;
        }
        // Storage addresses can expire, so ask for the current one.
        $fresh = $this->newAddress($session);

        return $fresh ? $this->fetch($fresh, $range) : null;
    }

    private function fetch(string $url, ?string $range): ?Response
    {
        if (! str_starts_with($url, 'https://')) {
            return null;
        }

        try {
            $response = Http::withOptions(['stream' => true])
                ->connectTimeout(10)
                ->timeout(30)
                ->withHeaders(array_filter(['Range' => $range]))
                ->get($url);
        } catch (Throwable $e) {
            Log::channel('ai_calling')->warning('Could not fetch a call recording', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }

        return $response->successful() ? $response : null;
    }

    private function newAddress(VoiceCallSession $session): ?string
    {
        if (blank($session->provider_call_id) || ! $this->provider->configured()) {
            return null;
        }

        try {
            $url = (string) ($this->provider->getCall((string) $session->provider_call_id)['recording_url'] ?? '');
        } catch (Throwable $e) {
            Log::channel('ai_calling')->warning('Could not look up a call recording', ['session' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }
        if ($url === '' || $url === $session->recording_url) {
            return null;
        }
        $session->forceFill(['recording_url' => $url])->save();

        return $url;
    }
}
