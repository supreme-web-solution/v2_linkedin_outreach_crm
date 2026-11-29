<?php

namespace App\Jobs\V2;

use App\Models\VoiceCallSession;
use App\V2\Voice\VoiceAudit;
use App\V2\Voice\VoiceComplianceGate;
use App\V2\Voice\VoiceProviderInterface;
use App\V2\Voice\ZernioVoiceClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Places exactly one call. tries=1 on purpose: a retry must never dial twice.
 * Retries are handled by the scheduler as new attempts with new idempotency keys.
 */
class PlaceVoiceCallJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $sessionId) {}

    public function handle(VoiceProviderInterface $provider, VoiceComplianceGate $gate): void
    {
        $session = VoiceCallSession::query()->with(['campaign.agent', 'campaignContact', 'contact'])->find($this->sessionId);
        if (! $session || $session->status !== 'queued' || $session->provider_call_id) {
            return;
        }

        $campaign = $session->campaign;
        $cc = $session->campaignContact;
        $contact = $session->contact;

        if (! $campaign || ! $cc || ! $contact || ! $campaign->agent?->provider_agent_id) {
            $this->fail($session, 'missing_configuration');

            return;
        }

        // Re-check immediately before dialing: someone may have asked not to be called while it was queued.
        $verdict = $gate->check($campaign, $cc, $contact, sessionId: $session->id);
        if ($verdict) {
            $session->forceFill(['status' => 'skipped', 'error' => $verdict['reason']])->save();
            app(VoiceAudit::class)->forSession($session, 'call_blocked_at_dial', 'Call stopped by compliance check just before dialing: '.$verdict['reason'], ['reason' => $verdict['reason']], 'warning');
            if ($verdict['type'] === 'block') {
                $cc->forceFill(['status' => 'excluded', 'skip_reason' => $verdict['reason']])->save();
            } else {
                $cc->forceFill(['status' => 'pending'])->save();
            }

            return;
        }

        $quote = app(ZernioVoiceClient::class)->quote($session->from_number, $session->to_number);

        if ($quote['blocked']) {
            $session->forceFill(['status' => 'skipped', 'error' => 'destination_not_allowed'])->save();
            $cc->forceFill(['status' => 'excluded', 'skip_reason' => 'destination_not_allowed'])->save();
            app(VoiceAudit::class)->forSession($session, 'destination_not_allowed', 'Calls to the country of '.$session->to_number.' are not enabled yet. Contact support to enable it.', [], 'error');

            return;
        }

        // Remember what this destination costs so the call is charged at the real rate.
        $session->forceFill(['carrier_cents_per_minute' => $quote['cents']])->save();

        try {
            $result = $provider->startCall(
                $campaign->agent->provider_agent_id,
                $session->from_number,
                $session->to_number,
                $session->idempotency_key,
                [
                    'contact_name' => $contact->name ?: 'there',
                    'contact_company' => $contact->company ?: 'their company',
                    'contact_context' => (string) data_get($contact->meta, 'context', 'None'),
                    'agent_name' => $campaign->agent->name,
                    'business_name' => $campaign->agent->business_name,
                ],
                ['session_id' => $session->id, 'campaign_id' => $campaign->id, 'agent_version' => $session->agent_version],
                (int) $campaign->max_call_seconds,
            );

            $session->forceFill([
                'provider_call_id' => $result['call_id'] ?: null,
                'status' => 'dialing',
            ])->save();
            $cc->forceFill(['status' => 'calling', 'attempts' => $cc->attempts + 1])->save();
            app(VoiceAudit::class)->forSession($session, 'call_placed', 'Call placed to '.($contact->name ?: $session->to_number), [
                'provider_call_id' => $result['call_id'], 'attempt' => $session->attempt_number, 'agent_version' => $session->agent_version,
            ]);
        } catch (Throwable $e) {
            report($e);
            $this->fail($session, mb_substr($e->getMessage(), 0, 500));
        }
    }

    private function fail(VoiceCallSession $session, string $error): void
    {
        $session->forceFill(['status' => 'failed', 'outcome' => 'failed', 'error' => $error, 'ended_at' => now()])->save();
        app(VoiceAudit::class)->forSession($session, 'call_failed', 'Call could not be placed to '.$session->to_number, ['error' => $error], 'error');

        $cc = $session->campaignContact;
        if ($cc) {
            $attempts = $cc->attempts + 1;
            $campaign = $session->campaign;
            $retry = $campaign && $attempts < $campaign->max_attempts;
            $cc->forceFill([
                'attempts' => $attempts,
                'status' => $retry ? 'pending' : 'failed',
                'last_outcome' => 'failed',
                'next_attempt_at' => $retry ? now()->addMinutes((int) $campaign->retry_interval_minutes) : null,
            ])->save();
        }
    }
}
