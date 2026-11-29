<?php

namespace App\V2\Voice;

use App\Models\User;
use App\Models\VoiceAgent;
use App\Models\VoiceCallSession;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSetting;
use App\Models\VoiceSuppression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * One call to a number the user types, to hear an agent before it calls anyone else.
 * It is placed at once and logged, charged and followed up like any other call.
 * Calling hours do not apply; stop switches, opt-outs, credits and limits do.
 */
class VoiceTestCall
{
    public const MAX_PER_HOUR = 5;

    public const MAX_SECONDS = 300;

    public function __construct(
        private readonly VoiceProviderInterface $provider,
        private readonly ZernioVoiceClient $carrier,
        private readonly VoiceCredits $credits,
        private readonly VoiceAudit $audit,
        private readonly VoiceCallSync $sync,
    ) {}

    /** @throws VoiceTestCallException */
    public function place(User $user, VoiceAgent $agent, VoicePhoneNumber $number, string $to, ?string $name = null): VoiceCallSession
    {
        $org = (int) $agent->organization_id;

        // One at a time per workspace, so a double click cannot ring twice.
        $lock = Cache::lock("ai_calling.test_call.{$org}", 90);
        if (! $lock->get()) {
            throw new VoiceTestCallException('A test call is already being placed.');
        }

        try {
            $this->guard($org, $agent, $number, $to);

            $session = VoiceCallSession::query()->create([
                'idempotency_key' => VoiceCallSession::TEST_KEY_PREFIX.Str::uuid(),
                'organization_id' => $org,
                'started_by_user_id' => $user->id,
                'agent_id' => $agent->id,
                'agent_version' => $agent->version,
                'provider' => 'retell',
                'from_number' => $number->e164,
                'to_number' => $to,
                'status' => 'queued',
                'attempt_number' => 1,
                'scheduled_at' => now(),
            ]);

            return $this->dial($session, $agent, $name);
        } finally {
            $lock->release();
        }
    }

    /** The test call still ringing or being spoken, if there is one, after asking for its latest state. */
    public function active(int $org): ?VoiceCallSession
    {
        $session = $this->tests($org)
            ->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)
            ->where('created_at', '>', now()->subSeconds(self::MAX_SECONDS + 60))
            ->latest('id')
            ->first();

        return $session && $this->stillGoing($this->refresh($session)) ? $session : null;
    }

    /**
     * Hang up an answered test call from the app. The line is free at once; length, cost
     * and summary are filled in when they arrive.
     *
     * @throws VoiceTestCallException
     */
    public function end(VoiceCallSession $session): VoiceCallSession
    {
        if (! $this->stillGoing($session)) {
            return $session;
        }

        if (! $session->provider_call_id) {
            if ($session->created_at?->gt(now()->subMinute())) {
                throw new VoiceTestCallException('The call is still being placed. Try again in a moment.');
            }
            $session->forceFill(['status' => 'failed', 'outcome' => 'failed', 'error' => 'never_dispatched', 'ended_at' => now()])->save();

            return $session;
        }

        try {
            $this->provider->stopCall($session->provider_call_id);
        } catch (Throwable $e) {
            // It may have ended by itself a moment ago.
            if (! $this->stillGoing($this->refresh($session))) {
                return $session;
            }
            // Only an answered call can be ended, so a refusal while it rings is expected.
            if ($session->status !== 'ongoing') {
                Log::channel('ai_calling')->info('Test call not ended before it was answered', ['session' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

                throw new VoiceTestCallException('The call has not been answered yet. Decline it on your phone, or end it here once you answer.');
            }
            report($e);
            $this->audit->forSession($session, 'call_end_failed', 'Could not end the test call to '.$session->to_number, ['error' => mb_substr($e->getMessage(), 0, 500)], 'error');

            throw new VoiceTestCallException('We could not end the call from here. Please hang up on your phone.');
        }

        if ($this->stillGoing($this->refresh($session))) {
            $session->forceFill(['status' => 'ended', 'ended_at' => now()])->save();
        }
        $this->audit->forSession($session, 'test_call_ended', 'Test call to '.$session->to_number.' ended from the app');

        return $session;
    }

    private function tests(int $org): Builder
    {
        return VoiceCallSession::query()->where('organization_id', $org)->where('idempotency_key', 'like', VoiceCallSession::TEST_KEY_PREFIX.'%');
    }

    /** Ask for the result, in case it has not been pushed to us. */
    private function refresh(VoiceCallSession $session): VoiceCallSession
    {
        if ($session->provider_call_id) {
            $this->sync->sync($session);
            $session->refresh();
        }

        return $session;
    }

    private function stillGoing(VoiceCallSession $session): bool
    {
        return in_array($session->status, VoiceCallSession::ACTIVE_STATUSES, true);
    }

    private function guard(int $org, VoiceAgent $agent, VoicePhoneNumber $number, string $to): void
    {
        $refuse = fn (string $why) => throw new VoiceTestCallException($why);

        if (! $this->provider->configured() || ! $this->carrier->configured()) {
            $refuse('AI Calling is not ready yet. Please contact support.');
        }
        if (config('ai_calling.kill_switch') || ! config('ai_calling.enabled')) {
            $refuse('Calling is paused right now. Please try again later.');
        }
        if (VoiceSetting::query()->where('organization_id', $org)->value('kill_switch')) {
            $refuse('The emergency stop is on. Release it first.');
        }
        if ($agent->status !== 'published' || ! $agent->provider_agent_id) {
            $refuse('Publish this voice agent first.');
        }
        if ($number->status !== 'active') {
            $refuse('That calling number is not ready yet.');
        }
        if ($to === $number->e164) {
            $refuse('That is the number the agent calls from. Enter your own phone number.');
        }

        // An opt-out heard on an earlier test does not stop testing; any other one does.
        $optedOut = VoiceSuppression::query()->where('organization_id', $org)->where('phone_e164', $to)
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'ai_test_call'))->exists();
        $blockedContact = VoiceContact::query()->where('organization_id', $org)->where('phone_e164', $to)->where('do_not_call', true)->exists()
            && ! VoiceSuppression::query()->where('organization_id', $org)->where('phone_e164', $to)->where('source', 'ai_test_call')->exists();
        if ($optedOut || $blockedContact) {
            $refuse('This number asked not to be called.');
        }

        if (! $this->credits->unlimited($org) && $this->credits->balance($org) <= 0) {
            $refuse('You are out of calling credits.');
        }

        if ($this->active($org)) {
            $refuse('A test call is still in progress. End it or wait for it to finish.');
        }
        if ($this->tests($org)->whereNotNull('provider_call_id')->where('created_at', '>', now()->subHour())->count() >= self::MAX_PER_HOUR) {
            $refuse('You have made '.self::MAX_PER_HOUR.' test calls in the last hour. Please try again later.');
        }

        $inFlight = fn (?int $organizationId) => VoiceCallSession::query()
            ->when($organizationId, fn ($q) => $q->where('organization_id', $organizationId))
            ->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)->count();
        if ($inFlight($org) >= (int) config('ai_calling.org_max_concurrent') || $inFlight(null) >= (int) config('ai_calling.provider_max_concurrent')) {
            $refuse('All lines are busy. Try again in a minute.');
        }
    }

    private function dial(VoiceCallSession $session, VoiceAgent $agent, ?string $name): VoiceCallSession
    {
        $quote = $this->carrier->quote($session->from_number, $session->to_number);
        if ($quote['blocked']) {
            $session->forceFill(['status' => 'skipped', 'outcome' => 'failed', 'error' => 'destination_not_allowed', 'ended_at' => now()])->save();
            $this->audit->forSession($session, 'destination_not_allowed', 'Calls to the country of '.$session->to_number.' are not enabled yet. Contact support to enable it.', [], 'error');

            throw new VoiceTestCallException('Calls to that country are not enabled yet. Contact support to turn them on.');
        }

        $session->forceFill(['carrier_cents_per_minute' => $quote['cents']])->save();

        try {
            $result = $this->provider->startCall(
                $agent->provider_agent_id,
                $session->from_number,
                $session->to_number,
                $session->idempotency_key,
                [
                    'contact_name' => trim((string) $name) ?: 'there',
                    'contact_company' => 'their company',
                    'contact_context' => 'None',
                    'agent_name' => $agent->name,
                    'business_name' => $agent->business_name,
                ],
                ['session_id' => $session->id, 'agent_version' => $session->agent_version, 'test' => true],
                self::MAX_SECONDS,
            );
        } catch (Throwable $e) {
            report($e);
            $error = mb_substr($e->getMessage(), 0, 500);
            $session->forceFill(['status' => 'failed', 'outcome' => 'failed', 'error' => $error, 'ended_at' => now()])->save();
            $this->audit->forSession($session, 'call_failed', 'Test call could not be placed to '.$session->to_number, ['error' => $error], 'error');

            throw new VoiceTestCallException('The call could not be placed right now. Please try again, or contact support.');
        }

        $session->forceFill(['provider_call_id' => $result['call_id'] ?: null, 'status' => 'dialing'])->save();
        $this->audit->forSession($session, 'test_call_placed', 'Test call placed to '.$session->to_number, [
            'provider_call_id' => $result['call_id'], 'agent_version' => $session->agent_version, 'user' => $session->started_by_user_id,
        ]);

        return $session;
    }
}
