<?php

namespace App\Http\Controllers\V2;

use App\Http\Controllers\Controller;
use App\V2\Voice\VoiceCallbackRouter;
use App\V2\Voice\VoiceProviderInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** Retell asks us what to do with a call coming in to a shared number. */
class RetellInboundController extends Controller
{
    public function __invoke(Request $request, VoiceProviderInterface $provider, VoiceCallbackRouter $router): JsonResponse
    {
        if (! $provider->verifyWebhook($request->headers->all(), $request->getContent())) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        $call = (array) data_get(json_decode($request->getContent(), true), 'call_inbound', []);

        try {
            $answer = $router->answer((string) ($call['from_number'] ?? ''), (string) ($call['to_number'] ?? ''));
        } catch (Throwable $e) {
            report($e);
            $answer = [];
        }

        // An empty answer lets the number's own agent pick up.
        return response()->json(['call_inbound' => $answer ?: new \stdClass]);
    }
}
