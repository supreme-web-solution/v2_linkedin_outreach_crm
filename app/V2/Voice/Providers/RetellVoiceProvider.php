<?php

namespace App\V2\Voice\Providers;

use App\Http\Controllers\V2\RetellToolsController;
use App\Models\VoiceAgent;
use App\Models\VoiceSetting;
use App\V2\Voice\PublicUrl;
use App\V2\Voice\VoiceProviderInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class RetellVoiceProvider implements VoiceProviderInterface
{
    public function key(): string
    {
        return 'retell';
    }

    public function configured(): bool
    {
        return filled($this->apiKey());
    }

    private function apiKey(): string
    {
        return (string) config('ai_calling.retell.api_key', '');
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl((string) config('ai_calling.retell.base_url'))
            ->withToken($this->apiKey())
            ->acceptJson()
            ->asJson()
            ->timeout(30);
    }

    public function syncAgent(VoiceAgent $agent, string $prompt, string $webhookUrl): array
    {
        $tools = [[
            'type' => 'end_call',
            'name' => 'end_call',
            'description' => 'End the call politely when the conversation is finished, the person is not interested, or asks not to be called again.',
        ]];

        if (filled($agent->transfer_number)) {
            $tools[] = [
                'type' => 'transfer_call',
                'name' => 'transfer_to_human',
                'description' => 'Transfer the call to a human teammate when the prospect asks for a person or when escalation rules apply.',
                'transfer_destination' => ['type' => 'predefined', 'number' => $agent->transfer_number],
                'transfer_option' => ['type' => 'cold_transfer'],
            ];
        }

        if ($public = PublicUrl::base()) {
            array_push($tools, ...$this->bookingTools($public.'/api/v2/provider-events/retell-tools/'));
        }

        $llmBody = [
            'general_prompt' => $prompt,
            'general_tools' => $tools,
            'start_speaker' => 'agent',
            'begin_message' => (string) ($agent->opening_line ?: ''),
        ];

        if ($agent->provider_llm_id) {
            $llm = $this->check($this->http()->patch('/update-retell-llm/'.$agent->provider_llm_id, $llmBody), 'update LLM');
        } else {
            $llm = $this->check($this->http()->post('/create-retell-llm', $llmBody), 'create LLM');
        }
        $llmId = (string) ($llm['llm_id'] ?? $agent->provider_llm_id);

        $agentBody = [
            'agent_name' => $agent->name,
            'response_engine' => ['type' => 'retell-llm', 'llm_id' => $llmId],
            'voice_id' => $agent->voice_id ?: (string) config('ai_calling.retell.default_voice_id'),
            'language' => $agent->language ?: 'en-US',
            'webhook_url' => $webhookUrl !== '' ? $webhookUrl : null,
            'webhook_events' => ['call_started', 'call_ended', 'call_analyzed'],
            'voice_speed' => match ($agent->speaking_speed) {
                'slow' => 0.9,
                'fast' => 1.15,
                default => 1.0,
            },
            'end_call_after_silence_ms' => 20000,
            'max_call_duration_ms' => 15 * 60 * 1000, // safety ceiling; campaigns override per call
            'data_storage_setting' => VoiceSetting::query()->where('organization_id', $agent->organization_id)->value('recording_enabled')
                ? (string) config('ai_calling.retell.storage_recording_on')
                : (string) config('ai_calling.retell.storage_recording_off'),
            'post_call_analysis_data' => [
                ['type' => 'boolean', 'name' => 'interested', 'description' => 'The person showed genuine interest in the offer or in speaking with the team.'],
                ['type' => 'boolean', 'name' => 'opted_out', 'description' => 'The person asked to stop calls, be removed from the list, or said do not call again.'],
                ['type' => 'boolean', 'name' => 'wrong_number', 'description' => 'The number reached someone other than the intended contact, or the contact does not exist.'],
                ['type' => 'boolean', 'name' => 'callback_requested', 'description' => 'The person asked to be called back later.'],
                ['type' => 'boolean', 'name' => 'appointment_requested', 'description' => 'The person agreed to or asked for a meeting or appointment.'],
                ['type' => 'number', 'name' => 'interest_score', 'description' => 'Interest from 0 (none) to 100 (ready to buy).'],
                ['type' => 'string', 'name' => 'main_problem', 'description' => 'The main problem or need the person described.'],
                ['type' => 'string', 'name' => 'objections', 'description' => 'Objections raised, comma separated.'],
                ['type' => 'string', 'name' => 'next_action', 'description' => 'Recommended next action for the sales team.'],
            ],
        ];

        if ($agent->provider_agent_id) {
            $remote = $this->check($this->http()->patch('/update-agent/'.$agent->provider_agent_id, $agentBody), 'update agent');
        } else {
            $remote = $this->check($this->http()->post('/create-agent', $agentBody), 'create agent');
        }

        return [
            'llm_id' => $llmId,
            'agent_id' => (string) ($remote['agent_id'] ?? $agent->provider_agent_id),
        ];
    }

    /** Tools the agent calls back into this app with during a call. */
    private function bookingTools(string $base): array
    {
        $headers = ['X-Socifusion-Tool-Token' => RetellToolsController::token()];

        return [
            [
                'type' => 'custom',
                'name' => 'check_availability',
                'description' => 'Get real free meeting times from the team calendar. Call this before offering any times.',
                'url' => $base.'check_availability',
                'method' => 'POST',
                'headers' => $headers,
                'parameters' => ['type' => 'object', 'properties' => new \stdClass],
                'speak_during_execution' => true,
                'execution_message_description' => 'Say you are checking the calendar.',
                'timeout_ms' => 15000,
            ],
            [
                'type' => 'custom',
                'name' => 'book_appointment',
                'description' => 'Book the meeting the person agreed to. Use the exact start value returned by check_availability. Only tell the person it is booked if the result says booked is true.',
                'url' => $base.'book_appointment',
                'method' => 'POST',
                'headers' => $headers,
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'start' => ['type' => 'string', 'description' => 'Exact start value of the chosen slot from check_availability.'],
                        'email' => ['type' => 'string', 'description' => 'The email address to send the invite to, confirmed with the person.'],
                        'name' => ['type' => 'string', 'description' => 'The full name of the person.'],
                    ],
                    'required' => ['start'],
                ],
                'speak_during_execution' => true,
                'execution_message_description' => 'Say you are booking it now.',
                'timeout_ms' => 25000,
            ],
        ];
    }

    public function getCall(string $callId): array
    {
        return $this->check($this->http()->get('/v2/get-call/'.$callId), 'get call');
    }

    public function startCall(string $agentId, string $from, string $to, string $idempotencyKey, array $variables = [], array $metadata = [], ?int $maxCallSeconds = null): array
    {
        $body = [
            'from_number' => $from,
            'to_number' => $to,
            'override_agent_id' => $agentId,
            'metadata' => $metadata,
            'retell_llm_dynamic_variables' => array_map('strval', $variables),
            'honor_internal_dnc' => true,
            'idempotency_key' => preg_replace('/[^A-Za-z0-9_-]/', '-', $idempotencyKey),
        ];

        if ($maxCallSeconds !== null) {
            // Hard cap enforced by the provider so a call can never run (and bill) past the campaign limit.
            $body['agent_override'] = ['agent' => ['max_call_duration_ms' => max(60, $maxCallSeconds) * 1000]];
        }

        $res = $this->check($this->http()->post('/v2/create-phone-call', $body), 'place call');

        return ['call_id' => (string) ($res['call_id'] ?? '')];
    }

    public function stopCall(string $callId): void
    {
        // send() rather than post(): this endpoint takes no body.
        $this->check($this->http()->timeout(15)->send('POST', '/v2/stop-call/'.$callId), 'stop call');
    }

    public function verifyWebhook(array $headers, string $rawBody): bool
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $signature = $headers['x-retell-signature'] ?? null;
        $signature = is_array($signature) ? ($signature[0] ?? null) : $signature;

        if (! is_string($signature) || $this->apiKey() === ''
            || ! preg_match('/v=(\d+),d=([a-f0-9]+)/i', $signature, $m)) {
            return false;
        }

        $tolerance = (int) config('ai_calling.retell.webhook_tolerance_seconds', 300);
        if (abs((int) (microtime(true) * 1000) - (int) $m[1]) > $tolerance * 1000) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody.$m[1], $this->apiKey()), strtolower($m[2]));
    }

    public function parseWebhook(array $payload): array
    {
        $event = (string) ($payload['event'] ?? '');
        $call = is_array($payload['call'] ?? null) ? $payload['call'] : [];
        $callId = (string) ($call['call_id'] ?? '');

        return [
            'event_key' => 'retell:'.$event.':'.$callId,
            'event' => $event,
            'call_id' => $callId,
            'call' => $call,
        ];
    }

    public function listVoices(): array
    {
        $voices = $this->check($this->http()->get('/list-voices'), 'list voices');

        return collect($voices)->filter(fn ($v) => is_array($v) && isset($v['voice_id']))->map(fn ($v) => [
            'id' => (string) $v['voice_id'],
            'name' => (string) ($v['voice_name'] ?? $v['voice_id']),
            'provider' => (string) ($v['provider'] ?? ''),
            'gender' => (string) ($v['gender'] ?? ''),
            'accent' => $v['accent'] ?? null,
            'preview' => $v['preview_audio_url'] ?? null,
        ])->values()->all();
    }

    public function importNumber(string $e164, string $terminationUri, string $username, string $password, ?string $outboundAgentId = null, ?string $inboundWebhookUrl = null): void
    {
        $body = [
            'phone_number' => $e164,
            'termination_uri' => $terminationUri,
            'sip_trunk_auth_username' => $username,
            'sip_trunk_auth_password' => $password,
            'transport' => (string) config('ai_calling.retell.import_transport', 'TCP'),
        ];
        if ($outboundAgentId) {
            $body['outbound_agents'] = [['agent_id' => $outboundAgentId, 'weight' => 1]];
        }

        if ($inboundWebhookUrl) {
            // Retell asks this address who should answer each incoming call.
            $body['inbound_webhook_url'] = $inboundWebhookUrl;
        }

        $this->check($this->http()->post('/import-phone-number', $body), 'import number');
    }

    public function deleteNumber(string $e164): void
    {
        $response = $this->http()->delete('/delete-phone-number/'.$e164);

        // An unknown number is reported as 404, or as 422 saying it cannot be found.
        if ($response->status() === 404
            || ($response->status() === 422 && preg_match('/not found|cannot find/i', $response->body()))) {
            return;
        }
        $this->check($response, 'delete number');
    }

    public function forwardIncomingCalls(string $e164, ?string $to): void
    {
        // "Backup mode": callers go straight to the fallback number, before any agent is picked.
        $this->check($this->http()->patch('/update-phone-number/'.$e164, [
            'fallback_number' => $to,
            'inbound_fallback_enabled' => $to !== null,
        ]), 'forward calls');
    }

    /** @return array<mixed> */
    private function check(Response $response, string $what): array
    {
        if ($response->failed()) {
            throw new RuntimeException("Retell {$what} failed ({$response->status()}): ".mb_substr((string) $response->body(), 0, 300));
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
