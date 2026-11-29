<?php

namespace App\V2\Voice;

use App\Models\User;
use App\Models\V2Call;
use App\Models\VoiceAppointment;
use App\Models\VoiceCallSession;
use App\V2\Services\CalendarBookingFailed;
use App\V2\Services\CallCalendarService;
use App\V2\Services\CallOrchestrationService;
use Carbon\Carbon;
use Throwable;

/**
 * Lets the voice agent offer and book meetings on the campaign owner's real calendar.
 * A booking is only reported as confirmed when the calendar returned an event id,
 * so the agent never claims an appointment the calendar did not accept.
 */
class VoiceBookingService
{
    public function __construct(private readonly CallCalendarService $calendar) {}

    private function owner(VoiceCallSession $session): ?User
    {
        return User::query()->find($session->ownerId());
    }

    /** @return array{available: bool, slots: list<array{start: string, label: string}>, message: string} */
    public function availability(VoiceCallSession $session, int $limit = 3): array
    {
        $owner = $this->owner($session);
        if (! $owner || ! $this->calendar->isAvailable($owner->id)) {
            return ['available' => false, 'slots' => [], 'message' => 'No calendar is connected. Tell the person the team will email them times.'];
        }

        // Spread suggestions over different days so the prospect gets real choice.
        $byDay = [];
        foreach ($this->calendar->availableSlotsForUser($owner) as $slot) {
            $byDay[substr($slot['start'], 0, 10)][] = $slot;
        }
        $picked = [];
        foreach ($byDay as $slots) {
            $picked[] = $slots[0];
            if (count($picked) >= $limit) {
                break;
            }
        }

        $out = array_map(fn ($s) => ['start' => $s['start'], 'label' => $s['label']], $picked);

        return [
            'available' => $out !== [],
            'slots' => $out,
            'message' => $out === []
                ? 'No free times were found. Tell the person the team will email them times.'
                : 'Offer these times, saying they are '.app(CallOrchestrationService::class)->timezoneFor($owner).' time. When the person picks one, call book_appointment with its exact start value.',
        ];
    }

    /**
     * @return array{booked: bool, message: string, when?: string}
     */
    public function book(VoiceCallSession $session, string $startIso, ?string $email, ?string $name): array
    {
        $owner = $this->owner($session);
        if (! $owner) {
            return ['booked' => false, 'message' => 'Booking is unavailable. Say the team will follow up by email.'];
        }

        // Already booked on this call: report it instead of double-booking.
        $existing = VoiceAppointment::query()->where('call_session_id', $session->id)->first();
        if ($existing) {
            return $this->result($existing, $owner);
        }

        try {
            $start = Carbon::parse($startIso);
        } catch (Throwable) {
            return ['booked' => false, 'message' => 'That time was not understood. Offer the times again.'];
        }

        $slot = collect($this->calendar->availableSlotsForUser($owner))
            ->first(fn ($s) => Carbon::parse($s['start'])->equalTo($start));
        if (! $slot) {
            return ['booked' => false, 'message' => 'That time is no longer free. Offer other times.'];
        }

        $contact = $session->contact;
        $email = trim((string) ($email ?: data_get($contact?->meta, 'email', ''))) ?: null;
        if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['booked' => false, 'message' => 'The email address was not valid. Ask the person to repeat it.'];
        }

        try {
            $call = V2Call::query()->create([
                'user_id' => $owner->id,
                'organization_id' => $session->organization_id,
                'prospect_name' => $name ?: $contact?->name,
                'prospect_headline' => trim(($contact?->job_title ?? '').' '.($contact?->company ? '@ '.$contact->company : '')) ?: null,
                'status' => 'scheduling',
                'meta' => ['voice_session_id' => $session->id, 'phone' => $session->to_number],
            ]);

            $call = $this->calendar->bookCallAt($call, $owner, $start, 'ai_call', $email);
        } catch (CalendarBookingFailed $e) {
            report($e);
            // Still recorded below, unconfirmed, so the owner sees the time that was asked for.
            $call = $call->fresh();
        } catch (Throwable $e) {
            report($e);

            return ['booked' => false, 'message' => 'The calendar could not book that time. Say the team will confirm by email.'];
        }

        $meta = is_array($call->meta) ? $call->meta : [];
        $confirmed = filled($meta['calendar_event_id'] ?? null);

        $appointment = VoiceAppointment::query()->create([
            'organization_id' => $session->organization_id,
            'call_session_id' => $session->id,
            'contact_id' => $session->contact_id,
            'v2_call_id' => $call->id,
            'prospect_name' => $name ?: $contact?->name,
            'prospect_email' => $email,
            'starts_at' => $start,
            'status' => $confirmed ? 'confirmed' : 'unconfirmed',
            'meeting_url' => $meta['meeting_url'] ?? null,
        ]);

        return $this->result($appointment, $owner, $slot['label'] ?? null);
    }

    /** @return array{booked: bool, message: string, when?: string} */
    private function result(VoiceAppointment $a, User $owner, ?string $label = null): array
    {
        if ($a->status === 'confirmed') {
            return [
                'booked' => true,
                'when' => $label ?? $a->starts_at->setTimezone(app(CallOrchestrationService::class)->timezoneFor($owner))->format('D, M j g:i A T'),
                'message' => 'The appointment is confirmed on the calendar. You may tell the person it is booked and that an invite will be emailed.',
            ];
        }

        return [
            'booked' => false,
            'message' => 'The time was reserved but the calendar has not confirmed it. Do NOT say it is booked. Say the team will confirm by email.',
        ];
    }
}
