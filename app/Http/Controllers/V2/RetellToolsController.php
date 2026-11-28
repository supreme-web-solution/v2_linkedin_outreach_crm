<?php

namespace App\Http\Controllers\V2;

use App\Http\Controllers\Controller;
use App\Models\VoiceCallSession;
use App\V2\Voice\VoiceBookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Custom functions the Retell agent can call mid-conversation.
 * Authenticated with a shared header token (set on the tool when the agent is published).
 */
class RetellToolsController extends Controller
{
    public static function token(): string
    {
        return hash_hmac('sha256', 'ai-calling-tools', (string) config('app.key'));
    }

    public function __invoke(Request $request, string $tool, VoiceBookingService $booking): JsonResponse
    {
        if (! hash_equals(self::token(), (string) $request->header('X-Socifusion-Tool-Token'))) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $callId = (string) data_get($request->all(), 'call.call_id', '');
        $session = $callId !== '' ? VoiceCallSession::query()->with(['campaign', 'contact'])->where('provider_call_id', $callId)->first() : null;
        if (! $session) {
            return response()->json(['booked' => false, 'available' => false, 'message' => 'Call not found. Say the team will follow up by email.']);
        }

        $args = (array) $request->input('args', []);

        return match ($tool) {
            'check_availability' => response()->json($booking->availability($session)),
            'book_appointment' => response()->json($booking->book(
                $session,
                (string) ($args['start'] ?? ''),
                isset($args['email']) ? (string) $args['email'] : null,
                isset($args['name']) ? (string) $args['name'] : null,
            )),
            default => response()->json(['message' => 'Unknown tool.'], 404),
        };
    }
}
