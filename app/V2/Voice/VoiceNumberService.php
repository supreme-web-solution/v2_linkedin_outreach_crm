<?php

namespace App\V2\Voice;

use App\Models\VoiceAgent;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoicePhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Connects a Zernio phone number to Retell:
 * create SIP trunk (inbound host = Retell) -> attach the number -> import it into Retell
 * using Zernio's termination URI and digest credentials.
 */
class VoiceNumberService
{
    private const NEEDS_ID_CHECK = 'Numbers in that country need an identity check first. Choose the country and verify your identity to get one.';

    /** Asked for once per request. */
    private ?array $records = null;

    public function __construct(
        private readonly ZernioVoiceClient $zernio,
        private readonly VoiceProviderInterface $provider,
    ) {}

    /** Free numbers this customer can pick (this app's, not used by any workspace). @return list<array{e164: string, country: string}> */
    public function freeNumbers(int $organizationId): array
    {
        $this->requireConfigured();
        $taken = VoicePhoneNumber::query()->whereIn('status', ['active', 'connecting'])->pluck('e164')->all();

        return collect($this->appNumbers($organizationId))
            ->reject(fn ($n) => in_array($n['e164'], $taken, true))
            ->map(fn ($n) => ['e164' => $n['e164'], 'country' => $n['country']])
            ->values()->all();
    }

    /**
     * Numbers this workspace asked for that are not ready: waiting for approval or turned down.
     *
     * @return list<array{e164: string, country: string, state: 'waiting'|'action'|'setup'|'declined', reason: ?string, verify_url: ?string}>
     */
    public function pendingNumbers(int $organizationId): array
    {
        $this->requireConfigured();

        return $this->describePending(fn ($n) => $this->askedForBy($n) === $organizationId);
    }

    /**
     * Shared numbers the admin ordered that are not ready yet.
     *
     * @return list<array{e164: string, country: string, state: 'waiting'|'action'|'setup'|'declined', reason: ?string, verify_url: ?string}>
     */
    public function pendingSharedNumbers(): array
    {
        $this->requireConfigured();

        return $this->describePending(fn ($n) => $this->isSharedOrder($n));
    }

    /**
     * @param  \Closure(array): bool  $mine
     * @return list<array{e164: string, country: string, state: 'waiting'|'action'|'setup'|'declined', reason: ?string, verify_url: ?string}>
     */
    private function describePending(\Closure $mine): array
    {
        return collect($this->records())
            ->filter(fn ($n) => $mine($n)
                && in_array($n['status'], ['pending_payment', 'pending_regulatory', 'regulatory_declined', 'provisioning', 'verifying'], true))
            ->map(function ($n) {
                $declined = $n['status'] === 'regulatory_declined';
                // The reviewer's words help fix the paperwork, unless they name our suppliers.
                $reason = $declined && $n['decline_reason'] && ! preg_match('/zernio|telnyx|retell/i', $n['decline_reason'])
                    ? mb_substr($n['decline_reason'], 0, 300) : null;

                return [
                    'e164' => $n['e164'],
                    'country' => $n['country'],
                    'state' => match (true) {
                        $declined => 'declined',
                        // Approved: the carrier is still preparing the number.
                        in_array($n['status'], ['provisioning', 'verifying'], true) => 'setup',
                        $n['status'] === 'pending_payment' || $n['info_needed'] => 'action',
                        default => 'waiting',
                    },
                    'reason' => $reason,
                    'verify_url' => $n['status'] === 'pending_regulatory' ? $n['verify_url'] : null,
                ];
            })
            ->values()->all();
    }

    /**
     * Where this person goes to verify their identity for a number in a regulated country.
     * The number is ordered when they finish there, and appears here once approved.
     */
    public function startIdCheck(int $organizationId, string $country, string $returnUrl): string
    {
        $this->requireConfigured();
        $this->requireBuying();
        if (! in_array(strtoupper($country), $this->idCheckCountries(), true)) {
            throw new NumberSetupException('Numbers in that country need no identity check. Search for one instead.');
        }
        // Numbers still being approved count too, so a plan cannot be passed by ordering several at once.
        $waiting = collect($this->pendingNumbers($organizationId))->where('state', '!=', 'declined')->count();
        $this->assertRoom($organizationId, '', $waiting);

        return $this->zernio->idCheckLink($country, 'org'.$organizationId.'-id-'.Str::lower(Str::random(12)), $returnUrl, array_filter([
            'companyName' => app(\App\V2\WhiteLabel\BrandContext::class)->platformName(),
            // The page can only show a logo it is able to fetch.
            'logoUrl' => str_starts_with($logo = asset('images/brand/app-logo.png'), 'https://') ? $logo : null,
        ]));
    }

    /** Connect a free number; the carrier ID is looked up automatically. */
    public function connectFree(int $organizationId, string $e164, ?string $label = null): VoicePhoneNumber
    {
        $this->requireConfigured();
        $this->assertCanAdd($organizationId, $e164);

        $match = collect($this->appNumbers($organizationId))->firstWhere('e164', $e164);
        if (! $match) {
            throw new NumberSetupException('That number is not available. Pick one from the list.');
        }

        return $this->connect($organizationId, $e164, $match['id'], $label);
    }

    /** @return list<array{e164: string, locality: ?string}> */
    public function search(string $country, ?string $areaCode): array
    {
        $this->requireConfigured();

        return $this->zernio->searchAvailable($country, $areaCode);
    }

    /**
     * Countries that cannot be bought outright. Empty if that cannot be looked up,
     * in which case the carrier still refuses them itself.
     *
     * @return list<string>
     */
    public function idCheckCountries(): array
    {
        return rescue(fn () => $this->zernio->countriesNeedingIdCheck(), []);
    }

    /**
     * Numbers in the carrier account the admin can turn into shared numbers: ones ordered for sharing,
     * or never given to a workspace, and not already connected.
     *
     * @return list<array{e164: string, country: string}>
     */
    public function sharedFree(): array
    {
        $this->requireConfigured();
        $taken = VoicePhoneNumber::query()->whereIn('status', ['active', 'connecting'])->pluck('e164')->all();

        return collect($this->records())
            ->filter(fn ($n) => $n['status'] === 'active' && $n['e164'] !== ''
                && ($this->isSharedOrder($n) || $this->askedForBy($n) === null)
                && ! in_array($n['e164'], $taken, true))
            ->map(fn ($n) => ['e164' => $n['e164'], 'country' => $n['country']])
            ->values()->all();
    }

    /** Admin: where to verify an identity for a number in a regulated country, to be shared. */
    public function startSharedIdCheck(string $country, string $returnUrl): string
    {
        $this->requireConfigured();
        if (! in_array(strtoupper($country), $this->idCheckCountries(), true)) {
            throw new NumberSetupException('Numbers in that country need no identity check. Search for one instead.');
        }

        return $this->zernio->idCheckLink($country, 'shared-id-'.Str::lower(Str::random(12)), $returnUrl, array_filter([
            'companyName' => app(\App\V2\WhiteLabel\BrandContext::class)->platformName(),
            'logoUrl' => str_starts_with($logo = asset('images/brand/app-logo.png'), 'https://') ? $logo : null,
        ]));
    }

    /** Admin: connect a number already in the carrier account as a shared number. */
    public function connectSharedFree(string $e164, ?string $label = null): VoicePhoneNumber
    {
        $this->requireConfigured();
        $this->assertSharedNotTaken($e164);

        $match = collect($this->sharedFree())->firstWhere('e164', $e164);
        $record = collect($this->records())->firstWhere('e164', $e164);
        if (! $match || ! $record) {
            throw new NumberSetupException('That number is not available. Pick one from the list.');
        }

        return $this->connect(null, $e164, $record['id'], $label, null, true);
    }

    /** Admin: buy a brand-new number for everyone to share. */
    public function buyShared(string $e164, string $country, ?string $label = null, bool $another = false): VoicePhoneNumber
    {
        $this->requireConfigured();
        if (in_array(strtoupper($country), $this->idCheckCountries(), true)) {
            throw new NumberSetupException(self::NEEDS_ID_CHECK);
        }
        $this->assertSharedNotTaken($e164);

        try {
            $bought = $this->zernio->purchase($e164, $country, 'shared-'.sha1($e164), $another);
        } catch (ConnectionException $e) {
            // No reply does not mean no sale: carry on if the number is already ours.
            report($e);
            $this->records = null;
            $match = rescue(fn () => collect($this->records())->firstWhere('e164', $e164));
            if (! $match) {
                throw new NumberSetupException('Getting the number is taking longer than usual. Wait a minute, refresh this page and look under "Numbers you can add" before buying another one.');
            }
            $bought = ['id' => $match['id'], 'e164' => $e164];
        }
        if (isset($bought['kyc_url'])) {
            throw new NumberSetupException(self::NEEDS_ID_CHECK);
        }

        return $this->connect(null, $bought['e164'], $bought['id'], $label, null, true);
    }

    private function assertSharedNotTaken(string $e164): void
    {
        if (VoicePhoneNumber::query()->where('e164', $e164)->whereIn('status', ['active', 'connecting'])->exists()) {
            throw new NumberSetupException('That number is already in use.');
        }
    }

    /** Get a brand-new number, then connect it. */
    public function buyAndConnect(int $organizationId, string $e164, string $country, ?string $label = null, bool $another = false): VoicePhoneNumber
    {
        $this->requireConfigured();
        $this->requireBuying();
        if (in_array(strtoupper($country), $this->idCheckCountries(), true)) {
            throw new NumberSetupException(self::NEEDS_ID_CHECK);
        }
        $this->assertCanAdd($organizationId, $e164);

        try {
            $bought = $this->zernio->purchase($e164, $country, 'org'.$organizationId.'-'.sha1($e164), $another);
        } catch (ConnectionException $e) {
            // No reply does not mean no sale: carry on if the number is already ours.
            report($e);
            $this->records = null;
            $match = rescue(fn () => collect($this->appNumbers($organizationId))->firstWhere('e164', $e164));
            if (! $match) {
                throw new NumberSetupException('Getting your number is taking longer than usual. Wait a minute, refresh this page and look under "Pick a number" before getting another one.');
            }
            $bought = ['id' => $match['id'], 'e164' => $e164];
        }
        if (isset($bought['kyc_url'])) {
            throw new NumberSetupException(self::NEEDS_ID_CHECK);
        }

        return $this->connect($organizationId, $bought['e164'], $bought['id'], $label);
    }

    /**
     * Takes a number off a workspace. One the workspace ordered is released for good, so it
     * stops being billed. Any other is only disconnected, and can be picked again.
     *
     * @return bool whether it was released
     */
    public function remove(VoicePhoneNumber $number): bool
    {
        $this->requireConfigured();
        $this->assertNotInUse($number);

        // A setup that never finished must not undo the same number working for someone else.
        $workingElsewhere = VoicePhoneNumber::query()->where('e164', $number->e164)->whereKeyNot($number->id)
            ->whereIn('status', ['active', 'connecting'])->exists();
        $released = false;

        if (! $workingElsewhere) {
            $carrierId = (string) $number->zernio_number_id;
            // Find out whose it is before changing anything.
            $record = collect($this->records())->firstWhere('id', $carrierId);

            try {
                $this->provider->deleteNumber($number->e164);
                if ($carrierId !== '') {
                    $this->zernio->detachNumberFromTrunk($carrierId);
                }
                if (filled($number->zernio_trunk_id)) {
                    $this->zernio->deleteTrunk((string) $number->zernio_trunk_id);
                }
                $ordered = $number->shared
                    ? $record && $this->isSharedOrder($record)
                    : $record && $this->askedForBy($record) === (int) $number->organization_id;
                if ($ordered) {
                    $this->zernio->releaseNumber($carrierId);
                    $released = true;
                }
            } catch (Throwable $e) {
                // Part of it may be undone, so it cannot be called ready. Removing again finishes the job.
                $number->forceFill(['status' => 'error', 'forward_to' => null, 'last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
                throw $e;
            }
        }

        $number->delete();

        return $released;
    }

    /** Someone calling the number back rings $to instead. Null stops that, and nobody answers. */
    public function forward(VoicePhoneNumber $number, ?string $to): void
    {
        $this->requireConfigured();

        if ($to !== null) {
            if ($number->status !== 'active') {
                throw new NumberSetupException('This number is not ready yet.');
            }
            // Nobody answers our own numbers, and two could pass a call back and forth.
            if (VoicePhoneNumber::query()->where('e164', $to)->exists()) {
                throw new NumberSetupException('Enter a phone you can answer, not one of your calling numbers.');
            }
            if ($this->zernio->quote($number->e164, $to)['blocked']) {
                throw new NumberSetupException('Calls to that country are not enabled yet. Contact support to turn them on.');
            }
        }

        $this->provider->forwardIncomingCalls($number->e164, $to);
        $number->forceFill(['forward_to' => $to])->save();
    }

    private function assertNotInUse(VoicePhoneNumber $number): void
    {
        if ($number->shared) {
            // Campaigns do not name a shared number: they use whichever is free. So removing the
            // last one would leave every unfinished campaign with nothing to call from.
            $others = VoicePhoneNumber::query()->shared()->where('status', 'active')->whereKeyNot($number->id)->exists();
            if (config('ai_calling.numbers.shared_mode') && ! $others
                && VoiceCampaign::query()->whereIn('status', VoiceAgent::BLOCKING_CAMPAIGN_STATUSES)->exists()) {
                throw new NumberSetupException('This is the last shared number and some campaigns are still unfinished. Add another number first, or turn off shared numbers.');
            }
            if (VoiceCallSession::query()->where('from_number', $number->e164)->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)->exists()) {
                throw new NumberSetupException('A call from this number is still going. Try again when it ends.');
            }

            return;
        }

        $campaign = VoiceCampaign::query()->where('phone_number_id', $number->id)
            ->whereIn('status', VoiceAgent::BLOCKING_CAMPAIGN_STATUSES)->first();
        if ($campaign) {
            throw new NumberSetupException("{$number->e164} is used by the campaign \"{$campaign->name}\". Stop that campaign first, then remove the number.");
        }

        if (VoiceCallSession::query()->where('organization_id', $number->organization_id)->where('from_number', $number->e164)
            ->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)->exists()) {
            throw new NumberSetupException('A call from this number is still going. Try again when it ends.');
        }
    }

    /** Every carrier number that belongs to this app, in any state. */
    private function records(): array
    {
        return $this->records ??= $this->zernio->listNumbers(
            VoicePhoneNumber::query()->whereNotNull('zernio_number_id')->pluck('zernio_number_id')->map(fn ($id) => (string) $id)->all(),
        );
    }

    /**
     * Numbers ready to use that this workspace may have. One that another workspace bought
     * or verified their identity for is theirs alone.
     *
     * @return list<array{id: string, e164: string, country: string}>
     */
    private function appNumbers(int $organizationId): array
    {
        return array_values(array_filter($this->records(), fn ($n) => $n['status'] === 'active'
            && $n['e164'] !== ''
            // Ordered by the admin for everyone: never offered to one workspace.
            && ! $this->isSharedOrder($n)
            && in_array($this->askedForBy($n), [null, $organizationId], true)));
    }

    /** The workspace named on the order, if it was ordered from this app. */
    private function askedForBy(array $number): ?int
    {
        return preg_match('/^org(\d+)-/', $number['intent'], $m) ? (int) $m[1] : null;
    }

    /** Ordered by the admin to be shared by every workspace. */
    private function isSharedOrder(array $number): bool
    {
        return str_starts_with((string) $number['intent'], 'shared-');
    }

    private function requireBuying(): void
    {
        if (! config('ai_calling.numbers.allow_purchase')) {
            throw new NumberSetupException('Getting new numbers is not enabled. Pick one from the list or contact support.');
        }
    }

    private function assertCanAdd(int $organizationId, string $e164): void
    {
        if (VoicePhoneNumber::query()->where('e164', $e164)->where('organization_id', '!=', $organizationId)->whereIn('status', ['active', 'connecting'])->exists()) {
            throw new NumberSetupException('That number is already in use.');
        }

        $this->assertRoom($organizationId, $e164);
    }

    /** The plan and the balance allow one more number besides $e164 and those still waiting. */
    private function assertRoom(int $organizationId, string $e164, int $waiting = 0): void
    {
        $mine = VoicePhoneNumber::query()->where('organization_id', $organizationId)->where('status', 'active')->where('e164', '!=', $e164)->count();
        $limits = app(AiCallingSettings::class)->forOrganization($organizationId);
        if ($mine + $waiting >= $limits['max_numbers']) {
            throw new NumberSetupException('You have reached the number limit for your plan.');
        }

        $fee = (float) config('ai_calling.numbers.monthly_fee_credits');
        $credits = app(VoiceCredits::class);
        if ($fee > 0 && ! $limits['unlimited'] && $credits->balance($organizationId) < $fee) {
            throw new NumberSetupException('A number costs '.rtrim(rtrim(number_format($fee, 2), '0'), '.').' credits a month. Add credits first, then get your number.');
        }
    }

    private function requireConfigured(): void
    {
        if (! $this->zernio->configured() || ! $this->provider->configured()) {
            throw new RuntimeException('Voice providers are not configured.');
        }
    }

    /** @param  bool  $shared  a platform number for every workspace; $organizationId is then null */
    public function connect(?int $organizationId, string $e164, string $zernioNumberId, ?string $label = null, ?string $outboundAgentId = null, bool $shared = false): VoicePhoneNumber
    {
        if (! $this->zernio->configured() || ! $this->provider->configured()) {
            throw new RuntimeException('Zernio and Retell API keys must both be configured.');
        }

        $number = VoicePhoneNumber::query()->updateOrCreate(
            $shared
                ? ['shared' => true, 'e164' => $e164]
                : ['shared' => false, 'organization_id' => $organizationId, 'e164' => $e164],
            // Importing starts the number afresh, so any forwarding it had is gone.
            ['label' => $label, 'zernio_number_id' => $zernioNumberId, 'status' => 'connecting', 'last_error' => null, 'forward_to' => null],
        );

        $attached = false;
        try {
            $this->zernio->disableCalling($zernioNumberId);
            $trunk = $this->zernio->createRetellTrunk('Socifusion '.$e164);
            $this->zernio->attachNumberToTrunk($zernioNumberId, $trunk['id']);
            $attached = true;
            $this->provider->importNumber($e164, $trunk['termination_uri'], $trunk['username'], $trunk['password'], $outboundAgentId,
                // Shared numbers: callers who ring back are matched to the workspace that called them.
                $shared && ($base = PublicUrl::base()) ? $base.'/api/v2/provider-events/retell-inbound' : null);

            $number->forceFill(['zernio_trunk_id' => $trunk['id'], 'status' => 'active'])->save();
            // A shared number is paid for by the platform, not by any workspace.
            if (! $shared) {
                app(VoiceCredits::class)->chargeNumberFee($number);
            }
        } catch (Throwable $e) {
            // Free the number again so setting it up can simply be retried.
            if ($attached) {
                rescue(fn () => $this->zernio->detachNumberFromTrunk($zernioNumberId));
            }
            $number->forceFill(['status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
            throw $e;
        }

        return $number->refresh();
    }
}
