<?php

namespace App\Ai\Tools;

use App\Models\VoiceAgent;
use App\V2\Ai\Enums\AiToolPermission;
use App\V2\Services\EntitlementService;
use App\V2\Voice\VoiceAgentService;
use App\V2\Voice\VoiceAgentTemplates;
use App\V2\Voice\VoiceAudit;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/** Creates and publishes the voice agent that speaks on calls. It places no call. */
class SetupAiVoiceAgentTool extends GatedTool
{
    public function toolName(): string
    {
        return 'setup_ai_voice_agent';
    }

    public function permission(): AiToolPermission
    {
        return AiToolPermission::Prepare;
    }

    public function description(): Stringable|string
    {
        return 'Create and publish an AI voice agent for phone calls, or publish an unpublished one with the same name. Needs the business name and what it offers; take them from what you already know about the user, otherwise ask. Never invent facts, prices or services.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Name the agent uses on calls, e.g. Sarah'),
            'business_name' => $schema->string()->description('Business it calls for'),
            'offer' => $schema->string()->description('What the business sells or does, in the user\'s own facts'),
            'type' => $schema->string()->nullable()->enum(array_keys(VoiceAgentTemplates::all()))->description('Kind of call (default lead_qualifier)'),
            'questions' => $schema->array()->items($schema->string())->nullable()->description('Questions to ask, if the user gave any'),
        ];
    }

    protected function run(Request $request): array
    {
        $user = $this->context->user;
        $orgId = (int) $this->context->organizationId;

        if (! app(EntitlementService::class)->canAccessAiCalling($user)) {
            return ['published' => false, 'message' => 'AI Calling is an add-on that is not enabled for this account.'];
        }

        $name = mb_substr(trim((string) ($request['name'] ?? '')), 0, 100);
        if ($name === '') {
            return ['published' => false, 'need' => 'name', 'message' => 'What should the agent be called?'];
        }

        $agent = VoiceAgent::query()->where('organization_id', $orgId)->where('status', '!=', VoiceAgent::STATUS_DELETED)->where('name', $name)->first();
        if ($agent?->status === 'published') {
            return ['published' => true, 'agent' => $agent->name, 'message' => 'That agent is already published.'];
        }

        if (! $agent) {
            $business = mb_substr(trim((string) ($request['business_name'] ?? '')), 0, 150);
            $offer = mb_substr(trim((string) ($request['offer'] ?? '')), 0, 4000);
            if ($business === '' || $offer === '') {
                return ['published' => false, 'need' => 'business', 'message' => 'What is the business called and what does it offer?'];
            }

            $type = (string) ($request['type'] ?? '');
            $type = array_key_exists($type, VoiceAgentTemplates::all()) ? $type : 'lead_qualifier';
            $template = VoiceAgentTemplates::get($type);
            $questions = array_slice(array_values(array_filter(array_map(fn ($q) => mb_substr(trim((string) $q), 0, 300), (array) ($request['questions'] ?? [])))), 0, 10);

            $agent = VoiceAgent::query()->create([
                'user_id' => $user->id,
                'organization_id' => $orgId,
                'name' => $name,
                'business_name' => $business,
                'template' => $type,
                'objective' => $template['objective'],
                'opening_line' => $template['opening_line'],
                'qualification_questions' => $questions ?: $template['questions'],
                'knowledge' => ['services' => $offer],
                'language' => 'en-US',
                'personality' => 'professional',
                'speaking_speed' => 'normal',
                'status' => 'draft',
            ]);
            app(VoiceAudit::class)->user($user, $orgId, 'agent_created', "Soci created agent {$agent->name}", 'voice_agent', $agent->id);
        }

        try {
            $agent = app(VoiceAgentService::class)->publish($agent);
        } catch (Throwable $e) {
            report($e);

            return ['published' => false, 'message' => 'The agent is saved but could not be published right now. Try again in a moment.'];
        }
        app(VoiceAudit::class)->user($user, $orgId, 'agent_published', "Soci published {$agent->name}", 'voice_agent', $agent->id);

        return ['published' => true, 'agent' => $agent->name, 'url' => url('/ai-calling/agents')];
    }
}
