<?php

namespace App\V2\Voice;

use App\Models\VoiceAgent;

/**
 * Provider abstraction: Socifusion stores its own agent/campaign config and
 * each adapter translates it for the underlying voice vendor.
 */
interface VoiceProviderInterface
{
    public function key(): string;

    public function configured(): bool;

    /**
     * Create or update the provider-side agent for a Socifusion agent version.
     *
     * @return array{llm_id: string, agent_id: string}
     */
    public function syncAgent(VoiceAgent $agent, string $prompt, string $webhookUrl): array;

    /**
     * Place an outbound call. The idempotency key makes retries safe.
     *
     * @param  array<string, string>  $variables
     * @param  array<string, mixed>  $metadata
     * @return array{call_id: string}
     */
    public function startCall(string $agentId, string $from, string $to, string $idempotencyKey, array $variables = [], array $metadata = [], ?int $maxCallSeconds = null): array;

    /** Hang up a call that is ringing or being spoken. Throws when it could not be ended. */
    public function stopCall(string $callId): void;

    public function verifyWebhook(array $headers, string $rawBody): bool;

    /**
     * Normalise a webhook payload.
     *
     * @return array{event_key: string, event: string, call_id: string, call: array<string, mixed>}
     */
    public function parseWebhook(array $payload): array;

    /** @return list<array{id: string, name: string, provider: string, gender: string, accent: ?string, preview: ?string}> */
    public function listVoices(): array;

    /**
     * Current state of a call, used when events cannot be pushed to us.
     *
     * @return array<string, mixed>
     */
    public function getCall(string $callId): array;

    /** Register a SIP-trunked number so the provider can dial out through it. */
    public function importNumber(string $e164, string $terminationUri, string $username, string $password, ?string $outboundAgentId = null, ?string $inboundWebhookUrl = null): void;

    /** Forget an imported number. Succeeds if it is not there. */
    public function deleteNumber(string $e164): void;

    /** Send calls coming in to a number on to another phone. Null stops that. */
    public function forwardIncomingCalls(string $e164, ?string $to): void;
}
