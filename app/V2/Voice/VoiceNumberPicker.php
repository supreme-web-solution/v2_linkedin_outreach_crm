<?php

namespace App\V2\Voice;

use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoicePhoneNumber;

/**
 * Decides which number a call goes out from. A campaign has its own number, unless the owner has
 * turned on shared numbers: then every campaign calls from the shared ones, whichever suits the person.
 */
class VoiceNumberPicker
{
    public function shared(): bool
    {
        return (bool) config('ai_calling.numbers.shared_mode');
    }

    /** The number a call to $to leaves from, or null when no usable number exists. */
    public function forCall(VoiceCampaign $campaign, string $to): ?VoicePhoneNumber
    {
        if (! $this->shared()) {
            $own = $campaign->phoneNumber;

            return $own && $own->status === 'active' ? $own : null;
        }

        return $this->forDestination($to);
    }

    /** The shared number a call to $to should leave from. */
    public function forDestination(string $to): ?VoicePhoneNumber
    {
        $pool = VoicePhoneNumber::query()->shared()->where('status', 'active')->orderBy('id')->get();
        if ($pool->isEmpty()) {
            return null;
        }

        // A number from the person's own country is answered more often.
        $code = VoiceCountryCodes::callingCodeOf($to);
        $local = $code ? $pool->filter(fn ($n) => VoiceCountryCodes::callingCodeOf($n->e164) === $code) : collect();
        $candidates = $local->isNotEmpty() ? $local : $pool;

        // Spread calls: the number with the fewest calls going right now goes first.
        $busy = VoiceCallSession::query()->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)
            ->whereIn('from_number', $candidates->pluck('e164'))
            ->selectRaw('from_number, count(*) as total')->groupBy('from_number')->pluck('total', 'from_number');

        return $candidates->sortBy(fn ($n) => [(int) ($busy[$n->e164] ?? 0), $n->id])->first();
    }

    /** Whether a campaign has anything to call from. */
    public function ready(VoiceCampaign $campaign): bool
    {
        return $this->shared()
            ? VoicePhoneNumber::query()->shared()->where('status', 'active')->exists()
            : $campaign->phoneNumber?->status === 'active';
    }
}
