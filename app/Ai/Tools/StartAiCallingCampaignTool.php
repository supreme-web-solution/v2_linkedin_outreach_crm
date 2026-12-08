<?php

namespace App\Ai\Tools;

use App\Models\VoiceCampaign;
use App\V2\Ai\Enums\AiToolPermission;
use App\V2\Ai\Services\ActionApprovalService;
use App\V2\Ai\Services\AiEmployeeSettingsService;
use App\V2\Services\EntitlementService;
use App\V2\Voice\VoiceCampaignService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Starts or resumes a campaign, which rings real people. Without the account's own
 * "call on its own" switch it only asks for approval. Same readiness rules as the UI,
 * and the compliance gate still checks every contact before each call.
 */
class StartAiCallingCampaignTool extends GatedTool
{
    public function toolName(): string
    {
        return 'start_ai_calling_campaign';
    }

    public function permission(): AiToolPermission
    {
        return AiToolPermission::Prepare;
    }

    public function description(): Stringable|string
    {
        return 'Start or resume one AI Calling campaign. Either starts it or returns an approval_id the user confirms with one reply; say which happened and never claim calls started when started is false. A stopped campaign can only be restarted by a person in the app.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'campaign_id' => $schema->integer()->description('AI Calling campaign id'),
        ];
    }

    protected function run(Request $request): array
    {
        $user = $this->context->user;
        $orgId = (int) $this->context->organizationId;

        if (! app(EntitlementService::class)->canAccessAiCalling($user)) {
            return ['started' => false, 'message' => 'AI Calling is an add-on that is not enabled for this account.'];
        }

        $campaign = VoiceCampaign::query()->where('organization_id', $orgId)->find((int) ($request['campaign_id'] ?? 0));
        if (! $campaign) {
            return ['started' => false, 'message' => 'Campaign not found.'];
        }

        $campaigns = app(VoiceCampaignService::class);
        $action = $campaign->status === 'paused' ? 'resume' : 'start';
        $settings = app(AiEmployeeSettingsService::class)->for($user, $orgId);
        $summary = ['id' => $campaign->id, 'name' => $campaign->name];

        if ($settings->auto_call && $settings->autonomy_level >= 2) {
            $result = $campaigns->setStatus($campaign, $action, $user, 'soci');

            return ['started' => $result['ok'], 'status' => $result['status'], 'message' => $result['message'], 'campaign' => $summary];
        }

        // Do not ask for approval of something that could not run.
        if (! in_array($campaign->status, VoiceCampaignService::ACTIONS[$action], true)) {
            return ['started' => false, 'status' => $campaign->status, 'message' => 'This campaign cannot be started while it is '.$campaign->status.'.', 'campaign' => $summary];
        }
        if ($problems = $campaigns->readiness($campaign)) {
            return ['started' => false, 'message' => $problems[0], 'campaign' => $summary];
        }

        $people = $campaign->campaignContacts()->whereIn('status', VoiceCampaignService::WAITING)->count();
        $approval = app(ActionApprovalService::class)->createPending(
            $user,
            $orgId,
            $this->toolName(),
            AiToolPermission::Execute,
            [
                'type' => 'ai_calling_start',
                'goal' => "Start calling {$people} ".($people === 1 ? 'person' : 'people').": {$campaign->name}",
                'campaign_id' => $campaign->id,
                'calling_hours' => "{$campaign->calling_hours_start}-{$campaign->calling_hours_end}, {$campaign->timezone}",
                'requires_explicit_approval' => true,
            ],
            $this->context->conversation,
        );

        return [
            'started' => false,
            'approval_id' => $approval->id,
            'people_to_call' => $people,
            'campaign' => $summary,
            'message' => "Ask the user to approve (LAUNCH {$approval->id}). No calls until they do.",
        ];
    }
}
