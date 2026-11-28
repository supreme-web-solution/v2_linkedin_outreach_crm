<?php

namespace App\V2\Voice;

use App\Mail\VoiceFollowUpMail;
use App\Models\User;
use App\Models\VoiceAppointment;
use App\Models\VoiceCallSession;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Picks the next action from the real call outcome. Each action is recorded on the
 * session ("followups") so repeated or reordered webhooks never send twice.
 *
 *  appointment booked      -> confirmation email to the prospect (they just agreed to it) + owner alert
 *  interested / requested  -> owner alert with summary and recommended next action
 *  callback                -> owner alert (the scheduler also retries the call)
 *  opted_out / wrong_number / not_interested -> nothing is sent; sales follow-up stops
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
        $owner = $session->campaign?->user_id ? User::query()->find($session->campaign->user_id) : null;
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

        if ($outcome === '' || in_array($outcome, ['opted_out', 'wrong_number', 'not_interested', 'no_answer', 'voicemail', 'failed', 'completed'], true)) {
            return;
        }

        $owner = $session->campaign?->user_id ? User::query()->find($session->campaign->user_id) : null;

        $appointment = VoiceAppointment::query()->where('call_session_id', $session->id)->first();
        if ($appointment) {
            if ($appointment->status === 'confirmed' && $appointment->prospect_email) {
                $this->once($session, 'confirmation_email', fn () => Mail::to($appointment->prospect_email)->send(new VoiceFollowUpMail(
                    'Your appointment is confirmed',
                    'Hi '.($appointment->prospect_name ?: 'there').',',
                    array_values(array_filter([
                        'Thanks for speaking with us. Your appointment is booked for '.$appointment->starts_at->format('l, F j \a\t g:i A T').'.',
                        $appointment->meeting_url ? 'Join link: '.$appointment->meeting_url : 'A calendar invitation will arrive separately.',
                        'If you need to change the time, just reply to this email.',
                    ])),
                )));
            }
        }

        if ($owner && $owner->email && in_array($outcome, ['interested', 'appointment_booked', 'appointment_requested', 'callback'], true)) {
            $this->once($session, 'owner_alert', fn () => Mail::to($owner->email)->send(new VoiceFollowUpMail(
                match ($outcome) {
                    'callback' => 'A prospect asked for a callback',
                    'appointment_booked' => 'AI call booked an appointment',
                    'appointment_requested' => 'AI call: appointment needs confirming',
                    default => 'AI call found an interested lead',
                },
                'Hi '.($owner->name ?: 'there').',',
                array_values(array_filter([
                    'Contact: '.($session->contact?->name ?: $session->to_number).($session->contact?->company ? ' ('.$session->contact->company.')' : ''),
                    $session->interest_score !== null ? 'Interest score: '.$session->interest_score.'/100' : null,
                    $session->summary ? 'Summary: '.$session->summary : null,
                    data_get($session->analysis, 'next_action') ? 'Recommended next action: '.data_get($session->analysis, 'next_action') : null,
                    $appointment && $appointment->status !== 'confirmed' ? 'The calendar did not confirm the booking. Please confirm the time with the prospect.' : null,
                    'Review the call: '.url('/ai-calling/history'),
                ])),
            )));
        }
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
