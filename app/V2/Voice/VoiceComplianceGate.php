<?php

namespace App\V2\Voice;

use App\Models\User;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceContact;
use App\Models\VoiceSetting;
use App\Models\VoiceSuppression;
use App\V2\Services\EntitlementService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Runs before every call. A call is placed only when check() returns null.
 *
 * Result types:
 *  - 'block': this contact must not be called (excluded for the campaign)
 *  - 'defer': not now (outside hours, no credits, ...), try again later
 */
class VoiceComplianceGate
{
    public function __construct(private readonly VoiceCredits $credits) {}

    /**
     * @param  int|null  $sessionId  the call being dialed, so it does not count against its own daily limit
     * @return array{type: 'block'|'defer', reason: string}|null
     */
    public function check(VoiceCampaign $campaign, VoiceCampaignContact $cc, VoiceContact $contact, ?CarbonInterface $now = null, ?int $sessionId = null): ?array
    {
        $now = $now ? Carbon::instance($now) : now();

        if (config('ai_calling.kill_switch') || ! config('ai_calling.enabled')) {
            return ['type' => 'defer', 'reason' => 'global_kill_switch'];
        }

        $settings = VoiceSetting::query()->where('organization_id', $campaign->organization_id)->first();
        if ($settings?->kill_switch) {
            return ['type' => 'defer', 'reason' => 'org_kill_switch'];
        }

        // Add-on gating: the campaign owner must still hold AI Calling (or Bundle).
        $owner = User::query()->find($campaign->user_id);
        if ($owner && ! app(EntitlementService::class)->canAccessAiCalling($owner)) {
            return ['type' => 'defer', 'reason' => 'addon_not_active'];
        }

        if ($campaign->status !== 'running') {
            return ['type' => 'defer', 'reason' => 'campaign_not_running'];
        }

        // --- permanent blocks ---
        if ($contact->do_not_call) {
            return ['type' => 'block', 'reason' => 'do_not_call'];
        }

        if (VoiceSuppression::query()
            ->where('organization_id', $campaign->organization_id)
            ->where('phone_e164', $contact->phone_e164)
            ->exists()) {
            return ['type' => 'block', 'reason' => 'suppressed'];
        }

        // People are callable without a consent record, but a recorded refusal still stands.
        if ($contact->consent_status === 'revoked') {
            return ['type' => 'block', 'reason' => 'opted_out'];
        }

        if (! preg_match('/^\+[1-9]\d{6,14}$/', (string) $contact->phone_e164)) {
            return ['type' => 'block', 'reason' => 'invalid_number'];
        }

        $country = strtoupper((string) $contact->country);
        if ($settings && $country !== '') {
            if (in_array($country, array_map('strtoupper', (array) $settings->blocked_countries), true)) {
                return ['type' => 'block', 'reason' => 'country_blocked'];
            }
            $allowed = array_map('strtoupper', (array) $settings->allowed_countries);
            if ($allowed && ! in_array($country, $allowed, true)) {
                return ['type' => 'block', 'reason' => 'country_not_allowed'];
            }
        }

        if ($cc->attempts >= $campaign->max_attempts) {
            return ['type' => 'block', 'reason' => 'max_attempts'];
        }

        // --- temporary deferrals ---
        // Local hours only: a person whose time zone is not known waits, rather than being called by a guess.
        if ($this->timezoneFor($contact) === null) {
            return ['type' => 'defer', 'reason' => 'timezone_unknown'];
        }

        if (! $this->withinCallingWindow($campaign, $contact, $now)) {
            return ['type' => 'defer', 'reason' => 'outside_calling_hours'];
        }

        if (! $this->credits->unlimited((int) $campaign->organization_id) && $this->credits->balance((int) $campaign->organization_id) <= 0) {
            return ['type' => 'defer', 'reason' => 'insufficient_credits'];
        }

        $tz = $campaign->timezone ?: 'UTC';
        $startOfDay = $now->copy()->setTimezone($tz)->startOfDay()->utc();
        $today = VoiceCallSession::query()->countsAsCall()->where('campaign_id', $campaign->id)->where('created_at', '>=', $startOfDay)
            ->when($sessionId, fn ($q) => $q->whereKeyNot($sessionId))->count();
        if ($today >= $campaign->daily_call_limit) {
            return ['type' => 'defer', 'reason' => 'daily_limit_reached'];
        }

        // On shared numbers the platform owner caps what one workspace may make in a day, over all its campaigns.
        if (config('ai_calling.numbers.shared_mode')) {
            $cap = app(AiCallingSettings::class)->forOrganization((int) $campaign->organization_id)['max_daily_calls'];
            if ($cap > 0 && $this->callsToday((int) $campaign->organization_id, $startOfDay, $sessionId) >= $cap) {
                return ['type' => 'defer', 'reason' => 'workspace_daily_limit'];
            }
        }

        return null;
    }

    /** Calls a workspace has made since $since. Test calls from the Agents page are not counted. */
    public function callsToday(int $organizationId, CarbonInterface $since, ?int $exceptSessionId = null): int
    {
        return VoiceCallSession::query()->countsAsCall()->where('organization_id', $organizationId)
            ->where('idempotency_key', 'not like', VoiceCallSession::TEST_KEY_PREFIX.'%')
            ->where('created_at', '>=', $since)
            ->when($exceptSessionId, fn ($q) => $q->whereKeyNot($exceptSessionId))->count();
    }

    /** What a workspace may still make today on shared numbers, or null when there is no limit. @return array{limit: int, used: int}|null */
    public function dailyAllowance(int $organizationId, string $timezone): ?array
    {
        if (! config('ai_calling.numbers.shared_mode')) {
            return null;
        }
        $cap = app(AiCallingSettings::class)->forOrganization($organizationId)['max_daily_calls'];
        if ($cap <= 0) {
            return null;
        }
        $start = now()->setTimezone($timezone)->startOfDay()->utc();

        return ['limit' => $cap, 'used' => $this->callsToday($organizationId, $start)];
    }

    /** The person's own zone: as saved, else from their country code. Null when neither says. */
    public function timezoneFor(VoiceContact $contact): ?string
    {
        return $this->validTimezone($contact->timezone) ?? VoiceTimezone::fromPhone((string) $contact->phone_e164);
    }

    public function withinCallingWindow(VoiceCampaign $campaign, VoiceContact $contact, CarbonInterface $now): bool
    {
        $tz = $this->timezoneFor($contact);
        if ($tz === null) {
            return false;
        }
        $local = Carbon::instance($now)->setTimezone($tz);

        $days = $campaign->calling_days ?: config('ai_calling.defaults.calling_days');
        if (! in_array($local->dayOfWeekIso, array_map('intval', $days), true)) {
            return false;
        }

        $time = $local->format('H:i');

        return $time >= $campaign->calling_hours_start && $time < $campaign->calling_hours_end;
    }

    private function validTimezone(?string $tz): ?string
    {
        return $tz && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : null;
    }
}
