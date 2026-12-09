<?php

namespace App\V2\Voice;

use App\Models\VoiceAgent;
use App\Models\VoiceCallSession;
use App\Models\VoiceSetting;

/**
 * Someone rings a shared number back. Every workspace calls from the same numbers, so the only way
 * to know whose call it is: the workspace that last called that person from that number.
 */
class VoiceCallbackRouter
{
    /** @return array{organization_id: int, agent: ?VoiceAgent, callback_number: ?string}|null null when nobody called them */
    public function resolve(string $caller, string $dialed): ?array
    {
        $session = VoiceCallSession::query()->where('to_number', $caller)->where('from_number', $dialed)
            ->whereNotNull('provider_call_id')->latest('id')->first(['id', 'organization_id', 'agent_id']);
        if (! $session) {
            return null;
        }

        $agent = VoiceAgent::query()->where('organization_id', $session->organization_id)->where('status', 'published')
            ->whereNotNull('provider_agent_id')->find($session->agent_id);

        return [
            'organization_id' => (int) $session->organization_id,
            'agent' => $agent,
            'callback_number' => VoiceSetting::query()->where('organization_id', $session->organization_id)->value('callback_number') ?: null,
        ];
    }

    /**
     * The answer Retell wants for an incoming call: the right workspace's agent, and, when that
     * workspace gave a callback number, a way to put the caller through to it.
     *
     * @return array<string, mixed> empty when it is not a callback we can place
     */
    public function answer(string $caller, string $dialed): array
    {
        $found = $this->resolve($caller, $dialed);
        if (! $found || ! $found['agent']) {
            return [];
        }

        $answer = [
            'override_agent_id' => $found['agent']->provider_agent_id,
            'metadata' => ['organization_id' => $found['organization_id'], 'callback' => true],
        ];

        if ($found['callback_number']) {
            $answer['dynamic_variables'] = ['callback_number' => $found['callback_number']];
            $answer['agent_override'] = ['retell_llm' => ['general_tools' => [[
                'type' => 'transfer_call',
                'name' => 'put_through',
                'description' => 'Put the caller through to the team when they ask for a person or are returning a call.',
                'transfer_destination' => ['type' => 'predefined', 'number' => $found['callback_number']],
                'transfer_option' => ['type' => 'cold_transfer'],
            ]]]];
        }

        return $answer;
    }
}
