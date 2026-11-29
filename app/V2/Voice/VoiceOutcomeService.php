<?php

namespace App\V2\Voice;

use App\Models\User;
use App\Models\V2Lead;
use App\Models\VoiceAppointment;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaignContact;
use App\Models\VoiceConsentEvent;
use App\Models\VoiceContact;
use App\Models\VoiceSetting;
use App\Models\VoiceSuppression;
use Illuminate\Support\Carbon;

/**
 * Applies normalised provider call events to Socifusion records: session state,
 * outcome, suppression on opt-out, retry scheduling, billing and CRM notes.
 * All handlers are idempotent so duplicate or reordered webhooks are harmless.
 */
class VoiceOutcomeService
{
    public function __construct(
        private readonly VoiceCredits $credits,
        private readonly VoiceFollowUpService $followUps,
    ) {}

    /** @param array{event: string, call_id: string, call: array<string, mixed>} $parsed */
    public function handle(array $parsed): ?VoiceCallSession
    {
        $session = $this->findSession($parsed['call_id'], $parsed['call']);
        if (! $session) {
            return null;
        }

        match ($parsed['event']) {
            'call_started' => $this->onStarted($session, $parsed['call']),
            'call_ended' => $this->onEnded($session, $parsed['call']),
            'call_analyzed' => $this->onAnalyzed($session, $parsed['call']),
            default => null,
        };

        return $session->refresh();
    }

    /** @param array<string, mixed> $call */
    private function findSession(string $callId, array $call): ?VoiceCallSession
    {
        if ($callId !== '') {
            $session = VoiceCallSession::query()->where('provider_call_id', $callId)->first();
            if ($session) {
                return $session;
            }
        }

        // Webhook may arrive before PlaceVoiceCallJob stored the provider id: fall back to our metadata.
        $sessionId = (int) data_get($call, 'metadata.session_id', 0);
        if ($sessionId > 0) {
            $session = VoiceCallSession::query()->find($sessionId);
            if ($session && ! $session->provider_call_id && $callId !== '') {
                $session->forceFill(['provider_call_id' => $callId])->save();
            }

            return $session;
        }

        return null;
    }

    /** @param array<string, mixed> $call */
    private function onStarted(VoiceCallSession $session, array $call): void
    {
        if (in_array($session->status, ['ended', 'failed'], true)) {
            return;
        }
        $session->forceFill([
            'status' => 'ongoing',
            'started_at' => $session->started_at ?? $this->ts($call['start_timestamp'] ?? null) ?? now(),
        ])->save();
    }

    /** @param array<string, mixed> $call */
    private function onEnded(VoiceCallSession $session, array $call): void
    {
        $reason = (string) ($call['disconnection_reason'] ?? '');
        $durationMs = (int) ($call['duration_ms'] ?? 0);
        if ($durationMs === 0 && isset($call['start_timestamp'], $call['end_timestamp'])) {
            $durationMs = (int) $call['end_timestamp'] - (int) $call['start_timestamp'];
        }
        $duration = (int) round($durationMs / 1000);

        $outcome = $session->outcome && ! in_array($session->outcome, ['failed'], true)
            ? $session->outcome
            : $this->baseOutcome($reason, $duration, (bool) data_get($call, 'call_analysis.in_voicemail'));

        $session->forceFill([
            'status' => 'ended',
            'disconnection_reason' => $reason ?: null,
            'started_at' => $session->started_at ?? $this->ts($call['start_timestamp'] ?? null),
            'ended_at' => $this->ts($call['end_timestamp'] ?? null) ?? now(),
            'duration_seconds' => $duration,
            'transcript' => $call['transcript'] ?? $session->transcript,
            // Recording links are kept only when the organization has switched recording on.
            'recording_url' => $this->recordingAllowed($session) ? ($call['recording_url'] ?? $session->recording_url) : null,
            'provider_cost_cents' => data_get($call, 'call_cost.combined_cost', $session->provider_cost_cents),
            'outcome' => $outcome,
        ])->save();

        if ($duration > 0) {
            $before = $this->credits->balance((int) $session->organization_id);
            $this->credits->chargeCall($session, (float) ($session->provider_cost_cents ?? 0), $duration);
            $this->alertIfBalanceLow($session, $before);
        }

        $this->applyFollowUp($session);

        // Nobody spoke, so no summary will follow: this is the moment to tell the owner.
        if ($duration === 0) {
            $this->followUps->emailOwner($session);
        }
    }

    /** One bell + audit entry when a charge takes the balance below the low-balance line (not on replays). */
    private function alertIfBalanceLow(VoiceCallSession $session, float $before): void
    {
        if ($this->credits->unlimited((int) $session->organization_id)) {
            return;
        }

        $threshold = (float) config('ai_calling.billing.low_balance_credits');
        $after = $this->credits->balance((int) $session->organization_id);
        if ($before < $threshold || $after >= $threshold) {
            return;
        }

        $org = (int) $session->organization_id;
        app(VoiceAudit::class)->system($org, 'low_balance', 'AI Calling credits are low ('.round($after, 2).' left). Calls pause at zero.', null, null, ['balance' => round($after, 2)], 'warning');
        $owner = User::query()->find($session->ownerId());
        if ($owner) {
            app(VoiceTracking::class)->notify($owner, $org, 'AI Calling credits are low: '.round($after).' left', ['href' => '/ai-calling/credits']);
        }
    }

    /** @param array<string, mixed> $call */
    private function onAnalyzed(VoiceCallSession $session, array $call): void
    {
        $analysis = is_array($call['call_analysis'] ?? null) ? $call['call_analysis'] : [];
        $custom = is_array($analysis['custom_analysis_data'] ?? null) ? $analysis['custom_analysis_data'] : [];

        $duration = (int) ($session->duration_seconds ?? 0);
        $outcome = $this->analysedOutcome($custom, $analysis, (string) $session->disconnection_reason, $duration);

        // A calendar booking made during the call is the strongest signal (unless they opted out).
        if (! in_array($outcome, ['opted_out', 'wrong_number'], true)) {
            $booking = VoiceAppointment::query()->where('call_session_id', $session->id)->first();
            if ($booking) {
                $outcome = $booking->status === 'confirmed' ? 'appointment_booked' : 'appointment_requested';
            }
        }

        $score = isset($custom['interest_score']) ? max(0, min(100, (int) $custom['interest_score'])) : $session->interest_score;

        $session->forceFill([
            'summary' => $analysis['call_summary'] ?? $session->summary,
            'interest_score' => $score,
            'analysis' => [
                'sentiment' => $analysis['user_sentiment'] ?? null,
                'successful' => $analysis['call_successful'] ?? null,
                'in_voicemail' => $analysis['in_voicemail'] ?? null,
                'interested' => $custom['interested'] ?? null,
                'main_problem' => $custom['main_problem'] ?? null,
                'objections' => $custom['objections'] ?? null,
                'next_action' => $custom['next_action'] ?? null,
                'appointment_requested' => $custom['appointment_requested'] ?? null,
            ],
            'transcript' => $call['transcript'] ?? $session->transcript,
            'outcome' => $outcome,
        ])->save();

        $this->applyFollowUp($session);
        $this->writeCrmNote($session);
        $this->followUps->run($session->refresh());
    }

    private function recordingAllowed(VoiceCallSession $session): bool
    {
        return (bool) VoiceSetting::query()
            ->where('organization_id', $session->organization_id)
            ->value('recording_enabled');
    }

    private function baseOutcome(string $reason, int $duration, bool $voicemail): string
    {
        if ($voicemail || $reason === 'voicemail_reached') {
            return 'voicemail';
        }
        if (in_array($reason, ['dial_no_answer', 'dial_busy', 'registered_call_timeout'], true)) {
            return 'no_answer';
        }
        if ($reason === 'dial_failed' || str_starts_with($reason, 'error_')) {
            return 'failed';
        }

        return $duration > 0 ? 'completed' : 'no_answer';
    }

    /**
     * @param  array<string, mixed>  $custom
     * @param  array<string, mixed>  $analysis
     */
    private function analysedOutcome(array $custom, array $analysis, string $reason, int $duration): string
    {
        // Opt-out always wins, even over an appointment.
        if (! empty($custom['opted_out'])) {
            return 'opted_out';
        }
        if (! empty($custom['wrong_number'])) {
            return 'wrong_number';
        }
        if (! empty($analysis['in_voicemail']) || $reason === 'voicemail_reached') {
            return 'voicemail';
        }
        if (! empty($custom['appointment_requested'])) {
            return 'appointment_requested';
        }
        if (! empty($custom['callback_requested'])) {
            return 'callback';
        }
        if (! empty($custom['interested'])) {
            return 'interested';
        }
        if ($duration > 0 && ! in_array($reason, ['dial_no_answer', 'dial_busy', 'dial_failed', 'registered_call_timeout'], true)) {
            return 'not_interested';
        }

        return $this->baseOutcome($reason, $duration, false);
    }

    /** Update the campaign contact, suppression list and retries from the session outcome. */
    private function applyFollowUp(VoiceCallSession $session): void
    {
        $cc = $session->campaignContact;
        $contact = $session->contact;
        $campaign = $session->campaign;
        $outcome = (string) $session->outcome;
        if ($session->isTest() && in_array($outcome, ['opted_out', 'wrong_number'], true)) {
            // Campaigns must never call this number. Another test call may, so testing an opt-out does not lock you out.
            VoiceSuppression::query()->firstOrCreate(
                ['organization_id' => $session->organization_id, 'phone_e164' => $session->to_number],
                ['reason' => $outcome, 'source' => 'ai_test_call', 'call_session_id' => $session->id],
            );
            VoiceContact::query()->where('organization_id', $session->organization_id)->where('phone_e164', $session->to_number)
                ->update(['do_not_call' => true, 'consent_status' => 'revoked']);

            return;
        }
        if (! $cc || ! $outcome) {
            return;
        }

        if (in_array($outcome, ['opted_out', 'wrong_number'], true)) {
            app(VoiceAudit::class)->forSession($session, $outcome === 'opted_out' ? 'opt_out_recorded' : 'wrong_number_recorded', ($outcome === 'opted_out' ? 'Opt-out recorded and number suppressed: ' : 'Wrong number suppressed: ').$session->to_number, [], 'warning');
            VoiceSuppression::query()->updateOrCreate(
                ['organization_id' => $session->organization_id, 'phone_e164' => $session->to_number],
                ['reason' => $outcome, 'source' => 'ai_call', 'call_session_id' => $session->id],
            );
            if ($contact) {
                $contact->forceFill(['do_not_call' => true, 'consent_status' => 'revoked'])->save();
                if ($outcome === 'opted_out') {
                    VoiceConsentEvent::query()->firstOrCreate(
                        ['contact_id' => $contact->id, 'status' => 'revoked', 'source' => 'ai_call:'.$session->id],
                        ['purpose' => 'ai_calling', 'evidence' => 'Opt-out during call', 'recorded_at' => now()],
                    );
                }
            }
            // Stop every pending enrolment for this number, not only this campaign.
            VoiceCampaignContact::query()
                ->where('contact_id', $session->contact_id)
                ->whereIn('status', ['pending', 'queued'])
                ->update(['status' => 'excluded', 'skip_reason' => $outcome]);
            $cc->forceFill(['status' => 'excluded', 'skip_reason' => $outcome, 'last_outcome' => $outcome])->save();

            return;
        }

        $retryable = in_array($outcome, ['no_answer', 'voicemail', 'failed'], true);
        if ($retryable && $campaign && $cc->attempts < $campaign->max_attempts) {
            $cc->forceFill([
                'status' => 'pending',
                'last_outcome' => $outcome,
                'next_attempt_at' => Carbon::now()->addMinutes((int) $campaign->retry_interval_minutes),
            ])->save();

            return;
        }

        if ($outcome === 'callback' && $campaign && $cc->attempts < $campaign->max_attempts + 1) {
            $cc->forceFill(['status' => 'pending', 'last_outcome' => $outcome, 'next_attempt_at' => now()->addDay()])->save();

            return;
        }

        $cc->forceFill(['status' => 'completed', 'last_outcome' => $outcome])->save();
    }

    private function writeCrmNote(VoiceCallSession $session): void
    {
        $leadId = $session->contact?->lead_id;
        if (! $leadId || blank($session->summary)) {
            return;
        }

        $lead = V2Lead::query()->find($leadId);
        if (! $lead) {
            return;
        }

        $data = is_array($lead->profile_data) ? $lead->profile_data : [];
        $data['ai_call'] = [
            'session_id' => $session->id,
            'outcome' => $session->outcome,
            'interest_score' => $session->interest_score,
            'summary' => $session->summary,
            'next_action' => data_get($session->analysis, 'next_action'),
            'at' => now()->toIso8601String(),
        ];
        $lead->forceFill(['profile_data' => $data])->save();
    }

    private function ts(mixed $ms): ?Carbon
    {
        return is_numeric($ms) && (int) $ms > 0 ? Carbon::createFromTimestampMs((int) $ms) : null;
    }
}
