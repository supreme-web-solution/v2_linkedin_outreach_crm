<?php

namespace App\V2\Voice;

use App\Models\User;
use App\Models\VoiceAgent;
use App\Models\VoiceCampaign;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoiceSetting;
use App\Models\VoiceSuppression;
use Illuminate\Support\Arr;

/**
 * Campaign lifecycle shared by the UI and by Soci (the AI Employee), so both
 * follow the same readiness rules and leave the same audit trail.
 * Starting calls never bypasses the compliance gate: the scheduler still checks every contact.
 */
class VoiceCampaignService
{
    /** Each action and the statuses it is allowed from. */
    public const ACTIONS = [
        'start' => ['draft', 'completed'],
        'pause' => ['running'],
        'resume' => ['paused'],
        'restart' => ['stopped', 'completed'],
        'stop' => ['draft', 'running', 'paused'],
    ];

    /** People in these states still have a call ahead of them. */
    public const WAITING = ['pending', 'queued', 'calling'];

    /** Campaigns that can be deleted: not while they may still place calls. */
    public const DELETABLE = ['draft', 'stopped', 'completed'];

    /**
     * A running campaign is complete once nobody is left to call and no call is still in progress.
     * Someone who was blocked or left out is not waiting, so they do not hold it open.
     */
    public function completeIfDone(VoiceCampaign $campaign): bool
    {
        if ($campaign->status !== 'running') {
            return false;
        }

        $waiting = $campaign->campaignContacts()->whereIn('status', self::WAITING)->exists();
        $inCall = VoiceCallSession::query()->where('campaign_id', $campaign->id)
            ->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)->exists();

        if ($waiting || $inCall) {
            return false;
        }

        $campaign->forceFill(['status' => 'completed'])->save();

        return true;
    }

    public function __construct(private readonly VoiceAudit $audit) {}

    /**
     * Put contacts on a campaign's call list. People who must not be called are left off.
     *
     * @param  list<int>  $contactIds
     * @return array{added: int, already: int, blocked: int}
     */
    public function addPeople(VoiceCampaign $campaign, array $contactIds): array
    {
        $result = ['added' => 0, 'already' => 0, 'blocked' => 0];

        foreach (array_chunk(array_values(array_unique($contactIds)), 500) as $chunk) {
            $contacts = VoiceContact::query()->where('organization_id', $campaign->organization_id)->whereIn('id', $chunk)->get();
            $suppressed = VoiceSuppression::query()->where('organization_id', $campaign->organization_id)
                ->whereIn('phone_e164', $contacts->pluck('phone_e164'))->pluck('phone_e164')->flip();
            $existing = VoiceCampaignContact::query()->where('campaign_id', $campaign->id)->whereIn('contact_id', $chunk)->get()->keyBy('contact_id');
            $new = [];

            foreach ($contacts as $contact) {
                if ($contact->do_not_call || $contact->consent_status === 'revoked' || $suppressed->has($contact->phone_e164)) {
                    $result['blocked']++;

                    continue;
                }

                $enrolled = $existing->get($contact->id);
                if (! $enrolled) {
                    $new[] = [
                        'campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => 'pending',
                        'created_at' => now(), 'updated_at' => now(),
                    ];

                    continue;
                }

                // Left out earlier only for want of a consent record, which is no longer asked for.
                if ($enrolled->status === 'excluded' && in_array($enrolled->skip_reason, ['no_consent', 'no_consent_evidence'], true)) {
                    $enrolled->forceFill(['status' => 'pending', 'skip_reason' => null])->save();
                    $result['added']++;

                    continue;
                }

                $result['already']++;
            }

            VoiceCampaignContact::query()->insert($new);
            $result['added'] += count($new);
        }

        return $result;
    }

    /**
     * @param  bool  $restarting  a stopped campaign also needs someone who is still waiting
     * @return list<string> Reasons the campaign cannot run yet (empty = ready).
     */
    public function readiness(VoiceCampaign $campaign, bool $restarting = false): array
    {
        $campaign->loadMissing(['agent', 'phoneNumber']);
        $problems = [];

        if ($campaign->agent?->status !== 'published') {
            $problems[] = $campaign->agent?->status === VoiceAgent::STATUS_DELETED
                ? 'This voice agent was deleted. Choose another one.'
                : 'Publish the voice agent first.';
        }
        if (! app(VoiceNumberPicker::class)->ready($campaign)) {
            $problems[] = app(VoiceNumberPicker::class)->shared()
                ? 'No calling number is set up yet. Please contact support.'
                : 'Connect an active phone number.';
        }
        if (! $campaign->campaignContacts()->exists()) {
            $problems[] = 'Add people to call.';
        } elseif ($restarting && ! $campaign->campaignContacts()->whereIn('status', self::WAITING)->exists()) {
            $problems[] = 'Nobody is left to call. Add more people first.';
        }
        if (config('ai_calling.kill_switch') || VoiceSetting::query()->where('organization_id', $campaign->organization_id)->value('kill_switch')) {
            $problems[] = 'The emergency stop is on. A person must release it first.';
        }

        return $problems;
    }

    /**
     * Restarting a stopped campaign carries on where it left off: people already finished or
     * left out stay that way, and the attempts already used still count.
     *
     * @param  'start'|'pause'|'resume'|'restart'|'stop'  $action
     * @return array{ok: bool, message: string, status: string}
     */
    public function setStatus(VoiceCampaign $campaign, string $action, ?User $user, string $via = 'ui'): array
    {
        $current = (string) $campaign->status;
        $refuse = fn (string $message) => ['ok' => false, 'message' => $message, 'status' => $current];

        if (! in_array($current, self::ACTIONS[$action], true)) {
            return $refuse(match ($current) {
                'draft' => 'This campaign has not been started yet.',
                'running' => 'This campaign is already running.',
                'paused' => 'This campaign is paused.',
                'stopped' => 'This campaign is stopped. Restart it from AI Calling, under Campaigns.',
                default => 'This campaign cannot be changed that way.',
            });
        }

        if (in_array($action, ['start', 'resume', 'restart'], true)) {
            $problems = $this->readiness($campaign, $action === 'restart');
            if ($problems !== []) {
                return $refuse($problems[0]);
            }
        }

        $new = match ($action) {
            'start', 'resume', 'restart' => 'running',
            'pause' => 'paused',
            'stop' => 'stopped',
        };
        $replaced = Arr::only($campaign->getDirty(), ['agent_id', 'phone_number_id']);
        $campaign->forceFill(['status' => $new])->save();

        $this->audit->user(
            $user,
            (int) $campaign->organization_id,
            'campaign_'.$action,
            ucfirst($action)." campaign {$campaign->name}".($via === 'soci' ? ' (requested through Soci)' : ''),
            'voice_campaign',
            $campaign->id,
            ['via' => $via] + $replaced + ($action === 'restart' ? ['waiting' => $campaign->campaignContacts()->whereIn('status', self::WAITING)->count()] : []),
            $action === 'stop' ? 'warning' : 'info',
        );

        return ['ok' => true, 'status' => $new, 'message' => 'Campaign '.match ($action) {
            'start' => 'started', 'resume' => 'resumed', 'restart' => 'restarted', 'pause' => 'paused', 'stop' => 'stopped',
        }.'.'];
    }

    /** Turn the emergency stop on (anyone can). Only a person in the UI can turn it off. */
    public function emergencyStop(int $organizationId, ?User $user, string $via = 'ui'): void
    {
        VoiceSetting::query()->updateOrCreate(['organization_id' => $organizationId], ['kill_switch' => true]);
        $this->audit->user($user, $organizationId, 'kill_switch_on', 'EMERGENCY STOP activated: all AI calling halted'.($via === 'soci' ? ' (requested through Soci)' : ''), null, null, ['via' => $via], 'warning');
    }
}
