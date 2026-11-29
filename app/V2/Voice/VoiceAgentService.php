<?php

namespace App\V2\Voice;

use App\Models\VoiceAgent;
use App\Models\VoiceAgentVersion;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class VoiceAgentService
{
    public function __construct(private readonly VoiceProviderInterface $provider) {}

    /** Empty when this app is not reachable from the internet (results are then polled). */
    public function webhookUrl(): string
    {
        $base = PublicUrl::base();

        return $base ? $base.config('ai_calling.webhook_path') : '';
    }

    /**
     * Publish a new immutable version: build the prompt, sync to the provider,
     * and snapshot the config so every call can be tied to the version that handled it.
     */
    public function publish(VoiceAgent $agent): VoiceAgent
    {
        if (! $this->provider->configured()) {
            throw new RuntimeException('Voice provider is not configured yet. Add RETELL_API_KEY.');
        }

        // Persist the opening line as it will be spoken, so the user sees exactly what the agent says.
        $opening = $agent->opening_line ?: (string) VoiceAgentTemplates::get($agent->template)['opening_line'];
        $agent->forceFill(['opening_line' => VoiceAgentTemplates::withIntroduction($opening, (string) $agent->business_name)])->save();

        $prompt = VoiceAgentTemplates::buildPrompt($agent, PublicUrl::reachable());
        $remote = $this->provider->syncAgent($agent, $prompt, $this->webhookUrl());

        return DB::transaction(function () use ($agent, $prompt, $remote) {
            $version = $agent->version + 1;

            VoiceAgentVersion::query()->create([
                'agent_id' => $agent->id,
                'version' => $version,
                'prompt' => $prompt,
                'snapshot' => $agent->only(VoiceAgent::PUBLISHED_FIELDS),
            ]);

            $agent->forceFill([
                'version' => $version,
                'status' => 'published',
                'provider_llm_id' => $remote['llm_id'],
                'provider_agent_id' => $remote['agent_id'],
                'published_at' => now(),
            ])->save();

            return $agent->refresh();
        });
    }
}
