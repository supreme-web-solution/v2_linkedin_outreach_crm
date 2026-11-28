<?php

namespace App\V2\Voice;

use App\Models\User;
use App\Models\VoiceCampaign;
use App\Models\VoiceSetting;

/**
 * Campaign lifecycle shared by the UI and by Soci (the AI Employee), so both
 * follow the same readiness rules and leave the same audit trail.
 * Starting calls never bypasses the compliance gate: the scheduler still checks every contact.
 */
class VoiceCampaignService
{
    public function __construct(private readonly VoiceAudit $audit) {}

    /** @return list<string> Reasons the campaign cannot run yet (empty = ready). */
    public function readiness(VoiceCampaign $campaign): array
    {
        $campaign->loadMissing(['agent', 'phoneNumber']);
        $problems = [];

        if ($campaign->agent?->status !== 'published') {
            $problems[] = 'Publish the voice agent first.';
        }
        if ($campaign->phoneNumber?->status !== 'active') {
            $problems[] = 'Connect an active phone number.';
        }
        if (! $campaign->campaignContacts()->exists()) {
            $problems[] = 'Add contacts (with consent evidence).';
        }
        if (config('ai_calling.kill_switch') || VoiceSetting::query()->where('organization_id', $campaign->organization_id)->value('kill_switch')) {
            $problems[] = 'The emergency stop is on. A person must release it first.';
        }

        return $problems;
    }

    /**
     * @param  'start'|'pause'|'resume'|'stop'  $action
     * @return array{ok: bool, message: string, status: string}
     */
    public function setStatus(VoiceCampaign $campaign, string $action, ?User $user, string $via = 'ui'): array
    {
        if (in_array($action, ['start', 'resume'], true)) {
            $problems = $this->readiness($campaign);
            if ($problems !== []) {
                return ['ok' => false, 'message' => $problems[0], 'status' => (string) $campaign->status];
            }
        }

        $new = match ($action) {
            'start', 'resume' => 'running',
            'pause' => 'paused',
            'stop' => 'stopped',
        };
        $campaign->forceFill(['status' => $new])->save();

        $this->audit->user(
            $user,
            (int) $campaign->organization_id,
            'campaign_'.$action,
            ucfirst($action)." campaign {$campaign->name}".($via === 'soci' ? ' (requested through Soci)' : ''),
            'voice_campaign',
            $campaign->id,
            ['via' => $via],
            $action === 'stop' ? 'warning' : 'info',
        );

        return ['ok' => true, 'status' => $new, 'message' => 'Campaign '.match ($action) {
            'start' => 'started', 'resume' => 'resumed', 'pause' => 'paused', 'stop' => 'stopped',
        }.'.'];
    }

    /** Turn the emergency stop on (anyone can). Only a person in the UI can turn it off. */
    public function emergencyStop(int $organizationId, ?User $user, string $via = 'ui'): void
    {
        VoiceSetting::query()->updateOrCreate(['organization_id' => $organizationId], ['kill_switch' => true]);
        $this->audit->user($user, $organizationId, 'kill_switch_on', 'EMERGENCY STOP activated: all AI calling halted'.($via === 'soci' ? ' (requested through Soci)' : ''), null, null, ['via' => $via], 'warning');
    }
}
