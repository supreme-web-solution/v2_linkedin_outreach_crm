<?php

namespace App\Ai\Tools;

use App\Models\VoiceAgent;
use App\Models\VoiceAppointment;
use App\Models\VoiceCallSession;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceCampaign;
use App\Models\VoiceSetting;
use App\V2\Ai\Enums\AiToolPermission;
use App\V2\Ai\Services\AiEmployeeSettingsService;
use App\V2\Voice\VoiceLeadSource;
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
        return 'Get AI Calling status: calls, qualified leads, booked appointments, opt-outs, credits, campaigns, upcoming appointments, recent call results, voice agents, phone numbers, how many leads can be called, and whether the AI calls on its own.';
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

        return [
            'window_days' => $days,
            'summary' => app(VoiceTracking::class)->dashboardSummary($orgId, $days),
            'emergency_stop_on' => (bool) (config('ai_calling.kill_switch') || VoiceSetting::query()->where('organization_id', $orgId)->value('kill_switch')),
            'campaigns' => $campaigns,
            'voice_agents' => VoiceAgent::query()->where('organization_id', $orgId)->where('status', '!=', VoiceAgent::STATUS_DELETED)->get(['name', 'status'])->toArray(),
            'phone_numbers' => VoicePhoneNumber::query()->where('organization_id', $orgId)->where('status', 'active')->pluck('e164')->all(),
            'leads' => app(VoiceLeadSource::class)->summary($this->context->user->id),
            'calls_leads_on_its_own' => (bool) app(AiEmployeeSettingsService::class)->for($this->context->user, $orgId)->auto_call,
            'recent_calls' => VoiceCallSession::query()->where('organization_id', $orgId)->countsAsCall()->with('contact:id,name')
                ->latest('id')->limit(10)->get()
                ->map(fn (VoiceCallSession $c) => ['who' => $c->contact?->name, 'status' => $c->status, 'outcome' => $c->outcome, 'summary' => mb_substr((string) $c->summary, 0, 300), 'seconds' => $c->duration_seconds])
                ->all(),
            'upcoming_appointments' => $upcoming,
            'url' => url('/ai-calling'),
        ];
    }
}
