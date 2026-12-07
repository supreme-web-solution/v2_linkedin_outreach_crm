<?php

namespace App\V2\Voice;

use App\Mail\VoiceFollowUpMail;
use App\Models\User;
use App\Models\VoiceAppointment;
use App\Models\VoiceCallSession;
use App\V2\Services\CallOrchestrationService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Picks the next action from the real call outcome. Each action is recorded on the
 * session ("followups") so repeated or reordered webhooks never send twice.
 *
 *  appointment booked      -> confirmation email to the prospect (they just agreed to it)
 *  every finished call     -> email to the owner, only if they switched these emails on
 *  opted_out / wrong_number / not_interested -> nothing is sent to the prospect; sales follow-up stops
 *
 * The notification bell works either way.
 */
class VoiceFollowUpService
{
    public function __construct(private readonly VoiceTracking $tracking) {}

    /** Notification bell entry for outcomes the owner should notice (including opt-outs). */
    private function bell(VoiceCallSession $session, string $outcome): void
    {
        $title = match ($outcome) {
            'appointment_booked' => 'AI call booked an appointment with',
            'appointment_requested' => 'AI call: appointment needs confirming with',
            'interested' => 'AI call found an interested lead:',
            'callback' => 'Callback requested by',
            'opted_out' => 'Opt-out recorded for',
            default => null,
        };
        $owner = User::query()->find($session->ownerId());
        if ($title === null || ! $owner) {
            return;
        }

        $who = $session->contact?->name ?: $session->to_number;
        $this->once($session, 'bell_'.$outcome, fn () => $this->tracking->notify($owner, (int) $session->organization_id, "{$title} {$who}", [
            'type' => 'ai_call_'.$outcome,
            'href' => '/ai-calling/history',
            'session_id' => $session->id,
        ]));
    }

    public function run(VoiceCallSession $session): void
    {
        $outcome = (string) $session->outcome;
        $this->bell($session, $outcome);

        $declined = in_array($outcome, ['', 'opted_out', 'wrong_number', 'not_interested', 'no_answer', 'voicemail', 'failed', 'completed'], true);
        $appointment = $declined ? null : VoiceAppointment::query()->where('call_session_id', $session->id)->first();
        if ($appointment && $appointment->status === 'confirmed' && $appointment->prospect_email) {
            $owner = User::query()->find($session->ownerId());
            $zone = $owner ? app(CallOrchestrationService::class)->timezoneFor($owner) : (string) config('app.timezone');
            $when = $appointment->starts_at->setTimezone($zone)->format('l, F j \a\t g:i A T');
            $this->once($session, 'confirmation_email', fn () => app(\App\V2\WhiteLabel\BrandContext::class)->runFor($owner, fn () => Mail::to($appointment->prospect_email)->send(new VoiceFollowUpMail(
                'Your appointment is confirmed',
                'Hi '.($appointment->prospect_name ?: 'there').',',
                array_values(array_filter([
                    'Thanks for speaking with us. Your appointment is booked for '.$when.'.',
                    $appointment->meeting_url ? 'Join link: '.$appointment->meeting_url : 'A calendar invitation will arrive separately.',
                    'If you need to change the time, just reply to this email.',
                ])),
            ))));
        }

        $this->emailOwner($session);
    }

    /** One email to the owner per finished call, only if they switched these emails on. */
    public function emailOwner(VoiceCallSession $session): void
    {
        $outcome = (string) $session->outcome;
        $owner = User::query()->find($session->ownerId());
        if ($outcome === '' || ! $owner?->ai_call_emails || blank($owner->email)) {
            return;
        }

        $appointment = VoiceAppointment::query()->where('call_session_id', $session->id)->first();
        $closed = in_array($outcome, ['opted_out', 'wrong_number'], true);

        $this->once($session, 'owner_alert', fn () => app(\App\V2\WhiteLabel\BrandContext::class)->runFor($owner, fn () => Mail::to($owner->email)->send(new VoiceFollowUpMail(
            match ($outcome) {
                'appointment_booked' => 'AI call booked an appointment',
                'appointment_requested' => 'AI call: appointment needs confirming',
                'interested' => 'AI call found an interested lead',
                'callback' => 'A prospect asked for a callback',
                'not_interested' => 'AI call finished: not interested',
                'no_answer' => 'AI call: no answer',
                'voicemail' => 'AI call reached voicemail',
                'opted_out' => 'AI call: they asked not to be called again',
                'wrong_number' => 'AI call: wrong number',
                'failed' => 'AI call did not connect',
                default => 'AI call finished',
            },
            'Hi '.($owner->name ?: 'there').',',
            array_values(array_filter([
                'Contact: '.($session->contact?->name ?: $session->to_number).($session->contact?->company ? ' ('.$session->contact->company.')' : ''),
                $session->interest_score !== null ? 'Interest score: '.$session->interest_score.'/100' : null,
                $session->summary ? 'Summary: '.$session->summary : null,
                ! $closed && data_get($session->analysis, 'next_action') ? 'Recommended next action: '.data_get($session->analysis, 'next_action') : null,
                ! $closed && $appointment && $appointment->status !== 'confirmed' ? 'The calendar did not confirm the booking. Please confirm the time with the prospect.' : null,
                'Review the call: '.url('/ai-calling/history'),
                'To stop these emails, turn them off at the bottom of the AI Calling overview page.',
            ])),
        ))));
    }

    private function once(VoiceCallSession $session, string $key, callable $send): void
    {
        $session->refresh();
        $done = (array) $session->followups;
        if (isset($done[$key])) {
            return;
        }

        // Claim before sending: a lost email beats a duplicate email to a prospect.
        $done[$key] = now()->toIso8601String();
        $session->forceFill(['followups' => $done])->save();

        try {
            $send();
        } catch (Throwable $e) {
            Log::warning('[AiCalling] follow-up failed', ['session' => $session->id, 'action' => $key, 'error' => $e->getMessage()]);
        }
    }
}
