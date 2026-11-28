<?php

namespace App\Ai\Tools;

use App\Models\VoiceAppointment;
use App\Models\VoiceAuditLog;
use App\Models\VoiceCampaign;
use App\Models\VoiceSetting;
use App\V2\Ai\Enums\AiToolPermission;
use App\V2\Voice\VoiceTracking;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

class GetAiCallingStatusTool extends GatedTool
{
    public function toolName(): string
    {
        return 'get_ai_calling_status';
    }

    public function permission(): AiToolPermission
    {
        return AiToolPermission::Read;
    }

    public function description(): Stringable|string
    {
        return 'Get AI Calling status: calls, qualified leads, booked appointments, opt-outs, credits, running campaigns, upcoming appointments and recent problems that need attention.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()->nullable()->description('Look-back window in days (default 7, max 90)'),
        ];
    }

    protected function run(Request $request): array
    {
        $orgId = (int) $this->context->organizationId;
        $days = max(1, min(90, (int) ($request['days'] ?? 7)));

        $campaigns = VoiceCampaign::query()->where('organization_id', $orgId)->latest('id')->limit(10)
            ->get(['id', 'name', 'status'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'status' => $c->status, 'url' => url('/ai-calling/campaigns')])
            ->all();

        $upcoming = VoiceAppointment::query()->where('organization_id', $orgId)
            ->where('status', 'confirmed')->where('starts_at', '>=', now())
            ->orderBy('starts_at')->limit(5)->get(['id', 'starts_at', 'status'])
            ->map(fn ($a) => ['id' => $a->id, 'starts_at' => $a->starts_at?->toIso8601String()])
            ->all();

        $problems = VoiceAuditLog::query()->where('organization_id', $orgId)->where('severity', 'error')
            ->where('created_at', '>=', now()->subDays(7))->latest('id')->limit(5)->pluck('summary')->all();

        return [
            'window_days' => $days,
            'summary' => app(VoiceTracking::class)->dashboardSummary($orgId, $days),
            'emergency_stop_on' => (bool) (config('ai_calling.kill_switch') || VoiceSetting::query()->where('organization_id', $orgId)->value('kill_switch')),
            'campaigns' => $campaigns,
            'upcoming_appointments' => $upcoming,
            'recent_problems' => $problems,
            'url' => url('/ai-calling'),
        ];
    }
}
