<?php

namespace App\Http\Controllers\V2;

use App\Http\Controllers\Controller;
use App\V2\Voice\VoiceEventIngestor;
use App\V2\Voice\VoiceProviderInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class RetellWebhookController extends Controller
{
    public function __invoke(Request $request, VoiceProviderInterface $provider, VoiceEventIngestor $events): JsonResponse
    {
        $raw = $request->getContent();

        if (! $provider->verifyWebhook($request->headers->all(), $raw)) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid JSON payload.'], 400);
        }

        $parsed = $provider->parseWebhook($payload);
        if ($parsed['call_id'] === '' || $parsed['event'] === '') {
            return response()->json(['ok' => true, 'ignored' => true]);
        }

        try {
            if (! $events->ingest($parsed, $payload)) {
                return response()->json(['ok' => true, 'duplicate' => true]);
            }
        } catch (Throwable $e) {
            report($e);

            // 500 so the provider retries.
            return response()->json(['message' => 'Processing failed.'], 500);
        }

        return response()->json(['ok' => true]);
    }
}
