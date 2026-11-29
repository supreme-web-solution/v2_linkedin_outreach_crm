<?php

namespace App\Ai\Tools;

use App\Models\VoiceCampaign;
use App\V2\Ai\Enums\AiToolPermission;
use App\V2\Voice\VoiceCampaignService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/** Safe direction only: pause, stop, or the emergency stop. Releasing the stop stays with a person in the UI. */
class PauseAiCallingCampaignTool extends GatedTool
{
    public function toolName(): string
    {
        return 'pause_ai_calling_campaign';
    }

    public function permission(): AiToolPermission
    {
        return AiToolPermission::Execute;
    }

    public function description(): Stringable|string
    {
        return 'Pause one AI Calling campaign, or pause every running one. Set emergency_stop to halt all AI calling immediately; only a person can release it.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'campaign_id' => $schema->integer()->nullable()->description('AI Calling campaign id'),
            'pause_all' => $schema->boolean()->nullable(),
            'emergency_stop' => $schema->boolean()->nullable()->description('Halt all AI calling for the organization'),
        ];
    }

    protected function run(Request $request): array
    {
        $orgId = (int) $this->context->organizationId;
        $svc = app(VoiceCampaignService::class);

        if ((bool) ($request['emergency_stop'] ?? false)) {
            $svc->emergencyStop($orgId, $this->context->user, 'soci');

            return ['emergency_stop' => true, 'message' => 'Emergency stop is on. No new AI calls will be placed until a person releases it in AI Calling.'];
        }

        $query = VoiceCampaign::query()->where('organization_id', $orgId);
        if (! empty($request['campaign_id'])) {
            $query->where('id', (int) $request['campaign_id']);
        } elseif (! (bool) ($request['pause_all'] ?? false)) {
            return ['paused' => [], 'message' => 'Say which campaign to pause, or set pause_all.'];
        } else {
            $query->where('status', 'running');
        }

        $paused = [];
        foreach ($query->get() as $campaign) {
            // Only a running campaign can be paused; a stopped one stays stopped.
            if ($svc->setStatus($campaign, 'pause', $this->context->user, 'soci')['ok']) {
                $paused[] = ['id' => $campaign->id, 'name' => $campaign->name];
            }
        }

        return ['paused' => $paused, 'message' => $paused === [] ? 'Nothing to pause.' : count($paused).' campaign(s) paused.'];
    }
}
