<?php

namespace App\Ai\Tools;

use App\Models\VoiceCampaign;
use App\V2\Ai\Enums\AiToolPermission;
use App\V2\Voice\VoiceCampaignService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Starts or resumes a campaign. Same readiness rules as the UI, and the compliance gate
 * still checks every contact before each call. Not on the default auto-execute list.
 */
class StartAiCallingCampaignTool extends GatedTool
{
    public function toolName(): string
    {
        return 'start_ai_calling_campaign';
    }

    public function permission(): AiToolPermission
    {
        return AiToolPermission::Execute;
    }

    public function description(): Stringable|string
    {
        return 'Start or resume one AI Calling campaign. It only runs if the agent is published, a number is connected, there are people to call and the emergency stop is off. A stopped campaign can only be restarted by a person in the app.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'campaign_id' => $schema->integer()->description('AI Calling campaign id'),
        ];
    }

    protected function run(Request $request): array
    {
        $campaign = VoiceCampaign::query()
            ->where('organization_id', (int) $this->context->organizationId)
            ->find((int) ($request['campaign_id'] ?? 0));

        if (! $campaign) {
            return ['started' => false, 'message' => 'Campaign not found.'];
        }

        $action = $campaign->status === 'paused' ? 'resume' : 'start';
        $result = app(VoiceCampaignService::class)->setStatus($campaign, $action, $this->context->user, 'soci');

        return [
            'started' => $result['ok'],
            'status' => $result['status'],
            'message' => $result['message'],
            'campaign' => ['id' => $campaign->id, 'name' => $campaign->name],
        ];
    }
}
