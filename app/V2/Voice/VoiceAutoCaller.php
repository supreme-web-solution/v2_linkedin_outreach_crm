<?php

namespace App\V2\Voice;

use App\Models\AiEmployeeSetting;
use App\Models\VoiceAgent;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSuppression;
use App\V2\Services\EntitlementService;

/**
 * For accounts that switched on "call new leads on its own": keeps one campaign topped up
 * with leads nobody has been set to call yet. The calls themselves go through the normal
 * scheduler, so calling hours, do-not-call, credits and the emergency stop all still apply.
 */
class VoiceAutoCaller
{
    public const PER_DAY = 25;

    public function __construct(
        private readonly VoiceLeadSource $leads,
        private readonly VoiceContactImporter $importer,
        private readonly VoiceCampaignService $campaigns,
        private readonly VoiceAudit $audit,
        private readonly EntitlementService $entitlements,
    ) {}

    /** @return int how many people were queued */
    public function run(AiEmployeeSetting $setting): int
    {
        $user = $setting->user;
        if (! $user || ! $setting->auto_call) {
            return 0;
        }

        $orgId = (int) $setting->organization_id;
        $campaign = $this->campaignFor($setting);

        if (! $setting->enabled || $setting->kill_switch || $setting->autonomy_level < 2 || ! $this->entitlements->canAccessAiCalling($user)) {
            $this->pause($setting);

            return 0;
        }

        // A person pausing or stopping it in AI Calling is respected.
        if ($campaign && in_array($campaign->status, ['paused', 'stopped'], true)) {
            return 0;
        }

        $room = self::PER_DAY - ($campaign?->campaignContacts()->whereIn('status', VoiceCampaignService::WAITING)->count() ?? 0);
        $rows = $room > 0 ? $this->leads->uncalled($user->id, $this->taken($orgId), $room) : [];

        if ($rows !== []) {
            $campaign ??= $this->createCampaign($setting);
            if (! $campaign) {
                return 0;
            }
            $imported = $this->importer->import($user->id, $orgId, $rows, 'leads:campaign-'.$campaign->id);
            $added = $this->campaigns->addPeople($campaign, $imported['contact_ids'])['added'];
            $this->audit->user($user, $orgId, 'leads_added', "Soci queued {$added} new leads on {$campaign->name}", 'voice_campaign', $campaign->id);
        }

        if ($campaign && in_array($campaign->status, ['draft', 'completed'], true)
            && $campaign->campaignContacts()->whereIn('status', VoiceCampaignService::WAITING)->exists()) {
            $this->campaigns->setStatus($campaign, 'start', $user, 'soci');
        }

        return $added ?? 0;
    }

    /** Switching it off stops the calls; the mark lets switching it on again carry on. */
    public function pause(AiEmployeeSetting $setting): void
    {
        $campaign = $this->campaignFor($setting);
        if ($campaign?->status === 'running') {
            $this->campaigns->setStatus($campaign, 'pause', $setting->user, 'soci');
            $this->mark($setting, true);
        }
    }

    public function resume(AiEmployeeSetting $setting): void
    {
        $campaign = $this->campaignFor($setting);
        if ($campaign?->status === 'paused' && ($setting->meta['auto_call_paused'] ?? false)) {
            $this->campaigns->setStatus($campaign, 'resume', $setting->user, 'soci');
        }
        $this->mark($setting, false);
    }

    private function mark(AiEmployeeSetting $setting, bool $paused): void
    {
        $setting->forceFill(['meta' => ['auto_call_paused' => $paused] + (array) $setting->meta])->save();
    }

    private function campaignFor(AiEmployeeSetting $setting): ?VoiceCampaign
    {
        return $setting->auto_call_campaign_id
            ? VoiceCampaign::query()->where('organization_id', $setting->organization_id)->find($setting->auto_call_campaign_id)
            : null;
    }

    private function createCampaign(AiEmployeeSetting $setting): ?VoiceCampaign
    {
        $orgId = (int) $setting->organization_id;
        $agent = VoiceAgent::query()->where('organization_id', $orgId)->where('status', 'published')->latest('id')->first();
        $number = VoicePhoneNumber::query()->where('organization_id', $orgId)->where('status', 'active')->first();
        $timezone = (string) ($setting->meta['auto_call_timezone'] ?? $setting->user->timezone);

        // Never call on a guessed time zone.
        if (! $agent || ! $number || ! in_array($timezone, timezone_identifiers_list(), true)) {
            return null;
        }

        $campaign = VoiceCampaign::query()->create(array_merge((array) config('ai_calling.defaults'), [
            'name' => 'Soci: new leads',
            'objective' => 'lead_qualification',
            'agent_id' => $agent->id,
            'phone_number_id' => $number->id,
            'timezone' => $timezone,
            'daily_call_limit' => self::PER_DAY,
            'user_id' => $setting->user_id,
            'organization_id' => $orgId,
            'status' => 'draft',
        ]));
        $setting->forceFill(['auto_call_campaign_id' => $campaign->id])->save();
        $this->audit->user($setting->user, $orgId, 'campaign_created', "Soci created campaign {$campaign->name}", 'voice_campaign', $campaign->id);

        return $campaign;
    }

    /** @return array<string, true> numbers already on a campaign, or that must not be called */
    private function taken(int $orgId): array
    {
        $enrolled = VoiceCampaignContact::query()
            ->whereIn('campaign_id', VoiceCampaign::query()->where('organization_id', $orgId)->select('id'))
            ->select('contact_id');

        return VoiceContact::query()->where('organization_id', $orgId)
            ->where(fn ($q) => $q->whereIn('id', $enrolled)->orWhere('do_not_call', true)->orWhere('consent_status', 'revoked'))
            ->pluck('phone_e164')
            ->merge(VoiceSuppression::query()->where('organization_id', $orgId)->pluck('phone_e164'))
            ->flip()
            ->map(fn () => true)
            ->all();
    }
}
